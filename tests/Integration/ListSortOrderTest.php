<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\db\Table;

use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

// Rows with nothing in the sorted column. MySQL sorts them lowest and PostgreSQL highest, unless it's told otherwise, so
// without the fix these tests only fail on PostgreSQL.

/**
 * The emails on the first page of the Customers screen, from the request its table makes.
 */
function customersScreenEmails(string $sort, string $direction): array
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams(['page' => 1, 'per_page' => 50, 'sort' => [['sortField' => $sort, 'direction' => $direction]]]);
    $request->getHeaders()->set('Accept', 'application/json');
    [$originalRequest, $originalResponse] = [$app->get('request'), $app->get('response')];
    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        return array_column((new CustomersController('customers', AbandonedCart::$plugin))->actionList()->data['data'], 'email');
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('lists customers without carts after the others when Last Abandoned is newest first', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('older@example.test', idleMinutes: 120);
    $this->createCart('newest@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    // What Keep History For leaves once it removes a customer's carts. There are more of them than fit on a page.
    for ($i = 1; $i <= 60; $i++) {
        AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer("no.carts.{$i}@example.test");
    }

    $newestFirst = customersScreenEmails('lastAbandoned', 'desc');
    $oldestFirst = AbandonedCart::$plugin->getReports()->getCustomerList([], 1, 100, 'lastAbandoned', 'asc')['rows'];

    expect($newestFirst)->toHaveCount(50)
        ->and(array_slice($newestFirst, 0, 2))->toBe(['newest@example.test', 'older@example.test'])
        ->and(array_slice(array_column($oldestFirst, 'email'), -2))->toBe(['older@example.test', 'newest@example.test']);
});

it('lists carts without an email address after the others when Customer is Z to A', function() {
    $db = Craft::$app->getDb();
    $now = new DateTime();
    $names = [];

    // Two skipped carts whose customer a module refused and whose order has since been deleted, and two with a customer.
    foreach ([null, 'amber@list.test', null, 'birch@list.test'] as $i => $email) {
        $customerId = null;

        if ($email) {
            $db->createCommand()->insert(Table::CUSTOMERS, ['email' => $email, 'status' => 'active'])->execute();
            $customerId = (int)$db->getLastInsertID();
        }

        $db->createCommand()->insert(Table::SKIPPED_CARTS, [
            'customerId' => $customerId,
            'reason' => 'noConsent',
            'cartTotal' => 20,
            'currency' => 'USD',
            'abandonedAt' => Db::prepareDateForDb((clone $now)->modify("-{$i} hours")),
        ])->execute();
        $names[(int)$db->getLastInsertID()] = $email ?? "none {$i}";
    }

    $pages = static function(string $direction) use ($names): array {
        $listed = [];

        // Two to a page, so the rows each table is cut to have to be in the same order as the page.
        foreach ([1, 2] as $page) {
            foreach (AbandonedCart::$plugin->getReports()->getCartList(['status' => 'all'], $page, 2, 'customer', $direction)['rows'] as $row) {
                $listed[] = $names[(int)$row['id']];
            }
        }

        return $listed;
    };

    expect($pages('desc'))->toBe(['birch@list.test', 'amber@list.test', 'none 2', 'none 0'])
        ->and($pages('asc'))->toBe(['none 2', 'none 0', 'amber@list.test', 'birch@list.test']);
});
