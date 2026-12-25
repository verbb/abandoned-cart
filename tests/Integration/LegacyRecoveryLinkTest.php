<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\services\Activities;

use craft\db\Query;
use craft\elements\User;
use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

// The 4.x recoveries are made by the upgrade, which rebuilds the plugin's tables, so these tests run outside a
// transaction and reinstall the plugin afterwards. rebuildLegacyInstall(), insertLegacyCart(), upgradeToFive(),
// restoreFreshInstall() and recoveryForOrder() come from UpgradeTest.php, and giveAccount() and followRecoveryLink()
// from RecoveryLinksTest.php.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * A cart part-way through 4.x when the site upgraded: reminder 1 went out 3 hours ago and reminder 2 is still to come,
 * so the upgrade imports it as an active recovery with email 1 sent and email 2 scheduled. 4.x reminded the customer
 * about each of `$newer` in the same way, and only the newest of their carts stays active. Only carts from before 4.x
 * limited reminders to one cart per customer can be part-way at the same time, and their rows have no `recipientKey`.
 */
function importPartWayRecovery(Order $order, Order ...$newer): Recovery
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

    $recipientKey = $newer ? null : $order->getEmail();

    foreach ([$order, ...$newer] as $cart) {
        insertLegacyCart($cart, ['firstReminder' => true, 'isSent' => true, 'isScheduled' => false, 'dateCreated' => new DateTime('-5 hours'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-3 hours')), 'recipientKey' => $recipientKey]);
    }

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
 * Follows an email's 4.x link, `abandoned-cart-restore?number=…`, as a visitor who is signed in as `$identity`, or
 * signed out. The tests run in a console app, which has no session, so a link that restores the cart stops at the
 * "welcome back" notice. By then the cart is restored and the visit recorded. `$params` are added to the link. Returns
 * the response, or null when the link got as far as the notice.
 */
function followLegacyLink(Order $order, ?User $identity = null, array $params = []): ?Response
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'user' => $app->get('user')];
    $user = new craft\console\User();
    $user->setIdentity($identity);
    $query = ['number' => $order->number, ...$params];

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/abandoned-cart-restore?' . http_build_query($query),
        'queryParams' => $query,
    ]));
    $app->set('response', new Response());
    $app->set('user', $user);

    try {
        return (new RecoveryController('recovery', AbandonedCart::$plugin))->actionRestoreLegacy();
    } catch (MissingComponentException $e) {
        if (!str_contains($e->getMessage(), 'Session')) {
            throw $e;
        }

        return null;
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

/**
 * Gives a cart a new number, as Commerce 5.7.10 and later do to a customer's cart when they sign in. Commerce doesn't
 * listen for that in a console app. `$order` keeps the number its emails were sent with.
 */
function giveCartNewNumber(Order $order): string
{
    $number = Commerce::getInstance()->getCarts()->generateCartNumber();
    Db::update('{{%commerce_orders}}', ['number' => $number], ['id' => $order->id], [], false);

    return $number;
}

/**
 * Opens a cart's 4.x link signed out, which asks its owner to sign in. Returns what the URL they come back to adds to
 * the link they opened.
 */
function legacyLinkReturnParams(Order $order, array $params = []): array
{
    $query = ['number' => $order->number, ...$params];
    [$response, $returnUrl] = followRecoveryLink('abandoned-cart-restore', $query, null, fn(RecoveryController $controller) => $controller->actionRestoreLegacy());

    expect($response->getStatusCode())->toBe(302)
        ->and($returnUrl)->toStartWith('https://shop.test/abandoned-cart-restore?');

    parse_str((string)parse_url($returnUrl, PHP_URL_QUERY), $returnQuery);

    // The number and the discount code come back as they were.
    expect(array_intersect_key($returnQuery, $query))->toEqual($query);

    return array_diff_key($returnQuery, ['number' => true]);
}

it('restores the cart a 4.x link is for once signing in has given it a new number, when 4.x emailed the customer about two', function() {
    $orders = [];
    $discount = null;

    try {
        // Commerce restores a customer's oldest cart when they sign in, so that's the one whose number changes.
        $orders['older'] = $this->createCart('legacy.two.carts@example.test', idleMinutes: 300);
        $orders['newer'] = $this->createCart('legacy.two.carts@example.test', idleMinutes: 300);
        $recovery = importPartWayRecovery($orders['older'], $orders['newer']);
        $newerRecovery = recoveryForOrder($orders['newer']);
        $owner = giveAccount($orders['older']->getCustomer());
        $discount = $this->saveCouponDiscount('Legacy Ten', ['LEGACY10']);
        [$first] = $recovery->getAttempts();

        $params = legacyLinkReturnParams($orders['older'], ['couponCode' => 'LEGACY10']);
        $number = giveCartNewNumber($orders['older']);

        expect(followLegacyLink($orders['older'], $owner, $params))->toBeNull()
            ->and(legacyLinkVisits($recovery))->toEqual([['attemptId' => $first->id, 'result' => 'signInRequired'], ['attemptId' => $first->id, 'result' => 'restored']])
            ->and(legacyLinkClicks($recovery))->toBe(['Cart restored from email 1’s link'])
            ->and($recovery->getOrder()->number)->toBe($number)
            ->and($recovery->getOrder()->couponCode)->toBe('LEGACY10')
            ->and(legacyLinkVisits($newerRecovery))->toBe([])
            ->and($newerRecovery->getOrder()->couponCode)->toBeNull();

        // The link in the email only has the old number, so it says it isn't valid and doesn't open their other cart.
        foreach ([[], ['recovery' => $recovery->uid]] as $withoutReference) {
            $response = followLegacyLink($orders['older'], $owner, $withoutReference);

            expect($response?->getStatusCode())->toBe(404)
                ->and((string)$response->data)->toContain('data-page="notFound"');
        }

        expect(legacyLinkVisits($recovery))->toHaveCount(2)
            ->and(legacyLinkVisits($newerRecovery))->toBe([]);
    } finally {
        if ($discount) {
            Commerce::getInstance()->getDiscounts()->deleteDiscountById($discount->id);
        }

        restoreFreshInstall($orders);
    }
});

it('says the order is complete when a customer goes back to a 4.x link they signed in for after buying the cart', function() {
    $orders = [];

    try {
        $orders['bought'] = $this->createCart('legacy.bought@example.test', idleMinutes: 300);
        importPartWayRecovery($orders['bought']);
        $owner = giveAccount($orders['bought']->getCustomer());
        $params = legacyLinkReturnParams($orders['bought']);
        giveCartNewNumber($orders['bought']);
        $this->completeOrder($orders['bought']);

        $response = followLegacyLink($orders['bought'], $owner, $params);

        expect($response?->getStatusCode())->toBe(200)
            ->and((string)$response->data)->toContain('data-page="alreadyCompleted"');
    } finally {
        restoreFreshInstall($orders);
    }
});

it('describes a restored visit recorded without its email', function() {
    $activities = AbandonedCart::$plugin->getActivities();

    expect($activities->describe(['type' => Activities::TYPE_CLICKED, 'data' => ['position' => null]]))->toBe('Cart restored from an email’s link')
        ->and($activities->describe(['type' => Activities::TYPE_CLICKED, 'data' => ['position' => 2]]))->toBe('Cart restored from email 2’s link');
});
