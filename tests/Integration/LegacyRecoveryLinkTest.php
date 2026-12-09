<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\services\Activities;

use craft\db\Query;
use craft\errors\MissingComponentException;
use craft\helpers\Db;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

// The 4.x recoveries are made by the upgrade, which rebuilds the plugin's tables, so these tests run outside a
// transaction and reinstall the plugin afterwards. rebuildLegacyInstall(), insertLegacyCart(), upgradeToFive(),
// restoreFreshInstall() and recoveryForOrder() come from UpgradeTest.php.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * A cart part-way through 4.x when the site upgraded: reminder 1 went out 3 hours ago and reminder 2 is still to come,
 * so the upgrade imports it as an active recovery with email 1 sent and email 2 scheduled.
 */
function importPartWayRecovery(Order $order): Recovery
{
    rebuildLegacyInstall([
        'pluginName' => 'Abandoned Cart',
        'passKey' => 'legacy-pass-key',
        'restoreExpiryHours' => 72,
        'firstReminderDelay' => 2,
        'secondReminderDelay' => 26,
        'recipientCooldownHours' => 48,
        'maxEnrollmentsPerRun' => 100,
        'staleRecordRetentionDays' => 90,
        'discountCode' => '',
        'firstReminderSubject' => 'Still thinking it over?',
        'secondReminderSubject' => 'Last call for your cart',
        'recoveryUrl' => 'shop/checkout',
        'disableSecondReminder' => false,
        'previousOrderRequired' => false,
        'blacklist' => '',
    ], true);

    insertLegacyCart($order, ['firstReminder' => true, 'isSent' => true, 'isScheduled' => false, 'dateCreated' => new DateTime('-5 hours'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-3 hours')), 'recipientKey' => $order->getEmail()]);
    upgradeToFive();

    return recoveryForOrder($order);
}

/**
 * Sends the imported recovery's email 2 now, as 5.x does once its time comes.
 */
function sendImportedSecondEmail(Recovery $recovery): void
{
    Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id, 'position' => 2]);
    AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());
}

/**
 * Follows an email's 4.x link, `abandoned-cart-restore?number=…`, as a signed-out visitor. The tests run in a console
 * app, which has no session, so a link that restores the cart stops at the "welcome back" notice. By then the cart is
 * restored and the visit recorded.
 */
function followLegacyLink(Order $order): void
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];
    $query = ['number' => $order->number];

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/abandoned-cart-restore?' . http_build_query($query),
        'queryParams' => $query,
    ]));
    $app->set('response', new craft\web\Response());

    try {
        (new RecoveryController('recovery', AbandonedCart::$plugin))->actionRestoreLegacy();
    } catch (MissingComponentException $e) {
        if (!str_contains($e->getMessage(), 'Session')) {
            throw $e;
        }
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }

        Commerce::getInstance()->getCarts()->forgetCart();
    }
}

function legacyLinkVisits(Recovery $recovery): array
{
    return (new Query())->select(['attemptId', 'result'])->from([Table::VISITS])->where(['recoveryId' => $recovery->id])->all();
}

function legacyLinkClicks(Recovery $recovery): array
{
    $activities = AbandonedCart::$plugin->getActivities();
    $clicked = array_filter($activities->getActivitiesByRecoveryId($recovery->id), fn(array $activity) => $activity['type'] === Activities::TYPE_CLICKED);

    return array_values(array_map(fn(array $activity) => $activities->describe($activity), $clicked));
}

it('credits a click on a 4.x email’s link to the last reminder 4.x sent, after 5.x sends the next email', function() {
    $orders = [];

    try {
        $orders['partWay'] = $this->createCart('legacy.click@example.test', idleMinutes: 300);
        $recovery = importPartWayRecovery($orders['partWay']);
        sendImportedSecondEmail($recovery);
        [$first, $second] = $recovery->getAttempts();

        expect(array_map(fn(Attempt $attempt) => $attempt->status, [$first, $second]))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT]);

        followLegacyLink($orders['partWay']);

        expect(legacyLinkVisits($recovery))->toEqual([['attemptId' => $first->id, 'result' => 'restored']])
            ->and(legacyLinkClicks($recovery))->toBe(['Cart restored from email 1’s link']);

        $this->completeOrder($orders['partWay']);
        $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

        expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
            ->and($recovery->creditedAttemptId)->toBe($first->id)
            ->and($recovery->clickedBeforeOrder)->toBeTrue();
    } finally {
        restoreFreshInstall($orders);
    }
});

it('records a 4.x link that no longer restores the cart against the last reminder 4.x sent', function() {
    $orders = [];

    try {
        $orders['partWay'] = $this->createCart('legacy.expired@example.test', idleMinutes: 300);
        $recovery = importPartWayRecovery($orders['partWay']);
        Db::update(Table::RECOVERIES, ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $recovery->id]);
        [$first] = $recovery->getAttempts();

        followLegacyLink($orders['partWay']);

        expect($first->status)->toBe(Attempt::STATUS_SENT)
            ->and(legacyLinkVisits($recovery))->toEqual([['attemptId' => $first->id, 'result' => 'expired']]);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('leaves a 4.x link to a cart with no email from 4.x unattributed', function() {
    $orders = [];

    try {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $orders['native'] = $this->createCart('legacy.native@example.test', idleMinutes: 90);
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $recoveries->run();
        $recovery = $recoveries->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('legacy.native@example.test')->id)[0];
        [$first] = $recovery->getAttempts();

        followLegacyLink($orders['native']);

        expect($first->status)->toBe(Attempt::STATUS_SENT)
            ->and(legacyLinkVisits($recovery))->toEqual([['attemptId' => null, 'result' => 'restored']])
            ->and(legacyLinkClicks($recovery))->toBe(['Cart restored from an email’s link']);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('describes a restored visit recorded without its email', function() {
    $activities = AbandonedCart::$plugin->getActivities();

    expect($activities->describe(['type' => Activities::TYPE_CLICKED, 'data' => ['position' => null]]))->toBe('Cart restored from an email’s link')
        ->and($activities->describe(['type' => Activities::TYPE_CLICKED, 'data' => ['position' => 2]]))->toBe('Cart restored from email 2’s link');
});
