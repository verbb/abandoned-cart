<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The Recovered Revenue chart's data for a date range, from the Overview's own action.
 */
function overviewChartData(int $days): array
{
    $app = Craft::$app;
    [$request, $response] = [$app->get('request'), $app->get('response')];
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false, 'queryParams' => ['range' => $days]]));
    $app->set('response', new Response());

    try {
        return (new OverviewController('overview', AbandonedCart::$plugin))->actionIndex()->variables['chartData'];
    } finally {
        $app->set('request', $request);
        $app->set('response', $response);
    }
}

it('gives the previous period’s own dates beside its revenue in the Overview’s chart', function(int $days) {
    $db = Craft::$app->getDb();
    $db->createCommand()->insert(Table::CUSTOMERS, ['email' => 'overview.chart@example.test', 'status' => 'active'])->execute();
    $customerId = (int)$db->getLastInsertID();
    $day = static fn(int $ago): string => (new DateTime("today -{$ago} days"))->format('Y-m-d');

    // One order in each period, on its third day from the end.
    foreach ([2 => 40, $days + 2 => 158] as $ago => $total) {
        $at = gmdate('Y-m-d H:i:s', (new DateTime($day($ago) . ' 12:00'))->getTimestamp());
        $db->createCommand()->insert(Table::RECOVERIES, ['customerId' => $customerId, 'status' => Recovery::STATUS_RECOVERED, 'orderTotal' => $total, 'currency' => 'USD', 'attributionWindowMinutes' => 60, 'abandonedAt' => $at, 'recoveredAt' => $at, 'expiresAt' => $at])->execute();
    }

    $chart = overviewChartData($days);
    $expected = static fn(int $lastDay, int $orderDay, float $total): array => array_map(static fn(int $ago): array => [$day($ago), $ago === $orderDay ? $total : 0.0], range($lastDay + $days - 1, $lastDay));

    expect($chart['rows'])->toBe($expected(0, 2, 40.0))
        ->and($chart['comparisonRows'])->toBe($expected($days, $days + 2, 158.0));
})->with(OverviewController::RANGES);
