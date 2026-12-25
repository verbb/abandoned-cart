<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\BeforeMailSend;
use verbb\abandonedcart\events\SendEvent;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Recovery;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mail\Message;
use craft\models\MailSettings;
use craft\services\ProjectConfig;
use craft\web\View;

use DateInterval;
use DateTime;
use Throwable;
use yii\base\Event;
use yii\mail\MessageInterface;

use craft\commerce\elements\Order;

class Attempts extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SEND = 'beforeSend';
    public const EVENT_AFTER_SEND = 'afterSend';

    // How long a send may hold an attempt before another run treats it as interrupted.
    public const LEASE_SECONDS = 300;
    public const RETRY_MINUTES = 15;

    // A run stops starting new sends this long after it began, and stops enrolling carts halfway through, so sending
    // always gets some of it. A send the mail server doesn't answer usually takes a minute (PHP's default socket
    // timeout), so the last one normally finishes inside the lease above and Craft's default 300-second queue job
    // limit, both counted from the start of the run. A single very slow send can still run past them. This must stay
    // well below `LEASE_SECONDS`. Whatever is left goes out on the next run.
    public const SEND_TIME_LIMIT_SECONDS = 180;


    // Public Methods
    // =========================================================================

    public function getAttemptsByRecoveryId(int $recoveryId): array
    {
        $rows = $this->_createAttemptQuery()->where(['recoveryId' => $recoveryId])->orderBy(['position' => SORT_ASC])->all();

        return array_map(static fn(array $row): Attempt => new Attempt($row), $rows);
    }

    public function getAttemptById(int $id): ?Attempt
    {
        $row = $this->_createAttemptQuery()->where(['id' => $id])->one();

        return $row ? new Attempt($row) : null;
    }

    public function getNextScheduledAttempt(Recovery $recovery): ?Attempt
    {
        $row = $this->_createAttemptQuery()
            ->where(['recoveryId' => $recovery->id, 'status' => Attempt::STATUS_SCHEDULED])
            ->orderBy(['position' => SORT_ASC])
            ->one();

        return $row ? new Attempt($row) : null;
    }

    /**
     * Schedules one attempt per email in the sequence version's snapshot, counted from when the cart was abandoned.
     */
    public function scheduleAttempts(Recovery $recovery, array $snapshotEmails, int $abandonedAfterMinutes): void
    {
        // `toDateTime()` hands back the recovery's own `DateTime`, so clone it or `afterEnroll` listeners and
        // `Recoveries::enroll()` callers see `abandonedAt` moved on by Abandoned After.
        $due = (clone DateTimeHelper::toDateTime($recovery->abandonedAt))->add(new DateInterval('PT' . max(0, $abandonedAfterMinutes) . 'M'));

        foreach ($snapshotEmails as $email) {
            $due = (clone $due)->add(new DateInterval('PT' . max(0, (int)$email['delayMinutes']) . 'M'));

            Db::insert(Table::ATTEMPTS, [
                'recoveryId' => $recovery->id,
                'emailId' => $email['id'] ?? null,
                'position' => (int)$email['position'],
                'status' => Attempt::STATUS_SCHEDULED,
                'dueAt' => Db::prepareDateForDb($due),
            ]);
        }
    }

    /**
     * Sends what's due, oldest first. Emails for sequences that are switched off, and everything while sending is
     * paused, wait in place and go out once they're back on.
     *
     * Both are checked again before each email, so pausing sending or switching a sequence off stops a run that's
     * already sending. Only the email being sent at that moment still goes out.
     *
     * New sends stop `SEND_TIME_LIMIT_SECONDS` after `$startedAt` (a `microtime(true)` timestamp for when the run
     * began, or when this call began if it's not given), and the rest stay scheduled for the next run.
     */
    public function sendDue(DateTime $now, int $limit = 100, ?float $startedAt = null): array
    {
        $summary = ['sent' => 0, 'failed' => 0, 'cancelled' => 0];

        $this->releaseStaleLeases($now);

        if ($this->_getIsDeliveryPaused()) {
            return $summary;
        }

        $ids = (new Query())
            ->select(['a.id'])
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->leftJoin(['s' => Table::SEQUENCES], '[[s.id]] = [[r.sequenceId]]')
            ->where(['a.status' => Attempt::STATUS_SCHEDULED, 'r.status' => Recovery::STATUS_ACTIVE])
            ->andWhere(['<=', 'a.dueAt', Db::prepareDateForDb($now)])
            ->andWhere(['or', ['s.enabled' => true], ['s.id' => null]])
            ->orderBy(['a.dueAt' => SORT_ASC, 'a.id' => SORT_ASC])
            ->limit($limit)
            ->column();

        $deadline = ($startedAt ?? microtime(true)) + self::SEND_TIME_LIMIT_SECONDS;

        foreach ($ids as $i => $id) {
            // Measured on the clock rather than `$now`, which is fixed at the start of the run.
            if (microtime(true) >= $deadline) {
                Craft::warning('Abandoned Cart stopped sending after ' . self::SEND_TIME_LIMIT_SECONDS . ' seconds, so the run could finish in time. A slow mail server is the usual cause. Due emails left for the next run: ' . (count($ids) - $i) . '.', __METHOD__);

                break;
            }

            // The first email was checked above. The rest are left unclaimed, so they stay due for the next run.
            if ($i > 0 && $this->_getIsDeliveryPaused()) {
                break;
            }

            // Sequences switched off since the batch was selected hold their emails, while other sequences carry on.
            if (!$this->_getIsSequenceOn((int)$id)) {
                continue;
            }

            $attempt = $this->claim((int)$id, $now);

            if (!$attempt) {
                continue;
            }

            $result = $this->deliver($attempt, $now);
            $summary[$result]++;
        }

        return $summary;
    }

    public function claim(int $attemptId, DateTime $now): ?Attempt
    {
        $token = StringHelper::randomString(32);

        // Only one run can move an attempt from scheduled to sending, so an email is never sent twice.
        $claimed = Db::update(Table::ATTEMPTS, [
            'status' => Attempt::STATUS_SENDING,
            'leaseToken' => $token,
            'leaseExpiresAt' => Db::prepareDateForDb((clone $now)->add(new DateInterval('PT' . self::LEASE_SECONDS . 'S'))),
        ], ['id' => $attemptId, 'status' => Attempt::STATUS_SCHEDULED]);

        return $claimed ? $this->getAttemptById($attemptId) : null;
    }

    /**
     * Returns 'sent', 'failed' or 'cancelled'.
     */
    public function deliver(Attempt $attempt, DateTime $now): string
    {
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $recovery = $recoveries->getRecoveryById((int)$attempt->recoveryId);

        if (!$recovery || !$recovery->getIsActive()) {
            return $this->_cancel($attempt, Craft::t('abandoned-cart', 'the cart had already left recovery'));
        }

        if ($recovery->expiresAt && $recovery->expiresAt <= $now) {
            $this->_cancel($attempt, Craft::t('abandoned-cart', 'the recovery period ended'));
            $recoveries->endRecovery($recovery, Recovery::END_EXPIRED);

            return 'cancelled';
        }

        $order = $recovery->getOrder();

        if (!$order) {
            $this->_cancel($attempt, Craft::t('abandoned-cart', 'the cart was deleted'));
            $recoveries->endRecovery($recovery, Recovery::END_ORDER_REMOVED);

            return 'cancelled';
        }

        if ($order->isCompleted) {
            $this->_release($attempt);
            $recoveries->handleCompletedOrder($order);

            return 'cancelled';
        }

        if (!$order->getLineItems()) {
            $this->_cancel($attempt, Craft::t('abandoned-cart', 'the cart is empty'));
            $recoveries->endRecovery($recovery, Recovery::END_CART_EMPTIED);

            return 'cancelled';
        }

        $customer = $recovery->getCustomer();

        // The checks below, and the email's unsubscribe link, are for the recovery's customer. A cart whose email
        // address has changed since the last run, or while its sequence is off, would send to someone those checks
        // don't cover, so the recovery ends as the next run would end it.
        if ($customer && $recoveries->hasCartEmailChanged($recovery, $order)) {
            $this->_cancel($attempt, mb_strtolower(Recovery::endReasonLabels()[Recovery::END_EMAIL_CHANGED]));
            $recoveries->endRecovery($recovery, Recovery::END_EMAIL_CHANGED);

            return 'cancelled';
        }

        if (!$customer || !$customer->getIsEmailable()) {
            $this->_cancel($attempt, Craft::t('abandoned-cart', 'the customer can’t be emailed'));
            $recoveries->endRecovery($recovery, $customer?->status === Customer::STATUS_UNSUBSCRIBED ? Recovery::END_UNSUBSCRIBED : Recovery::END_DO_NOT_EMAIL);

            return 'cancelled';
        }

        // Blocked Domains can change while a cart is in recovery, so it's checked before every send, as Do Not Email is.
        if (in_array($customer->getDomain(), AbandonedCart::$plugin->getSettings()->getBlockedDomains(), true)) {
            // The same lower-case reason endRecovery() gives the remaining emails, so every cancelled email says why.
            $this->_cancel($attempt, mb_strtolower(Recovery::endReasonLabels()[Recovery::END_BLOCKED_DOMAIN]));
            $recoveries->endRecovery($recovery, Recovery::END_BLOCKED_DOMAIN);

            return 'cancelled';
        }

        $email = $attempt->getEmail();

        if (!$email) {
            return $this->_cancel($attempt, Craft::t('abandoned-cart', 'the email was deleted from its sequence'));
        }

        return $this->_send($attempt, $recovery, $order, $email, $now);
    }

    /**
     * Sends the given email, or the next scheduled one, straight away, for Send Now on a cart. Works while a sequence
     * is off, but not while all sending is paused.
     *
     * Pass the email the cart page offered, so a repeated request (a double-click, a second tab, or a run already
     * sending it) returns null once that email is no longer scheduled, rather than sending the one after it.
     */
    public function sendNow(Recovery $recovery, ?Attempt $next = null): ?string
    {
        if ($next && $next->recoveryId !== $recovery->id) {
            return null;
        }

        $next ??= $this->getNextScheduledAttempt($recovery);

        if (!$next || AbandonedCart::$plugin->getSettings()->getDeliveryPaused()) {
            return null;
        }

        $now = new DateTime();
        $attempt = $this->claim($next->id, $now);

        if (!$attempt) {
            return null;
        }

        AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_SEND_NOW, $attempt->id);
        $result = $this->deliver($attempt, $now);

        // Later emails keep their gaps from this one rather than arriving in a burst.
        if ($result === 'sent') {
            $this->_shiftLaterAttempts($recovery, $attempt, $attempt->dueAt, $now);
        }

        return $result;
    }

    /**
     * Sends a failed email again, straight away. Returns null when the email didn't fail or the cart has left recovery.
     */
    public function retry(Recovery $recovery, Attempt $attempt): ?string
    {
        if ($attempt->status !== Attempt::STATUS_FAILED || !$recovery->getIsActive() || AbandonedCart::$plugin->getSettings()->getDeliveryPaused()) {
            return null;
        }

        $now = new DateTime();

        // Staff asked for this send, so it gets a fresh set of tries.
        Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_SCHEDULED, 'tries' => 0, 'dueAt' => Db::prepareDateForDb($now)], ['id' => $attempt->id, 'status' => Attempt::STATUS_FAILED]);
        $claimed = $this->claim($attempt->id, $now);

        if (!$claimed) {
            return null;
        }

        AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_RETRIED, $claimed->id, ['position' => $claimed->position]);

        return $this->deliver($claimed, $now);
    }

    /**
     * The address Craft's mailer sends from, or null when it can't send: the setting is empty, isn't an address, or
     * points at an environment variable this environment doesn't define. The Overview and System Status share it, so
     * they agree on whether emails can go out.
     *
     * Pass a site to get the address its carts' emails are sent from, which is the one in that site's Site Override
     * when it has one.
     */
    public function getSenderEmail(?int $siteId = null): ?string
    {
        $settings = App::mailSettings();
        $fromEmail = App::parseEnv($this->_getSiteOverrides($settings, $siteId)['fromEmail'] ?? $settings->fromEmail);

        return is_string($fromEmail) && filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? $fromEmail : null;
    }

    /**
     * The name Craft's mailer sends from, or null when it points at an environment variable this environment doesn't
     * define (or defines as empty or a boolean). Craft's mailer passes the parsed name straight to Symfony's `Address`,
     * which only accepts a string, so every send fails until it's fixed. An empty name is fine.
     *
     * Pass a site to get the name its carts' emails are sent from, which is the one in that site's Site Override when
     * it has one.
     */
    public function getSenderName(?int $siteId = null): ?string
    {
        $settings = App::mailSettings();
        $fromName = App::parseEnv($this->_getSiteOverrides($settings, $siteId)['fromName'] ?? $settings->fromName);

        return is_string($fromName) ? $fromName : null;
    }

    /**
     * Why emails for some sites' carts can't go out, or null when nothing stops them. A site's Site Override in Craft's
     * email settings can give it a sender address or name that can't send, for the same reasons as the methods above.
     * The Overview and System Status share it.
     */
    public function getSiteSenderProblem(): ?string
    {
        $problems = [];

        foreach ($this->_getSiteSenders() as $sender) {
            if (!$sender['email'] || $sender['name'] === null) {
                $problems[] = Craft::t('abandoned-cart', 'Craft’s email settings have no valid sender for {site}, so emails for carts from that site can’t go out.', ['site' => $sender['site']->getName()]);
            }
        }

        return $problems ? implode(' ', $problems) : null;
    }

    /**
     * Who emails for each site's carts come from, for the sites whose Site Override gives them their own sender, or
     * null when none does. The Overview and System Status add it after the main sender.
     */
    public function getSiteSenderSummary(): ?string
    {
        $lines = [];

        foreach ($this->_getSiteSenders() as $sender) {
            if ($sender['email'] && $sender['name'] !== null) {
                $lines[] = Craft::t('abandoned-cart', 'Emails for carts from {site} go out as **{name}** ({email}).', ['site' => $sender['site']->getName(), 'name' => $sender['name'], 'email' => $sender['email']]);
            }
        }

        return $lines ? implode(' ', $lines) : null;
    }

    public function sendTest(Email $email, string $to, ?Order $order = null): bool
    {
        $cart = $order ? CartSummary::fromOrder($order) : CartSummary::sample($email->getSequence()?->siteIds[0] ?? null);
        $rendered = AbandonedCart::$plugin->getEmailRenderer()->render($email, $cart, $order, ['recoverUrl' => '#', 'unsubscribeUrl' => '#'], true);

        /* @var Message $message */
        $message = Craft::$app->getMailer()->compose()
            ->setTo($to)
            ->setSubject(Craft::t('abandoned-cart', '[Test] {subject}', ['subject' => $rendered->subject]))
            ->setHtmlBody($rendered->html)
            ->setTextBody($rendered->text);

        // Sent with the Site Override of the previewed cart's site, as the real email would be.
        $message->siteId = $cart->siteId;

        $sent = $this->_sendMessage($message);

        if ($sent) {
            AbandonedCart::$plugin->getState()->set(State::TEST_SENT_AT, (new DateTime())->format(DATE_ATOM));
        }

        return $sent;
    }

    public function cancelScheduled(Recovery $recovery, string $reason): void
    {
        Db::update(Table::ATTEMPTS, [
            'status' => Attempt::STATUS_CANCELLED,
            'failureReason' => $reason,
            'leaseToken' => null,
            'leaseExpiresAt' => null,
        ], ['recoveryId' => $recovery->id, 'status' => Attempt::STATUS_SCHEDULED]);
    }

    public function releaseStaleLeases(DateTime $now): void
    {
        // A worker that died mid-send leaves the attempt held. Nobody knows whether the mailer sent it, so it isn't retried.
        $reason = Craft::t('abandoned-cart', 'Sending was interrupted, so it isn’t known whether the email went out.');
        $stale = ['and', ['status' => Attempt::STATUS_SENDING], ['<', 'leaseExpiresAt', Db::prepareDateForDb($now)]];

        $rows = (new Query())
            ->select(['id', 'recoveryId', 'position'])
            ->from([Table::ATTEMPTS])
            ->where($stale)
            ->all();

        foreach ($rows as $row) {
            // Released one at a time, so the cart's history records each failure, and only the run that releases it
            // writes the line when two runs overlap.
            $released = Db::update(Table::ATTEMPTS, [
                'status' => Attempt::STATUS_FAILED,
                'failureReason' => $reason,
                'leaseToken' => null,
                'leaseExpiresAt' => null,
            ], ['and', ['id' => $row['id']], $stale]);

            if ($released) {
                AbandonedCart::$plugin->getActivities()->log((int)$row['recoveryId'], Activities::TYPE_FAILED, (int)$row['id'], ['position' => (int)$row['position'], 'reason' => $reason, 'retrying' => false]);
            }
        }
    }


    // Private Methods
    // =========================================================================

    private function _send(Attempt $attempt, Recovery $recovery, Order $order, Email $email, DateTime $now): string
    {
        $recoveries = AbandonedCart::$plugin->getRecoveries();

        try {
            $cart = CartSummary::fromOrder($order);

            // Commerce moves a cart to the site the customer last visited, such as another language, and the email is
            // written for that site. The links follow the cart there, as they do on a takeover. Checked at send time so
            // Send Now and Retry pick it up too, whether or not a run has noticed the change. A site that has since been
            // deleted keeps the stored one, since links can't be built on it.
            $siteId = $order->orderSiteId;

            if ($siteId && $siteId !== $recovery->siteId && Craft::$app->getSites()->getSiteById($siteId, true)) {
                Db::update(Table::RECOVERIES, ['siteId' => $siteId], ['id' => $recovery->id]);
                $recovery->siteId = $siteId;
            }

            $urls = $recoveries->getUrls($recovery, $attempt);
            $rendered = AbandonedCart::$plugin->getEmailRenderer()->render($email, $cart, $order, $urls);

            /* @var Message $message */
            $message = Craft::$app->getMailer()->compose()
                ->setTo($order->getEmail())
                ->setSubject($rendered->subject)
                ->setHtmlBody($rendered->html)
                ->setTextBody($rendered->text);

            // Craft's mailer applies the Site Override in its email settings (sender and Reply-To) for the message's
            // site, or else the current one. The renderer has switched back to the run's own site by now, so name the
            // site the email was written for.
            $message->siteId = $recovery->siteId;

            AbandonedCart::$plugin->getEmailRenderer()->applyHeaders($message, $rendered);

            if ($this->hasEventHandlers(self::EVENT_BEFORE_SEND)) {
                $event = new SendEvent(['attempt' => $attempt, 'recovery' => $recovery, 'email' => $email, 'rendered' => $rendered, 'message' => $message]);
                $this->trigger(self::EVENT_BEFORE_SEND, $event);

                if (!$event->isValid) {
                    return $this->_cancel($attempt, Craft::t('abandoned-cart', 'a plugin or module cancelled it'));
                }

                $message = $event->message ?? $message;
            }

            // 4.x handlers keep working while compatibility mode is on.
            if (AbandonedCart::$plugin->getSettings()->compatibilityMode && Event::hasHandlers(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND)) {
                Craft::$app->getDeprecator()->log('Carts::EVENT_BEFORE_MAIL_SEND', 'Abandoned Cart’s `Carts::EVENT_BEFORE_MAIL_SEND` event is deprecated. Listen to `Attempts::EVENT_BEFORE_SEND` instead.');
                $legacyEvent = new BeforeMailSend(['order' => $order, 'message' => $message]);
                Event::trigger(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND, $legacyEvent);

                if (!$legacyEvent->isValid) {
                    return $this->_cancel($attempt, Craft::t('abandoned-cart', 'a plugin or module cancelled it'));
                }

                $message = $legacyEvent->message;
            }

            $sent = $this->_sendMessage($message);
        } catch (Throwable $e) {
            Craft::error('Abandoned Cart couldn’t send email ' . $attempt->position . ' for recovery ' . $recovery->id . ': ' . $e->getMessage(), __METHOD__);
            $sent = false;
            $rendered = $rendered ?? null;
            $failure = $e->getMessage();
        }

        if ($sent) {
            Db::update(Table::ATTEMPTS, [
                'status' => Attempt::STATUS_SENT,
                'sentAt' => Db::prepareDateForDb($now),
                'subject' => $rendered->subject,
                // What the email showed, so its link applies the same code after the email changes.
                'discountCode' => $email->discountCode ?: null,
                'tries' => $attempt->tries + 1,
                'leaseToken' => null,
                'leaseExpiresAt' => null,
                'failureReason' => null,
            ], ['id' => $attempt->id]);

            AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_SENT, $attempt->id, ['position' => $attempt->position, 'subject' => $rendered?->subject]);

            // Kept apart from the attempt, so the Overview stays past setup once a customer and their history are deleted.
            $state = AbandonedCart::$plugin->getState();

            if (!$state->get(State::FIRST_SENT_AT)) {
                $state->set(State::FIRST_SENT_AT, $now->format(DATE_ATOM));
            }
        } else {
            $tries = $attempt->tries + 1;
            $reason = $failure ?? Craft::t('abandoned-cart', 'The mailer reported that it couldn’t send the email.');
            $retry = $tries < Attempt::MAX_TRIES;

            Db::update(Table::ATTEMPTS, [
                'status' => $retry ? Attempt::STATUS_SCHEDULED : Attempt::STATUS_FAILED,
                'dueAt' => $retry ? Db::prepareDateForDb((clone $now)->add(new DateInterval('PT' . (self::RETRY_MINUTES * $tries) . 'M'))) : Db::prepareDateForDb($attempt->dueAt),
                'tries' => $tries,
                'failureReason' => mb_substr($reason, 0, 255),
                'leaseToken' => null,
                'leaseExpiresAt' => null,
            ], ['id' => $attempt->id]);

            AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_FAILED, $attempt->id, ['position' => $attempt->position, 'reason' => $reason, 'retrying' => $retry]);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_SEND)) {
            $this->trigger(self::EVENT_AFTER_SEND, new SendEvent(['attempt' => $this->getAttemptById($attempt->id), 'recovery' => $recovery, 'email' => $email, 'rendered' => $rendered ?? null, 'message' => $message ?? null, 'success' => (bool)$sent]));
        }

        return $sent ? 'sent' : 'failed';
    }

    /**
     * Sends a message through Craft's mailer in site template mode. For a message whose `siteId` isn't the current
     * site, the mailer switches to it and gives site templates a fresh Twig environment. Craft before 5.12.4 then
     * restores the template mode before putting the original environment back, so sending from control panel mode, as
     * Send Now, Retry, test sends and queue runs in the control panel do, would leave the control panel with the site's
     * environment, which lacks the control panel's Twig functions. This can go once the minimum Craft version is 5.12.4.
     */
    private function _sendMessage(MessageInterface $message): bool
    {
        $view = Craft::$app->getView();
        $templateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

        try {
            return $message->send();
        } finally {
            $view->setTemplateMode($templateMode);
        }
    }

    /**
     * The sites whose Site Override in Craft's email settings gives their emails a different sender from the main one,
     * with the `email` and `name` they're sent from, either of which is null when it can't send.
     *
     * Only sites that a sequence that's on can email count, so an override for a site the store doesn't email from,
     * such as one pointing at an environment variable set elsewhere, isn't reported. While no sequence is on, as during
     * setup, every site counts.
     */
    private function _getSiteSenders(): array
    {
        $settings = App::mailSettings();
        $default = [$this->getSenderEmail(), $this->getSenderName()];
        $senders = [];
        $siteIds = null;
        $enabled = AbandonedCart::$plugin->getSequences()->getEnabledSequences();

        // A sequence with no sites ticked takes carts from every site.
        if ($enabled && !array_filter($enabled, static fn($sequence): bool => !$sequence->siteIds)) {
            $siteIds = array_merge(...array_map(static fn($sequence): array => $sequence->siteIds, $enabled));
        }

        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            if (($siteIds !== null && !in_array($site->id, $siteIds)) || !$this->_getSiteOverrides($settings, $site->id)) {
                continue;
            }

            $sender = [$this->getSenderEmail($site->id), $this->getSenderName($site->id)];

            if ($sender !== $default) {
                $senders[] = ['site' => $site, 'email' => $sender[0], 'name' => $sender[1]];
            }
        }

        return $senders;
    }

    /**
     * The Site Override for the given site in Craft's email settings, which Craft's mailer applies to that site's
     * emails, or nothing when no site is given.
     */
    private function _getSiteOverrides(MailSettings $settings, ?int $siteId): array
    {
        $site = $siteId ? Craft::$app->getSites()->getSiteById($siteId, true) : null;

        return $site ? ($settings->siteOverrides[$site->uid] ?? []) : [];
    }

    private function _cancel(Attempt $attempt, string $reason): string
    {
        Db::update(Table::ATTEMPTS, [
            'status' => Attempt::STATUS_CANCELLED,
            'failureReason' => mb_substr($reason, 0, 255),
            'leaseToken' => null,
            'leaseExpiresAt' => null,
        ], ['id' => $attempt->id]);

        AbandonedCart::$plugin->getActivities()->log((int)$attempt->recoveryId, Activities::TYPE_CANCELLED, $attempt->id, ['position' => $attempt->position, 'reason' => $reason]);

        return 'cancelled';
    }

    private function _release(Attempt $attempt): void
    {
        Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_SCHEDULED, 'leaseToken' => null, 'leaseExpiresAt' => null], ['id' => $attempt->id]);
    }

    /**
     * Whether sending is paused right now. The settings model holds what Craft loaded when this process started, so a
     * pause saved since, in another request, is read from where it's stored. A run can last minutes with a slow mail
     * server, and a queue worker can run for days.
     */
    private function _getIsDeliveryPaused(): bool
    {
        // A pause saved in this process, or set on the settings at runtime, is on the model already.
        if (AbandonedCart::$plugin->getSettings()->getDeliveryPaused()) {
            return true;
        }

        $handle = AbandonedCart::$plugin->handle;

        // Plugin settings in the app config override everything else, so the model already holds what applies.
        if (array_key_exists('deliveryPaused', Craft::$app->getPlugins()->pluginConfigs[$handle]['settings'] ?? [])) {
            return false;
        }

        // The config file overrides General Settings, as it does when Craft loads the plugin's settings.
        $fileConfig = Craft::$app->getConfig()->getConfigFromFile($handle);

        if (is_array($fileConfig) && array_key_exists('deliveryPaused', $fileConfig)) {
            return App::parseBooleanEnv($fileConfig['deliveryPaused']) ?? false;
        }

        // Read from the database rather than Craft's project config service, which also keeps what it loaded at the
        // start. Values are stored JSON-encoded, as Craft's own loader reads them.
        $stored = (new Query())
            ->select(['value'])
            ->from([CraftTable::PROJECTCONFIG])
            ->where(['path' => ProjectConfig::PATH_PLUGINS . '.' . $handle . '.settings.deliveryPaused'])
            ->scalar();

        return is_string($stored) && (App::parseBooleanEnv(Json::decodeIfJson(StringHelper::decdec($stored))) ?? false);
    }

    /**
     * Whether an attempt's sequence is still on, using the same rule as the batch `sendDue()` selects, which also lets
     * through an email whose sequence no longer exists.
     */
    private function _getIsSequenceOn(int $attemptId): bool
    {
        return (new Query())
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->leftJoin(['s' => Table::SEQUENCES], '[[s.id]] = [[r.sequenceId]]')
            ->where(['a.id' => $attemptId])
            ->andWhere(['or', ['s.enabled' => true], ['s.id' => null]])
            ->exists();
    }

    private function _shiftLaterAttempts(Recovery $recovery, Attempt $sent, ?DateTime $originalDue, DateTime $now): void
    {
        if (!$originalDue || $originalDue <= $now) {
            return;
        }

        $seconds = $originalDue->getTimestamp() - $now->getTimestamp();

        foreach ($this->getAttemptsByRecoveryId($recovery->id) as $attempt) {
            if ($attempt->status === Attempt::STATUS_SCHEDULED && $attempt->position > $sent->position && $attempt->dueAt) {
                // Move by elapsed time, not clock time: `modify()` would gain or lose an hour across a daylight saving
                // change.
                $due = (clone $attempt->dueAt)->setTimestamp($attempt->dueAt->getTimestamp() - $seconds);
                Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb($due)], ['id' => $attempt->id]);
            }
        }
    }

    private function _createAttemptQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'recoveryId',
                'emailId',
                'position',
                'status',
                'dueAt',
                'sentAt',
                'subject',
                'discountCode',
                'tries',
                'leaseToken',
                'leaseExpiresAt',
                'failureReason',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from([Table::ATTEMPTS]);
    }
}
