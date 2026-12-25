<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\SkippedCart;
use verbb\abandonedcart\services\Activities;
use verbb\abandonedcart\services\Runs;

use Craft;
use craft\db\Query;
use craft\helpers\AdminTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use DateInterval;
use DateTime;

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;

class CartsController extends BaseCpController
{
    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['find-carts'];


    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // The 4.x scheduler URL is called by cron with a pass key, not from the control panel.
        if ($action->id === 'find-carts') {
            $this->enableCsrfValidation = false;

            return Controller::beforeAction($action);
        }

        return parent::beforeAction($action);
    }

    /**
     * The 4.x scheduler URL, kept while compatibility mode is on so existing cron jobs keep sending. It runs the 5.0
     * scheduler. Send the pass key as `Authorization: Bearer <key>` in a POST, as in 4.x.
     *
     * @deprecated in 5.0.0. Run `php craft abandoned-cart/recoveries/run` from cron instead.
     */
    public function actionFindCarts(): Response
    {
        $plugin = AbandonedCart::$plugin;
        $settings = $plugin->getSettings();

        if (!$settings->compatibilityMode) {
            throw new NotFoundHttpException('Page not found');
        }

        // Reject method overrides, so the key can't arrive in a GET request that ends up in logs.
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new MethodNotAllowedHttpException('Method Not Allowed. This URL can only handle POST requests.');
        }

        $this->requirePostRequest();

        if (array_key_exists('passkey', $this->request->getQueryParams()) || array_key_exists('passkey', $this->request->getBodyParams())) {
            throw new BadRequestHttpException('Scheduler pass keys must be sent using the Authorization header.');
        }

        $passKey = $settings->getPassKey();
        $requestKey = $this->_bearerToken();

        if ($passKey === null || $requestKey === null || !hash_equals($passKey, $requestKey)) {
            throw new ForbiddenHttpException('User is not authorized to perform this action, or key mismatch from settings.');
        }

        // Yii calls actions in a way that hides the calling file, and Craft can't store a warning without one, so it's given here.
        Craft::$app->getDeprecator()->log('abandoned-cart/carts/find-carts', 'Abandoned Cart’s `abandoned-cart/carts/find-carts` scheduler URL is deprecated. Run `php craft abandoned-cart/recoveries/run` from cron instead.', __FILE__, __LINE__);

        $summary = $plugin->getRecoveries()->run(null, Runs::TRIGGER_LEGACY_URL);

        return $this->asJson(['success' => !($summary['locked'] ?? false) && !($summary['commerceUnavailable'] ?? false), 'summary' => $summary]);
    }

    public function actionIndex(): Response
    {
        $range = $this->_range();

        return $this->renderTemplate('abandoned-cart/carts/index', [
            'counts' => AbandonedCart::$plugin->getReports()->getCartCounts($this->_rangeFilters($range)),
            'sequences' => AbandonedCart::$plugin->getSequences()->getAllSequences(),
            'reasons' => SkippedCart::reasonLabels(),
            'range' => $range,
        ]);
    }

    public function actionList(): Response
    {
        $this->requireAcceptsJson();

        $plugin = AbandonedCart::$plugin;
        $page = max(1, (int)$this->request->getParam('page', 1));
        $pageSize = min(100, max(10, (int)$this->request->getParam('per_page', 50)));
        $sort = $this->request->getParam('sort')[0] ?? [];
        $result = $plugin->getReports()->getCartList([
            'status' => $this->request->getParam('status', 'all'),
            'search' => $this->request->getParam('search'),
            'sequenceId' => $this->request->getParam('sequenceId'),
            'reason' => $this->request->getParam('reason'),
        ] + $this->_rangeFilters($this->_range()), $page, $pageSize, (string)($sort['sortField'] ?? 'abandonedAt'), (string)($sort['direction'] ?? 'desc'));

        $recoveryIds = array_map(static fn(array $row): int => (int)$row['id'], array_filter($result['rows'], static fn(array $row): bool => $row['kind'] === 'recovery'));
        $progress = $plugin->getReports()->getEmailProgress($recoveryIds);
        $sequences = [];
        $switchedOff = [];

        foreach ($plugin->getSequences()->getAllSequences() as $sequence) {
            $sequences[$sequence->id] = $sequence->name;

            if (!$sequence->enabled) {
                $switchedOff[$sequence->id] = true;
            }
        }

        $paused = $plugin->getSettings()->getDeliveryPaused();

        $formatter = Craft::$app->getFormatter();
        $users = $this->_userNames(array_filter(array_column($result['rows'], 'customerUserId')));

        $rows = array_map(function(array $row) use ($progress, $sequences, $switchedOff, $paused, $formatter, $users): array {
            $isRecovery = $row['kind'] === 'recovery';
            $state = $row['state'];

            return [
                'id' => $row['kind'] . '-' . $row['id'],
                'url' => UrlHelper::cpUrl($isRecovery ? "abandoned-cart/carts/{$row['id']}" : "abandoned-cart/carts/skipped/{$row['id']}"),
                'customer' => $users[$row['customerUserId']] ?? null,
                'email' => $row['email'],
                'cartTotal' => (float)$row['cartTotal'],
                'cartTotalLabel' => $formatter->asCurrency($row['cartTotal'], $row['currency'] ?: AbandonedCart::$plugin->getReports()->getCurrency()),
                'sequence' => $row['sequenceId'] ? ($sequences[$row['sequenceId']] ?? Craft::t('abandoned-cart', 'Deleted sequence')) : null,
                'progress' => $isRecovery ? array_map(static fn(array $step): string => $step['status'], $progress[(int)$row['id']] ?? []) : [],
                'state' => $state,
                'stateLabel' => self::stateLabels()[$state],
                'detail' => $isRecovery
                    ? ($row['reason'] ? (Recovery::endReasonLabels()[$row['reason']] ?? $row['reason']) : ($state === 'recovery' ? $this->_nextLabel($progress[(int)$row['id']] ?? [], $paused, isset($switchedOff[(int)$row['sequenceId']])) : null))
                    : (SkippedCart::reasonLabels()[$row['reason']] ?? $row['reason']),
                'abandonedAt' => $formatter->asDatetime(DateTimeHelper::toDateTime($row['abandonedAt']), 'short'),
            ];
        }, $result['rows']);

        return $this->asJson([
            'pagination' => AdminTable::paginationLinks($page, $result['total'], $pageSize),
            'data' => $rows,
        ]);
    }

    public function actionView(int $recoveryId): Response
    {
        $plugin = AbandonedCart::$plugin;
        $recovery = $plugin->getRecoveries()->getRecoveryById($recoveryId);

        if (!$recovery) {
            throw new NotFoundHttpException('Cart not found');
        }

        $order = $recovery->getOrder();
        $recoveredOrder = $recovery->recoveredOrderId === $recovery->orderId ? $order : $recovery->getRecoveredOrder();
        $orderCurrency = $recoveredOrder?->currency;
        $orderNumber = $recoveredOrder ? ($recoveredOrder->reference ?: $recoveredOrder->getShortNumber()) : null;

        // A trashed order retains its currency, reference and number in Commerce even though its control panel link is
        // gone. One deleted for good has none left in Commerce, so its number comes from the history below.
        if (!$recoveredOrder && $recovery->recoveredOrderId) {
            $trashed = (new Query())->select(['currency', 'reference', 'number'])->from([CommerceTable::ORDERS])->where(['id' => $recovery->recoveredOrderId])->one();
            $orderCurrency = ($trashed['currency'] ?? null) ?: null;
            $orderNumber = ($trashed['reference'] ?? null) ?: (substr((string)($trashed['number'] ?? ''), 0, 7) ?: null);
        }

        $attempts = $recovery->getAttempts();
        $activities = $plugin->getActivities()->getActivitiesByRecoveryId($recovery->id);

        // The history noted the order's number when it was credited. Activities come newest first.
        if (!$orderNumber && $recovery->status === Recovery::STATUS_RECOVERED) {
            foreach ($activities as $activity) {
                if ($activity['type'] === Activities::TYPE_RECOVERED) {
                    $orderNumber = ($activity['data']['number'] ?? null) ?: null;

                    break;
                }
            }
        }

        $customer = $recovery->getCustomer();
        $sequence = $recovery->getSequence();

        // The next email that can still go out. A scheduled email deleted from its sequence is cancelled once it's
        // due, so it's passed over. A cart whose emails after its last sent one were all deleted has no more to come,
        // both before and after the run cancels them, which `_nextLabel()` mirrors for the Carts list.
        $nextAttempt = null;
        $emailsDeleted = false;

        foreach ($attempts as $attempt) {
            if ($attempt->status === Attempt::STATUS_SENT) {
                $emailsDeleted = false;
            } elseif ($attempt->emailId === null && in_array($attempt->status, [Attempt::STATUS_SCHEDULED, Attempt::STATUS_CANCELLED], true)) {
                $emailsDeleted = true;
            } elseif ($attempt->status === Attempt::STATUS_SCHEDULED) {
                $nextAttempt ??= $attempt;
            }
        }

        return $this->renderTemplate('abandoned-cart/carts/_view', [
            'recovery' => $recovery,
            'order' => $order,
            'recoveredOrder' => $recoveredOrder,
            'orderCurrency' => $orderCurrency,
            'orderNumber' => $orderNumber,
            // Read from the recovery rather than the order, so it still holds once the order is in the trash. Deleting an
            // order for good clears the recovery's IDs for it through their foreign keys. A cart completed as its own
            // order is one element and loses both, so when only the recovering order is gone, it was a different cart.
            'completedOtherCart' => $recovery->status === Recovery::STATUS_RECOVERED && ($recovery->recoveredOrderId ? $recovery->recoveredOrderId !== $recovery->orderId : $recovery->orderId !== null),
            'cart' => $order ? CartSummary::fromOrder($order) : null,
            'attempts' => $attempts,
            'nextAttempt' => $nextAttempt,
            'emailsDeleted' => !$nextAttempt && $emailsDeleted,
            'sendingPaused' => $plugin->getSettings()->getDeliveryPaused(),
            'creditedAttempt' => $recovery->creditedAttemptId ? $plugin->getAttempts()->getAttemptById($recovery->creditedAttemptId) : null,
            'activities' => array_map(static fn(array $activity): array => $activity + ['label' => $plugin->getActivities()->describe($activity)], $activities),
            'customer' => $customer,
            'customerName' => $customer?->getUser()?->getFullName(),
            // Orders from before the cart was abandoned. Later ones, including the order that recovered or ended it,
            // aren't earlier orders, and counting them would contradict the First order flag set when it was recovered.
            'previousOrders' => $order ? $plugin->getAudiences()->countPreviousOrders($order, $recovery->abandonedAt) : null,
            'sequence' => $sequence,
            'audience' => $sequence ? $plugin->getAudiences()->describeWithSites($sequence) : null,
            'clicked' => $this->_clickedAttemptIds($recovery),
            'continuedIn' => $this->_continuedIn($recovery, $activities),
        ]);
    }

    public function actionViewSkipped(int $skippedCartId): Response
    {
        $plugin = AbandonedCart::$plugin;
        $skipped = $plugin->getRecoveries()->getSkippedCartById($skippedCartId);

        if (!$skipped) {
            throw new NotFoundHttpException('Cart not found');
        }

        $order = $skipped->orderId ? Order::find()->id($skipped->orderId)->status(null)->one() : null;
        $customer = $skipped->customerId ? $plugin->getCustomers()->getCustomerById($skipped->customerId) : null;

        return $this->renderTemplate('abandoned-cart/carts/_skipped', [
            'skipped' => $skipped,
            'order' => $order,
            'cart' => $order ? CartSummary::fromOrder($order) : null,
            'customer' => $customer,
            'customerName' => $customer?->getUser()?->getFullName(),
            'consentField' => $plugin->getSettings()->consentFieldHandle,
        ]);
    }

    public function actionSendNow(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $recovery = $this->_getRecovery();
        $attempts = AbandonedCart::$plugin->getAttempts();
        $attemptId = $this->request->getBodyParam('attemptId');
        $attempt = null;

        // The cart page posts the email it offered, so a second click or a stale tab can't send the one after it.
        if ($attemptId) {
            $attempt = $attempts->getAttemptById((int)$attemptId);

            if (!$attempt || $attempt->recoveryId !== $recovery->id) {
                throw new NotFoundHttpException('Email not found');
            }
        }

        $result = $attempts->sendNow($recovery, $attempt);

        // A second click, another tab or a run got to the offered email first. Say so, rather than that nothing is waiting.
        if ($result === null && $attempt && !AbandonedCart::$plugin->getSettings()->getDeliveryPaused()) {
            $status = $attempts->getAttemptById($attempt->id)?->status;

            if (in_array($status, [Attempt::STATUS_SENDING, Attempt::STATUS_SENT], true)) {
                return $this->asFailure(Craft::t('abandoned-cart', 'Email {position} has already been sent, or is being sent.', ['position' => $attempt->position]));
            }
        }

        return match ($result) {
            'sent' => $this->asSuccess(Craft::t('abandoned-cart', 'The next email was sent.')),
            null => $this->asFailure(Craft::t('abandoned-cart', 'There’s no email waiting to send, or sending is paused.')),
            default => $this->asFailure(Craft::t('abandoned-cart', 'The email wasn’t sent. The cart’s history shows why.')),
        };
    }

    public function actionRetry(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $recovery = $this->_getRecovery();
        $attempts = AbandonedCart::$plugin->getAttempts();
        $attempt = $attempts->getAttemptById((int)$this->request->getRequiredBodyParam('attemptId'));

        if (!$attempt || $attempt->recoveryId !== $recovery->id) {
            throw new NotFoundHttpException('Email not found');
        }

        return match ($attempts->retry($recovery, $attempt)) {
            'sent' => $this->asSuccess(Craft::t('abandoned-cart', 'Email {position} was sent.', ['position' => $attempt->position])),
            null => $this->asFailure(Craft::t('abandoned-cart', 'That email can’t be retried, or sending is paused.')),
            default => $this->asFailure(Craft::t('abandoned-cart', 'The email wasn’t sent. The cart’s history shows why.')),
        };
    }

    public function actionStop(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        AbandonedCart::$plugin->getRecoveries()->endRecovery($this->_getRecovery(), Recovery::END_STOPPED);

        return $this->asSuccess(Craft::t('abandoned-cart', 'Emails stopped for this cart.'));
    }

    public static function stateLabels(): array
    {
        return [
            'recovery' => Craft::t('abandoned-cart', 'In recovery'),
            'recovered' => Craft::t('abandoned-cart', 'Recovered'),
            'not' => Craft::t('abandoned-cart', 'Not recovered'),
            'skipped' => Craft::t('abandoned-cart', 'Skipped'),
        ];
    }


    // Private Methods
    // =========================================================================

    private function _getRecovery(): Recovery
    {
        $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById((int)$this->request->getRequiredBodyParam('recoveryId'));

        if (!$recovery) {
            throw new NotFoundHttpException('Cart not found');
        }

        return $recovery;
    }

    /**
     * The Overview period, in days, that the list was opened from. Anything the Overview doesn't offer lists every cart.
     */
    private function _range(): ?int
    {
        $days = (int)$this->request->getParam('range');

        return in_array($days, OverviewController::RANGES, true) ? $days : null;
    }

    /**
     * List filters for the carts behind the Overview's figures for a period: those abandoned in it, apart from carts
     * from blocked domains, which the Overview leaves out.
     */
    private function _rangeFilters(?int $days): array
    {
        if (!$days) {
            return [];
        }

        return [
            // The period starts where the Overview's does, so the list holds the same carts as its figures.
            'since' => (new DateTime('tomorrow'))->sub(new DateInterval("P{$days}D")),
            'excludeBlockedDomains' => true,
        ];
    }

    private function _bearerToken(): ?string
    {
        $headers = $this->request->getHeaders()->get('Authorization', [], false);

        if (count($headers) !== 1 || !is_string($headers[0]) || !preg_match('~\ABearer +([^\s,]+)\z~iD', $headers[0], $matches)) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The Carts list's detail for a cart in recovery. It follows what the next run will do, so a held email says why
     * it's held, and a scheduled email deleted from its sequence, which is cancelled rather than sent, is passed over.
     * An email due when the recovery period ends, or later, or still waiting once that period is over, says it won't
     * be sent, held or not, as on the cart page.
     * A cart whose emails after its last sent one were all deleted, whether still scheduled or already cancelled, has
     * no more emails to send.
     */
    private function _nextLabel(array $steps, bool $paused, bool $sequenceOff): ?string
    {
        $deleted = false;

        foreach ($steps as $step) {
            // A clicked email was sent.
            if (in_array($step['status'], [Attempt::STATUS_SENT, 'clicked'], true)) {
                $deleted = false;

                continue;
            }

            if ($step['emailId'] === null && in_array($step['status'], [Attempt::STATUS_SCHEDULED, Attempt::STATUS_CANCELLED], true)) {
                $deleted = true;

                continue;
            }

            if ($step['status'] === Attempt::STATUS_SCHEDULED) {
                $dueAt = DateTimeHelper::toDateTime($step['dueAt']);
                $expiresAt = DateTimeHelper::toDateTime($step['expiresAt']);

                if ($expiresAt <= DateTimeHelper::now() || ($dueAt && $dueAt >= $expiresAt)) {
                    return Craft::t('abandoned-cart', 'Email {position} won’t be sent', ['position' => $step['position']]);
                }

                if ($paused) {
                    return Craft::t('abandoned-cart', 'Email {position} is held while sending is paused', ['position' => $step['position']]);
                }

                if ($sequenceOff) {
                    return Craft::t('abandoned-cart', 'Email {position} is held while the sequence is off', ['position' => $step['position']]);
                }

                if (!$dueAt || $dueAt <= DateTimeHelper::now()) {
                    return Craft::t('abandoned-cart', 'Email {position} on the next run', ['position' => $step['position']]);
                }

                return Craft::t('abandoned-cart', 'Email {position} {time}', [
                    'position' => $step['position'],
                    'time' => Craft::$app->getFormatter()->asRelativeTime($dueAt),
                ]);
            }
        }

        // Nothing is scheduled, but an email that failed to send wasn't sent, and staff can still retry it.
        $failed = array_values(array_filter($steps, static fn(array $step): bool => $step['status'] === Attempt::STATUS_FAILED));

        if ($failed) {
            return count($failed) === 1
                ? Craft::t('abandoned-cart', 'Email {position} failed to send', ['position' => $failed[0]['position']])
                : Craft::t('abandoned-cart', '{count} emails failed to send', ['count' => count($failed)]);
        }

        if ($deleted) {
            return Craft::t('abandoned-cart', 'No more emails to send');
        }

        return $steps ? Craft::t('abandoned-cart', 'All emails sent') : null;
    }

    /**
     * The emails whose link restored the cart, for the Journey. A recovered cart's Journey ends with the order, so it
     * only counts links followed at or before it, as its credit does. A link can still restore the cart after an order
     * from a different cart, and that later restore shows in Full History only.
     *
     * Clicks are read from visits, as the reports read them. 4.x only recorded that a customer clicked, not when, so the
     * upgrade imports a visit with no line in Full History.
     */
    private function _clickedAttemptIds(Recovery $recovery): array
    {
        $orderedAt = $recovery->status === Recovery::STATUS_RECOVERED ? $recovery->recoveredAt : null;

        $attemptIds = (new Query())
            ->select(['attemptId'])
            ->distinct()
            ->from([Table::VISITS])
            ->where(['recoveryId' => $recovery->id, 'result' => 'restored'])
            ->andWhere(['not', ['attemptId' => null]])
            ->andFilterWhere(['<=', 'dateCreated', Db::prepareDateForDb($orderedAt)])
            ->column();

        return array_map('intval', $attemptIds);
    }

    /**
     * When a newer cart took over this cart's recovery, the recovery it carried on as, with the emails already sent.
     */
    private function _continuedIn(Recovery $recovery, array $activities): ?Recovery
    {
        if ($recovery->endReason !== Recovery::END_NEWER_CART) {
            return null;
        }

        foreach ($activities as $activity) {
            if ($activity['type'] === Activities::TYPE_ENDED && !empty($activity['data']['recoveryId'])) {
                return AbandonedCart::$plugin->getRecoveries()->getRecoveryById((int)$activity['data']['recoveryId']);
            }
        }

        return null;
    }

    private function _userNames(array $userIds): array
    {
        if (!$userIds) {
            return [];
        }

        return (new \craft\db\Query())->select(['id', 'fullName'])->from(['{{%users}}'])->where(['id' => array_values(array_unique($userIds))])->pairs();
    }
}
