<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;

use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs a Carts screen action with the given query string, as the control panel requests it.
 */
function runCartsAction(string $action, array $params): Response
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams($params);
    $request->getHeaders()->set('Accept', 'application/json');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        $controller = new CartsController('carts', AbandonedCart::$plugin);

        return $action === 'list' ? $controller->actionList() : $controller->actionIndex();
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function listedCartEmails(array $params): array
{
    $emails = array_column(runCartsAction('list', $params)->data['data'], 'email');
    sort($emails);

    return $emails;
}

function cartScreenCounts(array $params): array
{
    return runCartsAction('index', $params)->getBehavior(TemplateResponseBehavior::NAME)->variables['counts'];
}

it('lists the carts behind the Overview’s figures when opened from its period', function() {
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['bots.example'];
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-120 days');
    $customers = AbandonedCart::$plugin->getCustomers();

    foreach (['old.skip@example.test', 'new.skip@example.test'] as $email) {
        $customers->changeStatus($customers->getOrCreateCustomer($email), 'doNotEmail', 'staff');
    }

    foreach (['old.skip@example.test', 'new.skip@example.test', 'crawler@bots.example', 'old.recovery@example.test', 'new.recovery@example.test'] as $email) {
        $this->createCart($email, idleMinutes: 90);
    }

    AbandonedCart::$plugin->getRecoveries()->run();

    // The older carts were left long before the Overview's last 7 days.
    $longAgo = Db::prepareDateForDb(new DateTime('-45 days'));
    Db::update(Table::SKIPPED_CARTS, ['abandonedAt' => $longAgo], ['customerId' => $customers->getCustomerByEmail('old.skip@example.test')->id], [], false);
    Db::update(Table::RECOVERIES, ['abandonedAt' => $longAgo], ['customerId' => $customers->getCustomerByEmail('old.recovery@example.test')->id], [], false);

    // The Overview's last 7 days, as its "See why" link opens them.
    $end = new DateTime('tomorrow');
    $summary = AbandonedCart::$plugin->getReports()->getSummary((clone $end)->sub(new DateInterval('P7D')), $end);

    expect($summary['skipped'])->toBe(1)
        ->and($summary['abandoned'])->toBe(2)
        ->and(listedCartEmails(['status' => 'skipped', 'range' => 7]))->toBe(['new.skip@example.test'])
        ->and(listedCartEmails(['status' => 'all', 'range' => 7]))->toBe(['new.recovery@example.test', 'new.skip@example.test'])
        ->and(runCartsAction('list', ['status' => 'skipped', 'range' => 7])->data['pagination']['total'])->toBe($summary['skipped'])
        ->and(cartScreenCounts(['status' => 'skipped', 'range' => 7]))->toMatchArray(['all' => 2, 'skipped' => 1, 'recovery' => 1]);

    // Without a period, or with one the Overview doesn't offer, the list still holds every cart.
    expect(listedCartEmails(['status' => 'skipped']))->toBe(['crawler@bots.example', 'new.skip@example.test', 'old.skip@example.test'])
        ->and(listedCartEmails(['status' => 'skipped', 'range' => 5]))->toHaveCount(3)
        ->and(cartScreenCounts(['status' => 'skipped']))->toMatchArray(['all' => 5, 'skipped' => 3, 'recovery' => 2]);
});
