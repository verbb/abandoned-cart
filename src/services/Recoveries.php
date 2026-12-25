<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\ConsentEvent;
use verbb\abandonedcart\events\DefineUrlsEvent;
use verbb\abandonedcart\events\EnrollmentEvent;
use verbb\abandonedcart\events\RecoveryEvent;
use verbb\abandonedcart\events\SkippedCartEvent;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\models\SkippedCart;
use verbb\abandonedcart\queue\jobs\ProcessRecoveries;
use verbb\abandonedcart\records\Recovery as RecoveryRecord;
use verbb\abandonedcart\records\SkippedCart as SkippedCartRecord;

use Craft;
use craft\base\Component;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\events\ElementEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\services\Elements;
use craft\services\Gc;
use craft\web\Application as WebApplication;
use craft\web\Request as WebRequest;
use craft\web\User as WebUser;

use DateInterval;
use DateTime;
use InvalidArgumentException;
use yii\base\InvalidArgumentException as YiiInvalidArgumentException;
use Throwable;
use yii\base\Event;
use yii\web\User as YiiUser;
use yii\web\UserEvent;

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

class Recoveries extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_ENROLL = 'beforeEnroll';
    public const EVENT_AFTER_ENROLL = 'afterEnroll';
    public const EVENT_AFTER_SKIP = 'afterSkip';
    public const EVENT_AFTER_RECOVER = 'afterRecover';
    public const EVENT_AFTER_END = 'afterEnd';
    public const EVENT_RESOLVE_CONSENT = 'resolveConsent';
    public const EVENT_DEFINE_URLS = 'defineUrls';

    // On sites without a cron job, a control panel or site request queues a run this often. It has to be longer than the
    // five minutes between cron runs, because a cron run only counts once Craft has started, and a request in the moments
    // before that would queue one too. System Status then stops saying "Started by the cron job" for a while.
    public const AUTO_RUN_INTERVAL_SECONDS = 360;

    private const RUN_LOCK = 'abandoned-cart:run';

    // Enrolling stops this long after a run began, so sending always gets the rest of the run's time.
    private const ENROLL_TIME_LIMIT_SECONDS = Attempts::SEND_TIME_LIMIT_SECONDS / 2;


    // Public Methods
    // =========================================================================

    public function registerEventHandlers(): void
    {
        Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, function(Event $event) {
            try {
                $this->handleCompletedOrder($event->sender);
            } catch (Throwable $e) {
                // Checkout must never fail because of reporting.
                Craft::error('Abandoned Cart couldn’t record a completed order: ' . $e->getMessage(), __METHOD__);
            }
        });

        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->purgeHistory();
        });

        // Commerce saves the customer's cart in its own handler for this event. That one is on Yii's user class, and
        // handlers on Craft's run first, so this sees the cart as it was.
        Event::on(WebUser::class, WebUser::EVENT_AFTER_LOGIN, function(UserEvent $event) {
            try {
                $this->_keepLastChangedAtSignIn($event);
            } catch (Throwable $e) {
                // Signing in must never fail because of a reminder's schedule.
                Craft::error('Abandoned Cart couldn’t read a customer’s carts as they signed in: ' . $e->getMessage(), __METHOD__);
            }
        });

        if (Craft::$app instanceof WebApplication) {
            Craft::$app->on(WebApplication::EVENT_AFTER_REQUEST, function() {
                $this->queueRunIfDue();
            });
        }
    }

    public function getRecoveryById(int $id): ?Recovery
    {
        $row = $this->_createRecoveryQuery()->where(['id' => $id])->one();

        return $row ? new Recovery($row) : null;
    }

    public function getRecoveryByUid(string $uid): ?Recovery
    {
        $row = $this->_createRecoveryQuery()->where(['uid' => $uid])->one();

        return $row ? new Recovery($row) : null;
    }

    public function getRecoveriesByCustomerId(int $customerId): array
    {
        $rows = $this->_createRecoveryQuery()->where(['customerId' => $customerId])->orderBy(['abandonedAt' => SORT_DESC])->all();

        return array_map(static fn(array $row): Recovery => new Recovery($row), $rows);
    }

    public function getSkippedCartById(int $id): ?SkippedCart
    {
        $row = (new Query())->from([Table::SKIPPED_CARTS])->where(['id' => $id])->one();

        return $row ? new SkippedCart($row) : null;
    }

    /**
     * One scheduler pass: end what's expired, enrol carts that have gone idle, then send what's due.
     */
    /**
     * @param string $trigger What started the run, one of the `Runs::TRIGGER_*` constants, for System Status.
     */
    public function run(?DateTime $now = null, string $trigger = Runs::TRIGGER_OTHER): array
    {
        // Commerce's orders can't be loaded while it's disabled, so a run would stop at the first cart it touched and
        // leave a claimed email to be marked failed as an interrupted send. Due emails wait for a run once it's back.
        if (!$this->_isCommerceEnabled()) {
            Craft::warning('Abandoned Cart skipped a run because Commerce isn’t enabled.', __METHOD__);

            return ['commerceUnavailable' => true];
        }

        // Cron and queue workers carry on between new files arriving and `craft up` finishing. An email claimed then can
        // hit a column this plugin or Commerce hasn't added yet, and would be marked failed as an interrupted send. Craft
        // makes the same check to answer control panel and site requests with an update page or a 503 meanwhile, so only
        // the console command reports this.
        if ($this->_isUpdatePending()) {
            Craft::warning('Abandoned Cart skipped a run because Craft or a plugin has pending migrations.', __METHOD__);

            return ['updatePending' => true];
        }

        $now ??= new DateTime();
        $started = microtime(true);
        $mutex = Craft::$app->getMutex();

        // The queue fallback is only needed when nothing else is running, so it doesn't hold a queue worker waiting.
        if (!$mutex->acquire(self::RUN_LOCK, $trigger === Runs::TRIGGER_QUEUE ? 0 : 5)) {
            return ['locked' => true];
        }

        try {
            $state = AbandonedCart::$plugin->getState();

            // `LAST_RUN_AT` is only written once a run finishes, so mark the start for the queue fallback to see.
            $state->set(State::LAST_RUN_ACTIVITY_AT, (new DateTime())->format(DATE_ATOM));

            $summary = [
                'ended' => $this->sweep($now),
                'enrolled' => 0,
                'skipped' => 0,
            ];

            $after = $state->get(State::ENROLLMENT_CURSOR);
            $after = is_array($after) ? $after : null;
            $orders = $this->discover($now, $after);

            // Carts still waiting for their sequence stay unhandled, so a full run may have looked only at those. The
            // next run carries on after the last cart here, and starts from the oldest again once it gets to the end.
            // The cursor holds the column `discover()` orders by, which can be a moment off the order's own
            // `dateUpdated`. It's read before enrolling, so an event handler that saves the cart can't move it.
            $lastUpdated = $orders ? (new Query())->select(['id', 'dateUpdated'])->from([CraftTable::ELEMENTS])->where(['id' => array_map(static fn(Order $order) => $order->id, $orders)])->pairs() : [];
            $cursorAt = static function(Order $order) use ($lastUpdated): ?array {
                $updated = $lastUpdated[$order->id] ?? null;

                return is_string($updated) && $updated !== '' ? ['dateUpdated' => $updated, 'id' => $order->id] : null;
            };
            $cursor = count($orders) >= AbandonedCart::$plugin->getSettings()->maxEnrollmentsPerRun ? $cursorAt(end($orders)) : null;

            foreach ($orders as $i => $order) {
                // Carts the run doesn't get to stay unhandled, so the next run picks them up, carrying on after the
                // last cart this run got to, or from where this run started if it got to none.
                if (microtime(true) - $started >= self::ENROLL_TIME_LIMIT_SECONDS) {
                    Craft::warning('Abandoned Cart stopped enrolling carts after ' . self::ENROLL_TIME_LIMIT_SECONDS . ' seconds, so the run has time to send. Carts left for the next run: ' . (count($orders) - $i) . '.', __METHOD__);
                    $cursor = $i > 0 ? $cursorAt($orders[$i - 1]) : $after;

                    break;
                }

                $result = $this->enroll($order, $now);

                // A cart left at or before the latest change to the one in recovery comes back ended. Nothing entered
                // recovery, so it isn't counted.
                if ($result instanceof Recovery && $result->getIsActive()) {
                    $summary['enrolled']++;
                } elseif ($result instanceof SkippedCart) {
                    $summary['skipped']++;
                }
            }

            $state->set(State::ENROLLMENT_CURSOR, $cursor);

            // Sending has until the run's time limit, so the whole run fits inside it. Enrolling above stops halfway, so
            // sending normally gets at least half of that time.
            $summary += AbandonedCart::$plugin->getAttempts()->sendDue($now, startedAt: $started);

            // Run Now leaves the last scheduled run alone. On a site where that isn't stored yet, Run Now stores it from
            // run history before this run replaces `LAST_RUN_AT`, since the scheduled runs there may be purged first.
            if ($trigger !== Runs::TRIGGER_RUN_NOW) {
                $state->set(State::LAST_SCHEDULED_RUN_AT, $now->format(DATE_ATOM));
            } elseif (!$state->get(State::LAST_SCHEDULED_RUN_AT)) {
                $lastRunAt = DateTimeHelper::toDateTime($state->get(State::LAST_RUN_AT, '') ?: false) ?: null;
                $lastScheduled = $lastRunAt ? AbandonedCart::$plugin->getRuns()->getLastScheduledRunAt($lastRunAt) : null;

                if ($lastScheduled) {
                    $state->set(State::LAST_SCHEDULED_RUN_AT, $lastScheduled->format(DATE_ATOM));
                }
            }

            $state->set(State::LAST_RUN_AT, $now->format(DATE_ATOM));
            $state->set(State::LAST_RUN_SUMMARY, $summary);
            $state->set(State::LAST_RUN_ACTIVITY_AT, (new DateTime())->format(DATE_ATOM));
            AbandonedCart::$plugin->getRuns()->record($trigger, $now, (int)round((microtime(true) - $started) * 1000), $summary);

            // The command line's PHP is what a cron job needs, and a web request can't see it.
            if ($trigger === Runs::TRIGGER_CONSOLE && PHP_BINARY && $state->get(State::CLI_PHP_BINARY) !== PHP_BINARY) {
                $state->set(State::CLI_PHP_BINARY, PHP_BINARY);
            }

            return $summary;
        } finally {
            $mutex->release(self::RUN_LOCK);
        }
    }

    public function queueRunIfDue(): void
    {
        // A queued run would only be skipped while Commerce is disabled or migrations are pending.
        if (!$this->_isCommerceEnabled() || $this->_isUpdatePending()) {
            return;
        }

        try {
            $state = AbandonedCart::$plugin->getState();

            // Measured from when the last run started or finished, so a cron run that's still working, or finished
            // moments before the next one starts, doesn't look overdue. Runs from before that was recorded only have
            // their start time.
            $lastRun = $state->get(State::LAST_RUN_ACTIVITY_AT) ?: $state->get(State::LAST_RUN_AT, '');
            $last = max(strtotime((string)$lastRun) ?: 0, strtotime((string)$state->get(State::LAST_QUEUED_AT, '')) ?: 0);

            if (time() - $last < self::AUTO_RUN_INTERVAL_SECONDS || !AbandonedCart::$plugin->getSequences()->getEnabledSequences()) {
                return;
            }

            // A run that has outlasted the interval is still doing the work, and records itself when it finishes. Count
            // it as activity so later requests wait another interval rather than each probing the lock.
            if ($this->_isRunInProgress()) {
                $state->set(State::LAST_RUN_ACTIVITY_AT, (new DateTime())->format(DATE_ATOM));

                return;
            }

            $state->set(State::LAST_QUEUED_AT, (new DateTime())->format(DATE_ATOM));
            Craft::$app->getQueue()->push(new ProcessRecoveries());
        } catch (Throwable $e) {
            Craft::warning('Abandoned Cart couldn’t queue a scheduler run: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Carts that have been idle long enough for at least one switched-on sequence and haven't been handled for this
     * abandonment yet. Carts that changed while in recovery move their remaining emails later instead, unless their email address
     * changed, which ends the recovery so the cart is picked up again for the new address. `$after` holds
     * the `dateUpdated` and `id` of the last cart an earlier run looked at, to carry on from there.
     *
     * @return Order[]
     */
    public function discover(DateTime $now, ?array $after = null): array
    {
        $sequences = AbandonedCart::$plugin->getSequences()->getEnabledSequences();

        if (!$sequences) {
            return [];
        }

        $this->rescheduleChangedCarts();

        $minAbandon = min(array_map(static fn(Sequence $sequence): int => $sequence->getAbandonedAfterMinutes(), $sequences));
        $maxReach = max(array_map(static fn(Sequence $sequence): int => $sequence->getAbandonedAfterMinutes() + $sequence->getRecoveryWindowMinutes(), $sequences));
        $latest = $this->_getDateBefore($now, $minAbandon);
        $earliest = $this->_getDateBefore($now, $maxReach);

        // Without its record, a cart that was stopped or skipped looks like one that was never picked up, so carts last
        // changed before the history purge's cutoff aren't read, even once a sequence's reach is made longer.
        $purgedBefore = DateTimeHelper::toDateTime(AbandonedCart::$plugin->getState()->get(State::HISTORY_PURGED_BEFORE) ?: false);

        if ($purgedBefore) {
            $earliest = max($earliest, $purgedBefore);
        }

        // A sequence only takes carts that became abandoned after it was switched on, the same check `enroll()` makes.
        // Carts too old for every sequence aren't worth reading.
        $cutoffs = [];

        foreach ($sequences as $sequence) {
            if ($cutoff = $this->_getEnrollmentCutoff($sequence)) {
                $cutoffs[] = $cutoff;
            }
        }

        if ($cutoffs && count($cutoffs) === count($sequences)) {
            $earliest = max($earliest, min($cutoffs));
        }

        // A record covers its cart until the customer changes it. That moves both the element's `dateUpdated` and the
        // order's own, which `abandonedAt` comes from, but each can also move without the customer, so either one
        // covering the cart is enough. Trashing a cart, restoring it, and saving its addresses (which can leave the
        // element a second later than the order) only move the element's. Commerce can update the order's row on its own.
        $handled = static fn(string $table): Query => (new Query())
            ->from(['h' => $table])
            ->where('[[h.orderId]] = [[elements.id]]')
            ->andWhere(['or', '[[h.abandonedAt]] >= [[elements.dateUpdated]]', '[[h.abandonedAt]] >= [[commerce_orders.dateUpdated]]']);

        $query = Order::find()
            ->isCompleted(false)
            ->hasLineItems(true)
            ->email(':notempty:')
            // Neither `dateUpdated` nor `isCompleted` is indexed, so on their own every order the store has ever taken
            // is read on each run. Commerce only gives an order a status when it's completed, and indexes that column,
            // so this finds the carts through the index.
            ->andWhere(['commerce_orders.orderStatusId' => null])
            // A cart in recovery that changes moves its emails later instead. Only so many are moved each run, so one
            // still waiting for that stays out, rather than entering recovery a second time.
            ->andWhere(['not exists', (new Query())->from(['a' => Table::RECOVERIES])->where('[[a.orderId]] = [[elements.id]]')->andWhere(['a.status' => Recovery::STATUS_ACTIVE])])
            ->dateUpdated(['and', '<= ' . $latest->format(DATE_ATOM), '>= ' . $earliest->format(DATE_ATOM)])
            ->andWhere(['not exists', $handled(Table::RECOVERIES)])
            ->andWhere(['not exists', $handled(Table::SKIPPED_CARTS)])
            ->orderBy(['elements.dateUpdated' => SORT_ASC, 'elements.id' => SORT_ASC])
            ->limit(AbandonedCart::$plugin->getSettings()->maxEnrollmentsPerRun)
            ->status(null);

        // The purge goes by a record's `abandonedAt`, which comes from the order's own `dateUpdated`. Restoring a cart from
        // the trash only moves the element's, and a resave can move only the order's, so the cutoff applies to both.
        if ($purgedBefore) {
            $query->andWhere(['>=', 'commerce_orders.dateUpdated', Db::prepareDateForDb($purgedBefore)]);
        }

        $afterUpdated = $after['dateUpdated'] ?? null;
        $afterId = $after['id'] ?? null;

        // A malformed cursor is ignored rather than compared against the column, which some databases reject.
        if (is_string($afterUpdated) && $afterUpdated !== '' && is_int($afterId)) {
            $query->andWhere([
                'or',
                ['>', 'elements.dateUpdated', $afterUpdated],
                ['and', ['elements.dateUpdated' => $afterUpdated], ['>', 'elements.id', $afterId]],
            ]);
        }

        return $query->all();
    }

    /**
     * Enrols a cart in the first sequence it matches, or records why it was skipped. Returns null when the cart
     * matches a sequence that isn't ready for it yet, so it's looked at again next run. A cart the customer left at or
     * before their latest change to the one already in recovery doesn't enter recovery, and its ended record is
     * returned instead.
     */
    public function enroll(Order $order, DateTime $now): Recovery|SkippedCart|null
    {
        $abandonedAt = DateTimeHelper::toDateTime($order->dateUpdated) ?: $now;

        try {
            $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer((string)$order->getEmail(), $order->getCustomerId());
        } catch (YiiInvalidArgumentException $e) {
            // A plugin or module refused the new customer, so this cart is left out rather than stopping the run.
            return $this->skip($order, null, $abandonedAt, SkippedCart::REASON_CANCELLED, $e->getMessage());
        }

        $settings = AbandonedCart::$plugin->getSettings();

        if ($customer->status === Customer::STATUS_DO_NOT_EMAIL) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_DO_NOT_EMAIL);
        }

        if ($customer->status === Customer::STATUS_UNSUBSCRIBED) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_UNSUBSCRIBED);
        }

        if (in_array($customer->getDomain(), $settings->getBlockedDomains(), true)) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_BLOCKED_DOMAIN, $customer->getDomain());
        }

        if (!$this->hasConsent($order, $customer)) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_NO_CONSENT);
        }

        if ($settings->returningCustomersOnly && AbandonedCart::$plugin->getAudiences()->countPreviousOrders($order) === 0) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_NOT_RETURNING);
        }

        // A customer follows one cart at a time. A newer cart takes over the recovery already under way, keeping its
        // sequence and schedule, so the customer isn't emailed more often and later emails show what's in the cart now.
        $activeRecoveries = $this->_getActiveRecoveriesForCustomer($customer->id);

        foreach ($activeRecoveries as $current) {
            if ($current->orderId !== $order->id && $current->getSequence()) {
                return $this->_takeOver($current, $order, $customer, $abandonedAt, $now);
            }
        }

        $sequence = null;

        foreach (AbandonedCart::$plugin->getSequences()->getEnabledSequences() as $candidate) {
            if (!AbandonedCart::$plugin->getAudiences()->matches($candidate, $order)) {
                continue;
            }

            // A cart counts as abandoned once it's been idle for Abandoned After. Carts that reached that point before a
            // sequence was switched on carry on to the next one, as if it weren't live yet.
            $cutoff = $this->_getEnrollmentCutoff($candidate);

            if ($cutoff && $abandonedAt < $cutoff) {
                continue;
            }

            $idleMinutes = ($now->getTimestamp() - $abandonedAt->getTimestamp()) / 60;

            if ($idleMinutes < $candidate->getAbandonedAfterMinutes()) {
                return null;
            }

            $sequence = $candidate;

            break;
        }

        if (!$sequence) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_NO_SEQUENCE);
        }

        // A recovery reaches here only when its sequence was deleted. It has nothing left to send, but its cart is
        // still the one the customer last changed, so an older cart doesn't replace it, as with a takeover. Nothing has
        // been written since the takeover loop, so its list still holds.
        foreach ($activeRecoveries as $current) {
            if ($current->orderId !== $order->id && !$this->_isNewerCart($current, $abandonedAt)) {
                return $this->_endOlderCart($current, $order, $customer, $abandonedAt, $now);
            }
        }

        if ($this->_wasContactedRecently($customer, $sequence, $now, $order)) {
            return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_CONTACT_LIMIT);
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_ENROLL)) {
            $event = new EnrollmentEvent(['order' => $order, 'customer' => $customer, 'sequence' => $sequence]);
            $this->trigger(self::EVENT_BEFORE_ENROLL, $event);

            if (!$event->isValid) {
                return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_CANCELLED, $event->skipReason);
            }
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // A customer only follows one cart at a time, so a newer cart replaces an older one still in recovery.
            foreach ($this->_getActiveRecoveriesForCustomer($customer->id) as $older) {
                if ($older->orderId !== $order->id) {
                    $this->endRecovery($older, Recovery::END_NEWER_CART);
                }
            }

            $versionId = AbandonedCart::$plugin->getSequences()->getCurrentVersionId($sequence);
            $snapshot = Json::decode((string)(new Query())->select(['snapshot'])->from([Table::SEQUENCE_VERSIONS])->where(['id' => $versionId])->scalar());

            $record = new RecoveryRecord();
            $record->orderId = $order->id;
            $record->customerId = $customer->id;
            $record->siteId = $this->_getOrderSiteId($order);
            $record->sequenceId = $sequence->id;
            $record->sequenceVersionId = $versionId;
            $record->status = Recovery::STATUS_ACTIVE;
            $record->cartTotal = (float)$order->getTotal();
            $record->currency = $order->currency;
            $record->attributionWindowMinutes = $sequence->getAttributionWindowMinutes();
            $record->abandonedAt = Db::prepareDateForDb($abandonedAt);
            $record->expiresAt = Db::prepareDateForDb((clone $abandonedAt)->add(new DateInterval('PT' . ($sequence->getAbandonedAfterMinutes() + $sequence->getRecoveryWindowMinutes()) . 'M')));
            $record->save(false);

            $recovery = $this->getRecoveryById($record->id);

            AbandonedCart::$plugin->getAttempts()->scheduleAttempts($recovery, $snapshot['emails'] ?? [], $sequence->getAbandonedAfterMinutes());
            AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_ENROLLED, null, ['sequence' => $sequence->name]);

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_ENROLL)) {
            $this->trigger(self::EVENT_AFTER_ENROLL, new RecoveryEvent(['recovery' => $recovery]));
        }

        return $recovery;
    }

    public function skip(Order $order, ?Customer $customer, DateTime $abandonedAt, string $reason, ?string $detail = null): SkippedCart
    {
        $record = new SkippedCartRecord();
        $record->orderId = $order->id;
        $record->customerId = $customer?->id;
        $record->siteId = $this->_getOrderSiteId($order);
        $record->reason = $reason;
        $record->detail = $detail ? mb_substr($detail, 0, 255) : null;
        $record->cartTotal = (float)$order->getTotal();
        $record->currency = $order->currency;
        $record->abandonedAt = Db::prepareDateForDb($abandonedAt);
        $record->save(false);

        $skipped = $this->getSkippedCartById($record->id);

        if ($this->hasEventHandlers(self::EVENT_AFTER_SKIP)) {
            $this->trigger(self::EVENT_AFTER_SKIP, new SkippedCartEvent(['skippedCart' => $skipped]));
        }

        return $skipped;
    }

    public function hasConsent(Order $order, Customer $customer): bool
    {
        $handle = AbandonedCart::$plugin->getSettings()->consentFieldHandle;
        $consent = true;

        if ($handle) {
            $consent = $this->_readConsent($order, $handle) ?? $this->_readConsent($order->getCustomer(), $handle) ?? false;
        }

        if ($this->hasEventHandlers(self::EVENT_RESOLVE_CONSENT)) {
            $event = new ConsentEvent(['order' => $order, 'customer' => $customer, 'hasConsent' => $consent]);
            $this->trigger(self::EVENT_RESOLVE_CONSENT, $event);
            $consent = $event->hasConsent;
        }

        return $consent;
    }

    /**
     * Returns the field consent is read from for a consent field handle, found as `hasConsent()` finds it: the order
     * field layout's field, else the user field layout's, or the field with that handle when it's on neither layout.
     * Returns null when no field has the handle, or when the layouts hold the field only more than once and none of
     * them keeps its handle, so nothing can be read.
     */
    public function getConsentField(?string $handle): ?FieldInterface
    {
        if (!$handle) {
            return null;
        }

        $fields = Craft::$app->getFields();
        $layouts = [$fields->getLayoutByType(Order::class), $fields->getLayoutByType(User::class)];

        foreach ($layouts as $layout) {
            if ($field = $this->_getConsentLayoutField($layout, $handle)) {
                return $field;
            }
        }

        $field = $fields->getFieldByHandle($handle);

        // A layout holds the field, but only more than once, so the engine reads none of them.
        foreach ($layouts as $layout) {
            if ($field && $layout?->getFieldById($field->id)) {
                return null;
            }
        }

        return $field;
    }

    /**
     * Ends recoveries when a customer completes an order. A recovery is credited to the email that earned it: the
     * last one whose link restored the cart, or else the last one sent, as long as the order came within the
     * attribution window of that email. The customer may buy from another cart, such as on another device or after
     * signing in, so any order by the same customer ends their recovery too, and earns the same credit, even once
     * the recovery period has ended. An order is credited to one recovery only, so once one has it, the customer's
     * other recoveries end without it.
     */
    public function handleCompletedOrder(Order $order): void
    {
        $customers = AbandonedCart::$plugin->getCustomers();
        $customer = $order->getEmail() ? $customers->getCustomerByEmail($order->getEmail()) : null;

        // Opting in on this order is the customer's own, fresh choice, so it undoes an earlier unsubscribe. A value
        // already saved on their account isn't, as the unsubscribe is the more recent decision. Nor is the value on
        // a cart they had a recovery for before unsubscribing, as the field was already on for it then.
        // For a customer on Do Not Email, it undoes the unsubscribe kept underneath it, and Do Not Email stays.
        $handle = AbandonedCart::$plugin->getSettings()->consentFieldHandle;
        $isUnsubscribedUnderDoNotEmail = $customer?->status === Customer::STATUS_DO_NOT_EMAIL && ($customer->previousStatus['status'] ?? null) === Customer::STATUS_UNSUBSCRIBED;
        $isUnsubscribed = $customer?->status === Customer::STATUS_UNSUBSCRIBED || $isUnsubscribedUnderDoNotEmail;

        if ($isUnsubscribed && $handle && $this->_readConsent($order, $handle) === true && !$this->_hadRecoveryBeforeUnsubscribe($order, $customer, $isUnsubscribedUnderDoNotEmail)) {
            $customers->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_CHECKOUT);
        }

        $row = $this->_createRecoveryQuery()
            ->where(['orderId' => $order->id])
            ->andWhere(['not', ['status' => Recovery::STATUS_RECOVERED]])
            ->orderBy(['abandonedAt' => SORT_DESC])
            ->one();

        // The order's own cart comes first, so when the order also falls within another cart's attribution window, such
        // as one that started after this cart's recovery ended, the cart that was bought keeps the credit.
        $credited = $row && $this->_settleRecovery(new Recovery($row), $order);

        // Each email address used by the account can have a recovery within the attribution window.
        $userId = $order->getCustomerId();
        $customerIds = $userId ? (new Query())->select(['id'])->from([Table::CUSTOMERS])->where(['userId' => $userId])->column() : [];

        if ($customer) {
            $customerIds[] = $customer->id;
        }

        // When the order can only credit one of these, the newest cart takes it, whichever of the customer's records
        // it's under. They come newest first.
        foreach ($this->_getUnsettledRecoveriesForCustomers(array_unique($customerIds), $order) as $recovery) {
            $credited = $this->_settleRecovery($recovery, $order, !$credited) || $credited;
        }
    }

    public function endRecovery(Recovery $recovery, string $reason): void
    {
        if (!$recovery->getIsActive()) {
            return;
        }

        // A recovery period can be over for a while before a run ends the recovery, so a change made by then can be the
        // customer coming back, which is a new abandonment.
        $isPeriodOver = in_array($reason, [Recovery::END_FINISHED, Recovery::END_EXPIRED], true);

        Db::update(Table::RECOVERIES, [
            'status' => Recovery::STATUS_ENDED,
            'endReason' => $reason,
            'endedAt' => Db::prepareDateForDb(new DateTime()),
        ] + ($isPeriodOver ? [] : $this->_getUnseenCartChange($recovery)), ['id' => $recovery->id, 'status' => Recovery::STATUS_ACTIVE]);

        $label = Recovery::endReasonLabels()[$reason] ?? $reason;
        AbandonedCart::$plugin->getAttempts()->cancelScheduled($recovery, mb_strtolower($label));
        AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_ENDED, null, ['reason' => $label]);

        if ($this->hasEventHandlers(self::EVENT_AFTER_END)) {
            $this->trigger(self::EVENT_AFTER_END, new RecoveryEvent(['recovery' => $this->getRecoveryById($recovery->id)]));
        }
    }

    public function endRecoveriesForCustomer(Customer $customer, string $reason): void
    {
        foreach ($this->_getActiveRecoveriesForCustomer($customer->id) as $recovery) {
            $this->endRecovery($recovery, $reason);
        }
    }

    /**
     * Ends recoveries whose time is up or whose cart is gone. Returns how many ended.
     */
    public function sweep(DateTime $now): int
    {
        $ended = 0;

        // Deleting a cart from Commerce's Orders screen only trashes it, so its recovery keeps the `orderId` until the
        // cart is permanently deleted. A trashed cart ends its recovery as deleted straight away, not once its next
        // email falls due. The flag comes from the query that picks the rows, so a cart restored in between isn't ended
        // as expired before its time.
        $trashed = (new Query())
            ->select(['e.id'])
            ->from(['e' => CraftTable::ELEMENTS])
            ->where('[[e.id]] = ' . Table::RECOVERIES . '.[[orderId]]')
            ->andWhere(['not', ['e.dateDeleted' => null]]);

        $rows = $this->_createRecoveryQuery()
            ->addSelect(['trashedOrderId' => $trashed])
            ->where(['status' => Recovery::STATUS_ACTIVE])
            ->andWhere(['or', ['<=', 'expiresAt', Db::prepareDateForDb($now)], ['orderId' => null], ['exists', $trashed]])
            ->limit(500)
            ->all();

        foreach ($rows as $row) {
            $isTrashed = !empty($row['trashedOrderId']);
            unset($row['trashedOrderId']);
            $recovery = new Recovery($row);

            if (!$recovery->orderId || $isTrashed) {
                $this->endRecovery($recovery, Recovery::END_ORDER_REMOVED);
            } else {
                // A failed email wasn't sent either, so its recovery ran out before every email went out rather than
                // finishing them, which is how the Overview counts it too.
                $unsent = (int)(new Query())->from([Table::ATTEMPTS])->where(['recoveryId' => $recovery->id, 'status' => [Attempt::STATUS_SCHEDULED, Attempt::STATUS_SENDING, Attempt::STATUS_FAILED]])->count();
                $this->endRecovery($recovery, $unsent ? Recovery::END_EXPIRED : Recovery::END_FINISHED);
            }

            $ended++;
        }

        return $ended;
    }

    /**
     * When a cart in recovery changes, its next emails move later by the same amount: the customer is still shopping.
     * The recovery takes the cart's current value too, so its value stays the cart's worth at the Abandoned date.
     * A cart whose email address changed ends its recovery instead, so the cart is picked up again for the new address.
     */
    public function rescheduleChangedCarts(): void
    {
        $rows = (new Query())
            ->select(['r.id', 'r.orderId', 'r.abandonedAt', 'o.dateUpdated', 'o.total'])
            ->from(['r' => Table::RECOVERIES])
            ->innerJoin(['elements' => '{{%elements}}'], '[[elements.id]] = [[r.orderId]]')
            ->innerJoin(['o' => '{{%commerce_orders}}'], '[[o.id]] = [[r.orderId]]')
            // Only a change that moves both dates is the customer's, as in `discover()`. Trashing a cart, restoring it
            // and saving its addresses only move the element's, and Commerce can update the order's row on its own. A
            // trashed cart's recovery ends in the sweep instead.
            ->where(['r.status' => Recovery::STATUS_ACTIVE, 'o.isCompleted' => false, 'elements.dateDeleted' => null])
            ->andWhere('[[o.dateUpdated]] > [[r.abandonedAt]]')
            ->andWhere('[[elements.dateUpdated]] > [[r.abandonedAt]]')
            ->limit(500)
            ->all();

        foreach ($rows as $row) {
            // The recovery follows the customer whose address the cart had when it was abandoned. Its emails would
            // otherwise go to the new address without that address's own checks, carrying this customer's
            // unsubscribe link. The recovery keeps its time, which is before the change, so once the cart has been
            // left for long enough it's picked up again for the new address as a new abandonment. Only carts that
            // changed are loaded, once for each change.
            $recovery = $this->getRecoveryById((int)$row['id']);
            $order = Order::find()->id((int)$row['orderId'])->status(null)->one();

            if ($recovery && $order && $this->hasCartEmailChanged($recovery, $order)) {
                $this->endRecovery($recovery, Recovery::END_EMAIL_CHANGED);

                continue;
            }

            $from = DateTimeHelper::toDateTime($row['abandonedAt']);
            $to = DateTimeHelper::toDateTime($row['dateUpdated']);
            $seconds = $to->getTimestamp() - $from->getTimestamp();

            // `total` is what `Order::getTotal()` returned when the cart was last saved, the same value enrolment stores.
            Db::update(Table::RECOVERIES, ['abandonedAt' => Db::prepareDateForDb($to), 'cartTotal' => (float)$row['total']], ['id' => $row['id']]);

            foreach ((new Query())->select(['id', 'dueAt'])->from([Table::ATTEMPTS])->where(['recoveryId' => $row['id'], 'status' => Attempt::STATUS_SCHEDULED])->all() as $attempt) {
                // Move by elapsed time, not clock time: `modify()` would gain or lose an hour across a daylight saving
                // change.
                $due = DateTimeHelper::toDateTime($attempt['dueAt']);
                $due->setTimestamp($due->getTimestamp() + $seconds);
                Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb($due)], ['id' => $attempt['id']]);
            }

            AbandonedCart::$plugin->getActivities()->log((int)$row['id'], Activities::TYPE_RESCHEDULED);
        }
    }

    /**
     * Whether the cart's email address now belongs to another customer than the one the recovery follows, or to no
     * customer yet. It's matched the way enrolment finds a cart's customer, so an address the customer lookup treats
     * as the same one, such as a different letter case, a punycode domain or a form the database's collation matches,
     * isn't a change.
     */
    public function hasCartEmailChanged(Recovery $recovery, Order $order): bool
    {
        if (!$recovery->customerId) {
            return false;
        }

        return AbandonedCart::$plugin->getCustomers()->getCustomerByEmail((string)$order->getEmail())?->id !== $recovery->customerId;
    }

    public function getUrls(Recovery $recovery, ?Attempt $attempt = null): array
    {
        $security = Craft::$app->getSecurity();
        $customer = $recovery->getCustomer();
        // Padding is dropped so the tokens only use URL path characters; decoding doesn't need it.
        $recoverToken = rtrim(StringHelper::base64UrlEncode($security->hashData($recovery->uid . ':' . ($attempt?->uid ?? ''))), '=');
        $unsubscribeToken = rtrim(StringHelper::base64UrlEncode($security->hashData((string)$customer?->uid)), '=');
        // Craft keeps a deleted site in the trash, so the recovery still has its ID, but links can't be built on it. They
        // use the current site instead, as a cart picked up after its site was deleted does.
        $siteId = $recovery->siteId && Craft::$app->getSites()->getSiteById($recovery->siteId, true) ? $recovery->siteId : null;
        $recoverUrl = UrlHelper::siteUrl('abandoned-cart/recover/' . $recoverToken, null, null, $siteId);
        $unsubscribeUrl = UrlHelper::siteUrl('abandoned-cart/unsubscribe/' . $unsubscribeToken, null, null, $siteId);

        if ($this->hasEventHandlers(self::EVENT_DEFINE_URLS)) {
            $event = new DefineUrlsEvent(['recovery' => $recovery, 'attempt' => $attempt, 'recoverUrl' => $recoverUrl, 'unsubscribeUrl' => $unsubscribeUrl]);
            $this->trigger(self::EVENT_DEFINE_URLS, $event);
            $recoverUrl = $event->recoverUrl;
            $unsubscribeUrl = $event->unsubscribeUrl;
        }

        return ['recoverUrl' => $recoverUrl, 'unsubscribeUrl' => $unsubscribeUrl];
    }

    /**
     * Returns [recovery, attempt] for a recovery link, or null when the link is invalid.
     */
    public function resolveRecoverToken(string $token): ?array
    {
        $data = Craft::$app->getSecurity()->validateData(StringHelper::base64UrlDecode($token));

        if (!is_string($data) || !str_contains($data, ':')) {
            return null;
        }

        [$recoveryUid, $attemptUid] = explode(':', $data, 2);
        $recovery = $this->getRecoveryByUid($recoveryUid);

        if (!$recovery) {
            return null;
        }

        $attempt = null;

        if ($attemptUid) {
            $attemptId = (new Query())->select(['id'])->from([Table::ATTEMPTS])->where(['uid' => $attemptUid, 'recoveryId' => $recovery->id])->scalar();
            $attempt = $attemptId ? AbandonedCart::$plugin->getAttempts()->getAttemptById((int)$attemptId) : null;
        }

        return [$recovery, $attempt];
    }

    public function resolveUnsubscribeToken(string $token): ?Customer
    {
        $uid = Craft::$app->getSecurity()->validateData(StringHelper::base64UrlDecode($token));

        if (!is_string($uid) || !$uid) {
            return null;
        }

        $id = (new Query())->select(['id'])->from([Table::CUSTOMERS])->where(['uid' => $uid])->scalar();

        return $id ? AbandonedCart::$plugin->getCustomers()->getCustomerById((int)$id) : null;
    }

    /**
     * Applies an email's discount code to a cart, replacing any coupon code it has. Saving the order would make it look
     * changed, which moves the remaining emails later, so the cart keeps the time the customer last changed it. A
     * recovery link restores its cart with `reopenCart()` instead, which keeps a working code the customer applied.
     */
    public function applyDiscountCode(Order $order, string $couponCode): void
    {
        $this->_keepLastChanged($order, function() use ($order, $couponCode): void {
            $order->couponCode = $couponCode;
            Craft::$app->getElements()->saveElement($order, false);
        });
    }

    /**
     * Puts the cart a recovery link restores into the visitor's session, applying the email's discount code if it has
     * one and the cart has no coupon code that Commerce still accepts. Commerce saves a cart when it's loaded with a
     * different IP address, language, site or payment currency than last time, such as a reminder opened on a phone, and
     * that save would make the cart look changed and move the remaining emails later. It does the same when the store's
     * settings have it fill in an address, shipping method or payment source the cart doesn't have. All of that is
     * brought up to date here instead, in a save that keeps the time the customer last changed the cart, so the Return
     * Page loads it with nothing to update. Commerce removes items that can no longer be bought when it saves the cart,
     * so a cart that save leaves empty isn't put into the session, and the visitor keeps any other cart they had.
     */
    public function reopenCart(Order $order, ?string $couponCode = null): void
    {
        $changed = false;

        // A Commerce cart holds one coupon code, so the email's code would replace a code the customer applied
        // themselves, which may be worth more, and every later click would replace it again. Their own code is kept
        // unless Commerce no longer accepts it, such as a sale code that has ended, because Commerce would remove it the next
        // time it validates the cart and leave the customer with no discount.
        if ($couponCode && $order->couponCode !== $couponCode && (!$order->couponCode || !Commerce::getInstance()->getDiscounts()->orderCouponAvailable($order))) {
            $order->couponCode = $couponCode;
            $changed = true;
        }

        // Commerce compares these loosely when it loads a cart, so they're compared the same way.
        foreach ($this->_getCartRequestValues($order) as $attribute => $value) {
            if ($order->$attribute != $value) {
                $order->$attribute = $value;
                $changed = true;
            }
        }

        if ($this->_autoSetCartDetails($order)) {
            $changed = true;
        }

        if ($changed) {
            $this->_keepLastChanged($order, fn() => Craft::$app->getElements()->saveElement($order, false));

            if (!$order->getLineItems()) {
                return;
            }
        }

        $carts = Commerce::getInstance()->getCarts();
        $carts->forgetCart();
        $carts->setSessionCartNumber($order->number);
    }

    public function recordVisit(Recovery $recovery, ?Attempt $attempt, string $result): void
    {
        Db::insert(Table::VISITS, [
            'recoveryId' => $recovery->id,
            'attemptId' => $attempt?->id,
            'result' => $result,
        ]);

        if ($result === 'restored') {
            AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_CLICKED, $attempt?->id, ['position' => $attempt?->position]);
        }
    }

    public function purgeHistory(): void
    {
        $now = new DateTime();
        $days = max(AbandonedCart::$plugin->getSettings()->historyRetentionDays, 30);
        $cutoff = $this->_getDateBefore($now, $days, 'days');

        // discover() only knows a cart was stopped, skipped or taken over while its record exists, so records are kept
        // while an unchanged cart is still within a sequence's reach. Switched-off sequences count, as they can be switched back on.
        $sequences = AbandonedCart::$plugin->getSequences()->getAllSequences();
        $reach = max(array_map(static fn(Sequence $sequence): int => $sequence->getAbandonedAfterMinutes() + $sequence->getRecoveryWindowMinutes(), $sequences) ?: [0]);
        $cutoff = min($cutoff, $this->_getDateBefore($now, $reach));

        // `discover()` doesn't read carts last changed before the cutoff, so a reach made longer later can't bring back
        // carts whose records are gone. An earlier cutoff than one already used doesn't replace it, as those records
        // have already been removed.
        $state = AbandonedCart::$plugin->getState();
        $purgedBefore = DateTimeHelper::toDateTime($state->get(State::HISTORY_PURGED_BEFORE) ?: false);

        if (!$purgedBefore || $cutoff > $purgedBefore) {
            $state->set(State::HISTORY_PURGED_BEFORE, $cutoff->format(DATE_ATOM));
        }

        $cutoff = Db::prepareDateForDb($cutoff);

        // Deleting a recovery also deletes its sent attempts. A new cart can enter a different sequence, so a
        // delivery still within any configured Contact Limit must survive even when its cart no longer exists.
        $contactMinutes = max([AbandonedCart::$plugin->getSettings()->contactLimitMinutes, ...array_map(static fn(Sequence $sequence): int => $sequence->getContactLimitMinutes(), $sequences)]);
        $recentlySent = (new Query())
            ->select(['recoveryId'])
            ->from(Table::ATTEMPTS)
            ->where(['status' => Attempt::STATUS_SENT])
            ->andWhere(['>=', 'sentAt', Db::prepareDateForDb($this->_getDateBefore($now, $contactMinutes))]);

        Db::delete(Table::RECOVERIES, ['and', ['not', ['status' => Recovery::STATUS_ACTIVE]], ['<', 'abandonedAt', $cutoff], ['not in', 'id', $recentlySent]]);
        Db::delete(Table::SKIPPED_CARTS, ['<', 'abandonedAt', $cutoff]);
        AbandonedCart::$plugin->getRuns()->purge();
    }


    // Private Methods
    // =========================================================================

    /**
     * The earliest a cart can have been left for a sequence to take it, or null when it takes carts of any age. A cart
     * that had already been idle for Abandoned After when the sequence was switched on is too old. That goes by the
     * Abandoned After of that moment, so making it longer later doesn't bring in carts the sequence has passed over.
     */
    private function _getEnrollmentCutoff(Sequence $sequence): ?DateTime
    {
        if (!$sequence->enrollmentStartedAt) {
            return null;
        }

        $minutes = $sequence->enrollmentAbandonedAfterMinutes ?? $sequence->getAbandonedAfterMinutes();

        return $this->_getDateBefore($sequence->enrollmentStartedAt, $minutes);
    }

    /**
     * The date a setting's length of time before `$date`, but no earlier than 1970, which is before any cart. A very
     * long time, such as 999,999 days to keep history for good, would otherwise give a date before the year 1, which
     * databases refuse.
     */
    private function _getDateBefore(DateTime $date, int $amount, string $unit = 'minutes'): DateTime
    {
        [$seconds, $format] = $unit === 'days' ? [86400, 'P%dD'] : [60, 'PT%dM'];
        $amount = min($amount, intdiv($date->getTimestamp(), $seconds));

        return (clone $date)->sub(new DateInterval(sprintf($format, $amount)));
    }

    /**
     * Runs `$save` on the order without the cart looking changed. The scheduler treats a newer `dateUpdated` as the
     * customer changing the cart, so it's put back to the time the customer last changed it.
     */
    private function _keepLastChanged(Order $order, callable $save): void
    {
        $lastChanged = Db::prepareDateForDb($order->dateUpdated);
        $save();

        if ($lastChanged) {
            $this->_setLastChanged($order->id, $lastChanged, $lastChanged);
            $order->dateUpdated = DateTimeHelper::toDateTime($lastChanged);
        }
    }

    /**
     * Keeps a customer's carts from looking changed when they sign in to follow a recovery link. Commerce puts their
     * cart in the session as they sign in, and saves it to give it a new number (5.7.10 and later), or when the browser
     * already has it and its IP address, language or site is different. Only the dates of a cart saved during the
     * sign-in are put back, so a change the customer made before it, such as on another device, still counts, and so
     * does one they make to another of their carts meanwhile. A sign-in that doesn't lead to a link is left alone.
     */
    private function _keepLastChangedAtSignIn(UserEvent $event): void
    {
        // The login page sends the customer back to the link, which is the return URL until they've signed in. Someone
        // Craft remembers is signed in by their cookie while the link itself loads, without seeing the login page.
        $url = $event->cookieBased ? Craft::$app->getRequest()->getAbsoluteUrl() : Craft::$app->getUser()->getReturnUrl('');

        if (!preg_match('#abandoned-cart(/recover/|-restore\b)#', urldecode($url))) {
            return;
        }

        // When each of the customer's carts last changed. Commerce picks which one to restore, and it may not be the
        // one the link is for. A replica can be behind, and an old date would hide a change the customer just made.
        $carts = Craft::$app->getDb()->useMaster(fn() => (new Query())
            ->select(['o.id', 'elementUpdated' => 'e.dateUpdated', 'orderUpdated' => 'o.dateUpdated'])
            ->from(['o' => CommerceTable::ORDERS])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[o.id]]')
            ->where(['o.customerId' => $event->identity->getId(), 'o.isCompleted' => false])
            ->indexBy('id')
            ->all());

        $putBack = function(ElementEvent $event) use ($carts): void {
            $dates = $event->element instanceof Order ? $carts[$event->element->id] ?? null : null;

            if ($dates) {
                try {
                    $this->_setLastChanged($event->element->id, $dates['elementUpdated'], $dates['orderUpdated']);
                } catch (Throwable $e) {
                    Craft::error('Abandoned Cart couldn’t keep the time a customer last changed their cart: ' . $e->getMessage(), __METHOD__);
                }
            }
        };

        // Added now rather than up front, so it's behind Commerce's handler whichever plugin loaded first.
        $finish = function() use (&$finish, $putBack): void {
            Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $putBack);
            Event::off(YiiUser::class, YiiUser::EVENT_AFTER_LOGIN, $finish);
        };

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $putBack);
        Event::on(YiiUser::class, YiiUser::EVENT_AFTER_LOGIN, $finish);
    }

    private function _setLastChanged(int $orderId, string $elementUpdated, string $orderUpdated): void
    {
        Db::update(CraftTable::ELEMENTS, ['dateUpdated' => $elementUpdated], ['id' => $orderId], [], false);
        Db::update(CraftTable::ELEMENTS_SITES, ['dateUpdated' => $elementUpdated], ['elementId' => $orderId], [], false);
        Db::update(CommerceTable::ORDERS, ['dateUpdated' => $orderUpdated], ['id' => $orderId], [], false);
    }

    /**
     * Fills in the details `Carts::getCart()` fills in when the store's settings ask for them and the cart has none, and
     * returns whether that changed the cart. As in Commerce, addresses are only copied for the cart's own customer,
     * signed in. The shipping method comes after them, because the address can decide which methods are available.
     */
    private function _autoSetCartDetails(Order $order): bool
    {
        $userId = Craft::$app->getUser()->getId();
        $addressesSet = $userId && $userId === $order->getCustomerId() && $order->autoSetAddresses();
        $shippingMethodSet = $order->autoSetShippingMethod();
        $paymentSourceSet = $order->autoSetPaymentSource();

        return $addressesSet || $shippingMethodSet || $paymentSourceSet;
    }

    /**
     * The values Commerce's `Carts::getCart()` sets on a cart for the current request, and saves the cart when they
     * differ. The customer stays as it is, so Commerce still handles a visitor signed in to another account.
     */
    private function _getCartRequestValues(Order $order): array
    {
        $request = Craft::$app->getRequest();
        $sites = Craft::$app->getSites();
        $values = [
            'orderLanguage' => Craft::$app->language,
            'orderSiteId' => $sites->getHasCurrentSite() ? $sites->getCurrentSite()->id : $sites->getPrimarySite()->id,
        ];

        if ($request instanceof WebRequest) {
            $values['lastIp'] = $request->getUserIP();
        }

        // Commerce only changes the payment currency when it's locked to this constant.
        if (defined('COMMERCE_PAYMENT_CURRENCY') && Commerce::getInstance()->getPaymentCurrencies()->getAllPaymentCurrencies($order->storeId)->contains('iso', '==', COMMERCE_PAYMENT_CURRENCY)) {
            $values['paymentCurrency'] = COMMERCE_PAYMENT_CURRENCY;
        }

        return $values;
    }

    /**
     * Whether Commerce is installed and enabled. Craft still autoloads its classes while it's disabled, but its plugin
     * instance isn't loaded, and orders can't be loaded without it.
     */
    private function _isCommerceEnabled(): bool
    {
        return Commerce::getInstance() !== null;
    }

    /**
     * Whether Craft's or an enabled plugin's files are newer than its tables, by the schema versions Craft stores once
     * migrations finish. Craft loads those as it starts, so this doesn't query. Older files on newer tables don't count.
     */
    private function _isUpdatePending(): bool
    {
        return Craft::$app->getUpdates()->getIsUpdatePending();
    }

    /**
     * Whether another process holds the run lock. Taking it without waiting and letting it go straight away is the only
     * check every mutex driver supports.
     */
    private function _isRunInProgress(): bool
    {
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire(self::RUN_LOCK)) {
            return true;
        }

        $mutex->release(self::RUN_LOCK);

        return false;
    }

    /**
     * Whether the customer had a recovery for the order's cart that started before they unsubscribed, however it has
     * ended since. Its consent field had to be on for the cart to be enrolled, so that value predates the unsubscribe.
     * An unsubscribe kept under Do Not Email has its date in `previousStatus`.
     */
    private function _hadRecoveryBeforeUnsubscribe(Order $order, Customer $customer, bool $isUnderDoNotEmail): bool
    {
        $unsubscribedAt = $isUnderDoNotEmail ? DateTimeHelper::toDateTime($customer->previousStatus['changedAt'] ?? null) : $customer->statusChangedAt;
        $query = (new Query())
            ->from(Table::RECOVERIES)
            ->where(['orderId' => $order->id, 'customerId' => $customer->id]);

        // An unsubscribed customer's carts aren't enrolled, so a recovery from the same second still came first. Without
        // a date, any of their recoveries for the cart counts.
        if ($unsubscribedAt) {
            $query->andWhere(['<=', 'dateCreated', Db::prepareDateForDb($unsubscribedAt)]);
        }

        return $query->exists();
    }

    private function _readConsent(mixed $element, string $handle): ?bool
    {
        $field = $element && method_exists($element, 'getFieldLayout') ? $this->_getConsentLayoutField($element->getFieldLayout(), $handle) : null;

        if (!$field) {
            return null;
        }

        return (bool)$element->getFieldValue($field->handle);
    }

    /**
     * Finds the consent field in an element's field layout. A layout can give a field its own handle, while General
     * Settings lists each field under the field's handle, so the layout's copy of that field counts too. When the
     * layout holds the field more than once and none of them keeps the field's handle, it could mean any of them, so
     * none is read.
     */
    private function _getConsentLayoutField(?FieldLayout $layout, string $handle): ?FieldInterface
    {
        if (!$layout) {
            return null;
        }

        if ($field = $layout->getFieldByHandle($handle)) {
            return $field;
        }

        $field = Craft::$app->getFields()->getFieldByHandle($handle);

        if (!$field) {
            return null;
        }

        $instances = array_values(array_filter($layout->getCustomFields(), static fn(FieldInterface $instance): bool => $instance->id === $field->id));

        return count($instances) === 1 ? $instances[0] : null;
    }

    /**
     * Moves a recovery under way to the customer's newer cart. The recovery keeps its id, emails and links, so a link
     * in an email already sent restores the newer cart. The older cart gets an ended record of its own, which shows
     * why it stopped and keeps it from being picked up again unless the customer changes it. A cart left at or before
     * the customer last changed the one in recovery isn't newer, so it ends that way itself and the recovery stays put.
     */
    private function _takeOver(Recovery $current, Order $order, Customer $customer, DateTime $abandonedAt, DateTime $now): Recovery|SkippedCart|null
    {
        $sequence = $current->getSequence();
        $idleMinutes = ($now->getTimestamp() - $abandonedAt->getTimestamp()) / 60;

        if ($idleMinutes < $sequence->getAbandonedAfterMinutes()) {
            return null;
        }

        // A cart the customer stopped using, such as one a recovery link replaced in their browser, while they carried
        // on changing this one.
        if (!$this->_isNewerCart($current, $abandonedAt)) {
            return $this->_endOlderCart($current, $order, $customer, $abandonedAt, $now);
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_ENROLL)) {
            $event = new EnrollmentEvent(['order' => $order, 'customer' => $customer, 'sequence' => $sequence]);
            $this->trigger(self::EVENT_BEFORE_ENROLL, $event);

            if (!$event->isValid) {
                return $this->skip($order, $customer, $abandonedAt, SkippedCart::REASON_CANCELLED, $event->skipReason);
            }
        }

        $label = Recovery::endReasonLabels()[Recovery::END_NEWER_CART];
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $older = new RecoveryRecord();
            $older->orderId = $current->orderId;
            $older->customerId = $current->customerId;
            $older->siteId = $current->siteId;
            $older->sequenceId = $current->sequenceId;
            $older->sequenceVersionId = $current->sequenceVersionId;
            $older->status = Recovery::STATUS_ENDED;
            $older->endReason = Recovery::END_NEWER_CART;
            $older->cartTotal = (float)$current->cartTotal;
            $older->currency = $current->currency;
            $older->attributionWindowMinutes = $current->attributionWindowMinutes;
            $older->abandonedAt = Db::prepareDateForDb($current->abandonedAt);
            $older->expiresAt = Db::prepareDateForDb($current->expiresAt);
            $older->endedAt = Db::prepareDateForDb($now);
            $older->save(false);

            Db::update(Table::RECOVERIES, [
                'orderId' => $order->id,
                'siteId' => $this->_getOrderSiteId($order),
                'cartTotal' => (float)$order->getTotal(),
                'currency' => $order->currency,
                'abandonedAt' => Db::prepareDateForDb($abandonedAt),
            ], ['id' => $current->id]);

            $activities = AbandonedCart::$plugin->getActivities();
            // The older cart's page links to where its emails went.
            $activities->log($older->id, Activities::TYPE_ENDED, null, ['reason' => $label, 'recoveryId' => $current->id]);
            $activities->log($current->id, Activities::TYPE_TAKEN_OVER, null, ['number' => $order->getShortNumber()]);

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_END)) {
            $this->trigger(self::EVENT_AFTER_END, new RecoveryEvent(['recovery' => $this->getRecoveryById($older->id)]));
        }

        return $this->getRecoveryById($current->id);
    }

    /**
     * Ends a cart the customer left at or before their latest change to the one in recovery. It gets the same ended
     * record as the older cart of a takeover, so its page links to the recovery the emails carry on in, and it isn't
     * picked up again unless the customer changes it. Should they do so, it's then their newer cart.
     */
    private function _endOlderCart(Recovery $current, Order $order, Customer $customer, DateTime $abandonedAt, DateTime $now): Recovery
    {
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $record = new RecoveryRecord();
            $record->orderId = $order->id;
            $record->customerId = $customer->id;
            $record->siteId = $this->_getOrderSiteId($order);
            $record->sequenceId = $current->sequenceId;
            $record->sequenceVersionId = $current->sequenceVersionId;
            $record->status = Recovery::STATUS_ENDED;
            $record->endReason = Recovery::END_NEWER_CART;
            $record->cartTotal = (float)$order->getTotal();
            $record->currency = $order->currency;
            $record->attributionWindowMinutes = $current->attributionWindowMinutes;
            $record->abandonedAt = Db::prepareDateForDb($abandonedAt);
            $record->expiresAt = Db::prepareDateForDb($current->expiresAt);
            $record->endedAt = Db::prepareDateForDb($now);
            $record->save(false);

            AbandonedCart::$plugin->getActivities()->log($record->id, Activities::TYPE_ENDED, null, [
                'reason' => Recovery::endReasonLabels()[Recovery::END_NEWER_CART],
                'recoveryId' => $current->id,
            ]);

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        $ended = $this->getRecoveryById($record->id);

        if ($this->hasEventHandlers(self::EVENT_AFTER_END)) {
            $this->trigger(self::EVENT_AFTER_END, new RecoveryEvent(['recovery' => $ended]));
        }

        return $ended;
    }

    /**
     * Whether a cart last changed at `$abandonedAt` is newer than the one in `$current`, whose time follows its cart's
     * latest change. A cart left at or before then isn't newer. Following a recovery link isn't a change, so a restore
     * alone doesn't make the cart in recovery newer: a link scanner opening the email can't be told apart from the
     * customer. A cart in recovery that's since been emptied or deleted isn't one the customer is shopping in, so any
     * other cart is newer.
     */
    private function _isNewerCart(Recovery $current, DateTime $abandonedAt): bool
    {
        if ($abandonedAt > $current->abandonedAt) {
            return true;
        }

        // Staff deleting a cart only trashes it, so its line items and the recovery's orderId stay. The default query
        // leaves trashed carts out, as `Recovery::getOrder()` does when the next email ends the recovery.
        $hasItems = $current->orderId && Order::find()->id($current->orderId)->hasLineItems(true)->isCompleted(false)->status(null)->exists();

        return !$hasItems;
    }

    /**
     * Credits or ends a recovery once the customer has completed `$order`, which may be the recovery's own cart or
     * another one. Returns whether the recovery was credited with the order. When `$canCredit` is false, the order
     * already recovered another cart, so a recovery it would have credited ends instead, and the order counts once in
     * the results.
     */
    private function _settleRecovery(Recovery $recovery, Order $order, bool $canCredit = true): bool
    {
        $attempts = AbandonedCart::$plugin->getAttempts()->getAttemptsByRecoveryId($recovery->id);
        $sent = array_values(array_filter($attempts, static fn(Attempt $attempt): bool => $attempt->status === Attempt::STATUS_SENT));
        $orderedAt = DateTimeHelper::toDateTime($order->dateOrdered) ?: new DateTime();

        // Attempts come in position order, but staff can retry a failed email after a later one has gone out, so the
        // last email the customer was sent isn't always the highest position. The window runs from the latest send,
        // which also takes the credit when no link was used. Emails sent at the same moment keep their position order.
        usort($sent, static fn(Attempt $a, Attempt $b): int => [$a->sentAt, $a->position] <=> [$b->sentAt, $b->position]);

        if (!$sent) {
            if ($recovery->getIsActive()) {
                $this->endRecovery($recovery, Recovery::END_COMPLETED_BEFORE_EMAIL);
            }

            return false;
        }

        $lastSent = end($sent);
        $windowEnds = $recovery->getAttributionWindowEndsAt($lastSent->sentAt);

        if ($orderedAt > $windowEnds) {
            if ($recovery->getIsActive()) {
                $this->endRecovery($recovery, Recovery::END_COMPLETED_OUTSIDE_WINDOW);
            }

            return false;
        }

        if (!$canCredit) {
            if ($recovery->getIsActive()) {
                $this->endRecovery($recovery, Recovery::END_CREDITED_TO_ANOTHER_CART);
            }

            return false;
        }

        // Only a visit that restored the cart counts as a click, as in the reports. Following an expired link, or one
        // that asked the customer to sign in, didn't bring them back to this cart.
        $clickedAttemptId = (new Query())
            ->select(['attemptId'])
            ->from([Table::VISITS])
            ->where(['recoveryId' => $recovery->id, 'result' => 'restored'])
            ->andWhere(['not', ['attemptId' => null]])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->scalar();
        $creditedId = $clickedAttemptId ? (int)$clickedAttemptId : $lastSent->id;
        $credited = AbandonedCart::$plugin->getAttempts()->getAttemptById($creditedId);

        Db::update(Table::RECOVERIES, [
            'status' => Recovery::STATUS_RECOVERED,
            'recoveredAt' => Db::prepareDateForDb($orderedAt),
            'recoveredOrderId' => $order->id,
            'creditedAttemptId' => $creditedId,
            'clickedBeforeOrder' => (bool)$clickedAttemptId,
            'orderTotal' => (float)$order->getTotal(),
            'isFirstOrder' => AbandonedCart::$plugin->getAudiences()->countPreviousOrders($order) === 0,
            'couponCode' => $order->couponCode,
            'endReason' => null,
            'endedAt' => null,
        ] + ($recovery->getIsActive() ? $this->_getUnseenCartChange($recovery) : []), ['id' => $recovery->id]);

        AbandonedCart::$plugin->getAttempts()->cancelScheduled($recovery, Craft::t('abandoned-cart', 'the order was completed'));
        AbandonedCart::$plugin->getActivities()->log($recovery->id, Activities::TYPE_RECOVERED, $creditedId, ['number' => $order->reference ?: $order->getShortNumber(), 'position' => $credited?->position]);

        if ($this->hasEventHandlers(self::EVENT_AFTER_RECOVER)) {
            $this->trigger(self::EVENT_AFTER_RECOVER, new RecoveryEvent(['recovery' => $this->getRecoveryById($recovery->id)]));
        }

        return true;
    }

    /**
     * What to save on a recovery that's ending when the customer changed its cart after the last run: the cart's time and
     * value, as `rescheduleChangedCarts()` saves for a recovery still under way. Without them the change would look like
     * it came after the end, and the cart would be picked up again. A cart whose email address changed keeps the
     * recovery's time, so it's still picked up for the new address.
     */
    private function _getUnseenCartChange(Recovery $recovery): array
    {
        if (!$recovery->orderId || !$recovery->abandonedAt) {
            return [];
        }

        $abandonedAt = Db::prepareDateForDb($recovery->abandonedAt);

        // Trashing a cart, restoring it and saving its addresses only move the element's date, and Commerce can update the
        // order's row on its own, so a change is one that moved both.
        $cart = (new Query())
            ->select(['o.dateUpdated', 'o.total'])
            ->from(['elements' => CraftTable::ELEMENTS])
            ->innerJoin(['o' => CommerceTable::ORDERS], '[[o.id]] = [[elements.id]]')
            ->where(['elements.id' => $recovery->orderId, 'o.isCompleted' => false])
            ->andWhere(['>', 'elements.dateUpdated', $abandonedAt])
            ->andWhere(['>', 'o.dateUpdated', $abandonedAt])
            ->one();

        if (!$cart) {
            return [];
        }

        $order = Order::find()->id($recovery->orderId)->status(null)->trashed(null)->one();

        if (!$order || $this->hasCartEmailChanged($recovery, $order)) {
            return [];
        }

        return [
            'abandonedAt' => $cart['dateUpdated'],
            'cartTotal' => (float)$cart['total'],
        ];
    }

    private function _wasContactedRecently(Customer $customer, Sequence $sequence, DateTime $now, Order $order): bool
    {
        $minutes = $sequence->getContactLimitMinutes();

        if ($minutes <= 0) {
            return false;
        }

        $since = $this->_getDateBefore($now, $minutes);

        // Only an email that actually went out counts as contact. A recovery whose cart was deleted has no order ID, and
        // `NOT (orderId = :id)` is never true for null, so it's matched separately to keep counting the email it sent,
        // as the customer's Next Sequence date does.
        return (new Query())
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->where(['r.customerId' => $customer->id, 'a.status' => Attempt::STATUS_SENT])
            // This cart's own recovery for the customer counts too once it ended because the cart's email address
            // changed, so a cart switched back to this address doesn't send them its first emails again.
            ->andWhere(['or', ['r.orderId' => null], ['not', ['r.orderId' => $order->id]], ['r.endReason' => Recovery::END_EMAIL_CHANGED]])
            ->andWhere(['>=', 'a.sentAt', Db::prepareDateForDb($since)])
            ->exists();
    }

    /**
     * The cart's site, or null once that site has been deleted. Commerce keeps an order's site id after the site is
     * gone, and recoveries and skipped carts can only point at a site that still exists.
     */
    private function _getOrderSiteId(Order $order): ?int
    {
        if (!$order->orderSiteId || !Craft::$app->getSites()->getSiteById($order->orderSiteId, true)) {
            return null;
        }

        return $order->orderSiteId;
    }

    private function _getActiveRecoveriesForCustomer(int $customerId): array
    {
        $rows = $this->_createRecoveryQuery()->where(['customerId' => $customerId, 'status' => Recovery::STATUS_ACTIVE])->all();

        return array_map(static fn(array $row): Recovery => new Recovery($row), $rows);
    }

    /**
     * The customer's recoveries that an order from another cart can still settle. As with an order from the same cart,
     * only a cart's newest recovery counts, and one that has ended, such as when its emails finished, is still credited
     * within its attribution window. One that an earlier order already settled is left alone, as is one a newer cart
     * replaced, since its emails moved to the recovery that carried on.
     */
    private function _getUnsettledRecoveriesForCustomers(array $customerIds, Order $order): array
    {
        if (!$customerIds) {
            return [];
        }

        // Recovered rows are read too, so a cart whose newest recovery was credited isn't credited again through an
        // older one.
        $rows = $this->_createRecoveryQuery()
            ->where(['customerId' => $customerIds])
            ->orderBy(['abandonedAt' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        // The order's own cart was settled already, so none of its recoveries are settled again here.
        $seenOrderIds = [$order->id => true];
        $recoveries = [];

        foreach ($rows as $row) {
            $recovery = new Recovery($row);

            // A recovery whose cart was deleted has no cart to share, so it counts on its own.
            if ($recovery->orderId) {
                if (isset($seenOrderIds[$recovery->orderId])) {
                    continue;
                }

                $seenOrderIds[$recovery->orderId] = true;
            }

            if ($recovery->status === Recovery::STATUS_RECOVERED || in_array($recovery->endReason, [Recovery::END_NEWER_CART, Recovery::END_COMPLETED_BEFORE_EMAIL, Recovery::END_COMPLETED_OUTSIDE_WINDOW, Recovery::END_CREDITED_TO_ANOTHER_CART], true)) {
                continue;
            }

            $recoveries[] = $recovery;
        }

        $endedIds = array_column(array_filter($recoveries, static fn(Recovery $recovery): bool => !$recovery->getIsActive()), 'id');

        if (!$endedIds) {
            return $recoveries;
        }

        // This runs at checkout and a customer can build up many ended recoveries, so one query drops those whose
        // latest email's window closed before this order, rather than reading each one's emails. Settling would leave
        // them as they are anyway.
        $lastSentAts = (new Query())
            ->select(['recoveryId', 'lastSentAt' => 'MAX([[sentAt]])'])
            ->from([Table::ATTEMPTS])
            ->where(['recoveryId' => $endedIds, 'status' => Attempt::STATUS_SENT])
            ->groupBy(['recoveryId'])
            ->pairs();
        $orderedAt = DateTimeHelper::toDateTime($order->dateOrdered) ?: new DateTime();

        foreach ($recoveries as $key => $recovery) {
            if ($recovery->getIsActive()) {
                continue;
            }

            $lastSentAt = DateTimeHelper::toDateTime($lastSentAts[$recovery->id] ?? null);

            if (!$lastSentAt || $lastSentAt->add(new DateInterval('PT' . $recovery->attributionWindowMinutes . 'M')) < $orderedAt) {
                unset($recoveries[$key]);
            }
        }

        return array_values($recoveries);
    }

    private function _createRecoveryQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'orderId',
                'customerId',
                'siteId',
                'sequenceId',
                'sequenceVersionId',
                'status',
                'endReason',
                'cartTotal',
                'currency',
                'attributionWindowMinutes',
                'abandonedAt',
                'expiresAt',
                'endedAt',
                'recoveredAt',
                'recoveredOrderId',
                'creditedAttemptId',
                'clickedBeforeOrder',
                'orderTotal',
                'isFirstOrder',
                'couponCode',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from([Table::RECOVERIES]);
    }
}
