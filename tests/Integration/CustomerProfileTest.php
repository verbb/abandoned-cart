<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\SkippedCart;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Writes cart history rows for a customer straight to the tables, as the engine leaves them for an address that
 * abandons a cart every few minutes. Each entry is `[minutesAgo, attributes]`.
 */
function customerProfileHistory(Customer $customer, array $recoveries, array $skipped): array
{
    $at = static fn(int $minutesAgo): string => Db::prepareDateForDb(new DateTime("-{$minutesAgo} minutes"));
    $recoveryRows = array_map(static fn(array $row): array => [
        $customer->id, $row[1]['status'] ?? Recovery::STATUS_ENDED, $row[1]['endReason'] ?? Recovery::END_NEWER_CART, 49, 'USD', 7200,
        $at($row[0]), $at($row[0] - 7 * 24 * 60), $row[1]['orderTotal'] ?? null,
    ], $recoveries);
    $skippedRows = array_map(static fn(array $row): array => [
        $customer->id, $row[1]['reason'] ?? SkippedCart::REASON_CONTACT_LIMIT, 49, 'USD', $at($row[0]),
    ], $skipped);

    foreach (array_chunk($recoveryRows, 2000) as $chunk) {
        Db::batchInsert(Table::RECOVERIES, ['customerId', 'status', 'endReason', 'cartTotal', 'currency', 'attributionWindowMinutes', 'abandonedAt', 'expiresAt', 'orderTotal'], $chunk);
    }

    foreach (array_chunk($skippedRows, 2000) as $chunk) {
        Db::batchInsert(Table::SKIPPED_CARTS, ['customerId', 'reason', 'cartTotal', 'currency', 'abandonedAt'], $chunk);
    }

    // Recovery ids, newest cart first.
    return array_map('intval', (new Query())->select(['id'])->from([Table::RECOVERIES])->where(['customerId' => $customer->id])->orderBy(['abandonedAt' => SORT_DESC])->column());
}

function customerProfileAttempts(int $recoveryId, array $statuses): array
{
    foreach ($statuses as $index => $status) {
        Db::insert(Table::ATTEMPTS, ['recoveryId' => $recoveryId, 'position' => $index + 1, 'status' => $status, 'dueAt' => Db::prepareDateForDb(new DateTime())]);
    }

    return array_map('intval', (new Query())->select(['id'])->from([Table::ATTEMPTS])->where(['recoveryId' => $recoveryId])->orderBy(['position' => SORT_ASC])->column());
}

it('lists a customer’s newest carts on their record, and counts every cart in its figures', function() {
    $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('checkout.monitor@example.test');

    // 70 carts in the last 30 days that each replaced the one before, two recovered carts and one finished sequence
    // before that, then 30 recent and 10 older Contact Limit skips and 5 recent carts without consent.
    $recoveryIds = customerProfileHistory($customer, [
        ...array_map(static fn(int $i): array => [$i * 10, $i === 1 ? ['status' => Recovery::STATUS_ACTIVE, 'endReason' => null] : []], range(1, 70)),
        [40 * 24 * 60, ['status' => Recovery::STATUS_RECOVERED, 'endReason' => null, 'orderTotal' => 30.5]],
        [41 * 24 * 60, ['status' => Recovery::STATUS_RECOVERED, 'endReason' => null, 'orderTotal' => 19.5]],
        [45 * 24 * 60, ['endReason' => Recovery::END_FINISHED]],
    ], [
        ...array_map(static fn(int $i): array => [12 * 60 + $i * 10, []], range(1, 30)),
        ...array_map(static fn(int $i): array => [50 * 24 * 60 + $i * 10, []], range(1, 10)),
        ...array_map(static fn(int $i): array => [3 + $i, ['reason' => SkippedCart::REASON_NO_CONSENT]], range(1, 5)),
    ]);

    // The newest cart is in recovery with one email sent. The finished sequence sent two, one of them clicked.
    customerProfileAttempts($recoveryIds[0], [Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED]);
    $finished = customerProfileAttempts(end($recoveryIds), [Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED]);
    Db::insert(Table::VISITS, ['recoveryId' => end($recoveryIds), 'attemptId' => $finished[0], 'result' => 'restored']);

    $variables = CustomersController::profileVariables($customer);

    expect($variables['stats'])->toMatchArray([
        'recentCarts' => 105,
        'allCarts' => 118,
        'recovered' => 2,
        'revenue' => 50.0,
        'sent' => 3,
        'clicked' => 1,
    ])->and($variables['noticed'])->toBe([
        Craft::t('abandoned-cart', '**{count} of {total} carts weren’t emailed** because of the Contact Limit.', ['count' => 30, 'total' => 105]),
        Craft::t('abandoned-cart', '**Clicks but rarely buys.** Clicked through {clicked} of {carts} carts and completed {recovered} of them.', ['clicked' => 1, 'carts' => 1, 'recovered' => 0]),
    ]);

    // Only the newest carts are listed, newest first, and only their email progress is read: five skipped carts and 45
    // recoveries, of which only the newest has emails.
    $abandonedAt = array_column($variables['history'], 'abandonedAt');
    $sorted = $abandonedAt;
    rsort($sorted);

    expect($variables['history'])->toHaveCount(50)
        ->and($abandonedAt)->toBe($sorted)
        ->and(array_keys($variables['progress']))->toBe([$recoveryIds[0]])
        ->and(array_column($variables['progress'][$recoveryIds[0]], 'status'))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED]);

    $html = Craft::$app->getView()->renderTemplate('abandoned-cart/customers/_profile', $variables, View::TEMPLATE_MODE_CP);

    expect(substr_count($html, 'class="ac-pips"'))->toBe(50)
        ->and($html)->toContain('Newest 50 of 118')
        ->and($html)->toContain('href="' . Html::encode(UrlHelper::url('abandoned-cart/carts', ['search' => 'checkout.monitor@example.test'])) . '">');
});

it('opens the record of a customer with more carts than PostgreSQL can bind in one query', function() {
    $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('busy.monitor@example.test');
    customerProfileHistory($customer, array_map(static fn(int $i): array => [$i * 5, []], range(1, 66000)), []);

    $variables = CustomersController::profileVariables($customer);

    expect($variables['stats']['allCarts'])->toBe(66000)
        ->and($variables['history'])->toHaveCount(50);
});
