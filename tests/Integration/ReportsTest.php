<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Every report query runs on an empty store and on one with a cart in recovery, a recovered cart and a skipped cart,
 * so database-specific SQL fails here rather than on the Overview.
 */
function runEveryReport(): array
{
    $reports = AbandonedCart::$plugin->getReports();
    $start = new DateTime('-30 days');
    $end = new DateTime('+1 day');
    $sequences = AbandonedCart::$plugin->getSequences()->getAllSequences();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('report.one@example.test');
    $results = [
        'currency' => $reports->getCurrency(),
        'any' => $reports->hasAnyRecoveries(),
        'active' => $reports->countActiveRecoveries(),
        'sequenceStats' => $reports->getSequenceStats($start),
        'rightNow' => $reports->getRightNow(),
        'summary' => $reports->getSummary($start, $end),
        'daily' => $reports->getDailyRevenue($start, $end),
        'reasons' => $reports->getOutcomeReasons($start, $end),
        'recent' => $reports->getRecentRecoveries(),
        'frequent' => $reports->countFrequentAbandoners($start, 1),
        'opportunity' => $reports->getOpportunity($start),
        'cartCounts' => $reports->getCartCounts(),
        'customerCounts' => $reports->getCustomerCounts(),
        'history' => $customer ? $reports->getCustomerHistory($customer->id) : [],
    ];

    foreach ($sequences as $sequence) {
        $results['emailStats'][$sequence->id] = $reports->getEmailStats($sequence->getEmails(), $start);
    }

    foreach (['all', 'recovery', 'recovered', 'not', 'skipped'] as $status) {
        foreach (['abandonedAt', 'cartTotal', 'customer'] as $sort) {
            $results['carts'][$status][$sort] = $reports->getCartList(['status' => $status, 'search' => 'report'], 1, 10, $sort, 'asc');
        }
    }

    foreach (['all', 'active', 'unsubscribed', 'doNotEmail'] as $status) {
        foreach (['carts', 'recovered', 'revenue', 'lastAbandoned', 'customer'] as $sort) {
            $results['customers'][$status][$sort] = $reports->getCustomerList(['status' => $status, 'search' => 'report'], 1, 10, $sort, 'desc');
        }
    }

    $ids = array_map(static fn(array $row): int => (int)$row['id'], $results['carts']['all']['abandonedAt']['rows'] ?? []);
    $results['progress'] = $reports->getEmailProgress($ids);

    return $results;
}

it('runs every report on an empty store', function() {
    $results = runEveryReport();

    expect($results['any'])->toBeFalse()
        ->and($results['summary']['recovered'])->toEqual(0)
        ->and($results['cartCounts']['all'] ?? 0)->toEqual(0);
});

it('runs every report with carts in each state', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('report.one@example.test', idleMinutes: 90);
    $recovered = $this->createCart('report.two@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getCustomers()->changeStatus(AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('report.three@example.test'), 'doNotEmail', 'staff');
    $this->createCart('report.three@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($recovered);

    $results = runEveryReport();
    $statuses = array_map(static fn(array $row) => $row['state'], $results['carts']['all']['abandonedAt']['rows']);

    expect($results['any'])->toBeTrue()
        ->and((int)$results['summary']['recovered'])->toBe(1)
        ->and($statuses)->toContain('recovery', 'recovered', 'skipped')
        ->and($results['recent'])->toHaveCount(1)
        ->and($results['history'])->not->toBeEmpty();
});

it('leaves blocked-domain carts out of the Overview but lists them as skipped', function() {
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['bots.example'];
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('real.person@example.test', idleMinutes: 90);
    $this->createCart('crawler@bots.example', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $reports = AbandonedCart::$plugin->getReports();
    $start = new DateTime('-30 days');
    $end = new DateTime('+1 day');
    $summary = $reports->getSummary($start, $end);
    $skippedRows = $reports->getCartList(['status' => 'skipped'], 1, 10)['rows'];

    expect((int)$summary['abandoned'])->toBe(1)
        ->and((int)$summary['skipped'])->toBe(0)
        ->and((int)$summary['blockedDomains'])->toBe(1)
        ->and($reports->getOutcomeReasons($start, $end)['skipped'])->not->toHaveKey('blockedDomain')
        ->and(array_column($skippedRows, 'reason'))->toBe(['blockedDomain']);
});

it('counts recoveries that ran out after a failed email as failed', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('failed.one@example.test', idleMinutes: 90);
    $this->createCart('finished.two@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $db = Craft::$app->getDb();
    $ids = (new craft\db\Query())->select(['r.id'])->from(['r' => verbb\abandonedcart\db\Table::RECOVERIES])
        ->innerJoin(['c' => verbb\abandonedcart\db\Table::CUSTOMERS], '[[c.id]] = [[r.customerId]]')
        ->orderBy(['c.email' => SORT_ASC])->column();
    $db->createCommand()->update(verbb\abandonedcart\db\Table::RECOVERIES, ['status' => Recovery::STATUS_ENDED, 'endReason' => Recovery::END_FINISHED], ['id' => $ids])->execute();
    $db->createCommand()->update(verbb\abandonedcart\db\Table::ATTEMPTS, ['status' => 'failed'], ['recoveryId' => $ids[0], 'position' => 1])->execute();

    $reasons = AbandonedCart::$plugin->getReports()->getOutcomeReasons(new DateTime('-30 days'), new DateTime('+1 day'));

    expect($reasons['failed'])->toBe(1)
        ->and($reasons['ended'][Recovery::END_FINISHED])->toBe(2);
});

it('searches carts and customers regardless of letter case', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('Jane.Doe@Example.com', idleMinutes: 90);

    // A name that isn't part of the email address, so a name search can only match the user's full name.
    $this->createCart('Customer.M77@Example.com', idleMinutes: 90);
    $user = User::find()->email('customer.m77@example.com')->status(null)->one();
    $user->fullName = 'Mary Smith';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    AbandonedCart::$plugin->getRecoveries()->run();

    $reports = AbandonedCart::$plugin->getReports();
    $cartEmails = static fn(string $search): array => array_column($reports->getCartList(['search' => $search])['rows'], 'email');
    $customerEmails = static fn(string $search): array => array_column($reports->getCustomerList(['search' => $search])['rows'], 'email');

    expect($cartEmails('Jane.Doe@Example.com'))->toBe(['jane.doe@example.com'])
        ->and($cartEmails('JANE'))->toBe(['jane.doe@example.com'])
        ->and($customerEmails('Jane.Doe@Example.com'))->toBe(['jane.doe@example.com'])
        ->and($customerEmails('mary smith'))->toBe(['customer.m77@example.com'])
        ->and($customerEmails('SMITH'))->toBe(['customer.m77@example.com']);
});

/**
 * Recoveries and skipped carts for the list tests. Times and totals never tie across the two tables (their IDs can),
 * so each list order has one right answer; they do tie within a table, where the ID breaks the tie.
 */
function seedListHistory(): void
{
    $db = Craft::$app->getDb();
    $customer = static function(string $email) use ($db): int {
        $db->createCommand()->insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => $email, 'status' => 'active'])->execute();

        return (int)$db->getLastInsertID();
    };
    $now = new DateTime();
    $at = static fn(int $minutes): string => craft\helpers\Db::prepareDateForDb((clone $now)->modify("-{$minutes} minutes"));
    $shared = $customer('amber.shared@list.test');

    foreach ([[10, 'active', 40], [20, 'recovered', 60], [20, 'ended', 60], [30, 'ended', 20], [50, 'active', 80], [60, 'ended', 40], [80, 'recovered', 100]] as $i => [$minutes, $status, $total]) {
        $db->createCommand()->insert(verbb\abandonedcart\db\Table::RECOVERIES, [
            'customerId' => $i < 2 ? $shared : $customer(($i % 2 ? 'amber' : 'birch') . ".r{$i}@list.test"),
            'status' => $status,
            'cartTotal' => $total,
            'currency' => 'USD',
            'attributionWindowMinutes' => 60,
            'abandonedAt' => $at($minutes),
            'expiresAt' => craft\helpers\Db::prepareDateForDb(new DateTime('+1 day')),
        ])->execute();
    }

    foreach ([[15, 'noConsent', 15], [25, 'noConsent', 35], [25, 'contactLimit', 35], [35, 'noConsent', 55], [45, 'contactLimit', 75], [55, 'noConsent', 15], [65, 'noConsent', 95], [75, 'contactLimit', 55], [85, 'noConsent', 35]] as $i => [$minutes, $reason, $total]) {
        $db->createCommand()->insert(verbb\abandonedcart\db\Table::SKIPPED_CARTS, [
            'customerId' => $i === 4 ? null : $customer(($i % 2 ? 'amber' : 'birch') . ".s{$i}@list.test"),
            'reason' => $reason,
            'cartTotal' => $total,
            'currency' => 'USD',
            'abandonedAt' => $at($minutes),
        ])->execute();
    }
}

/**
 * The Carts list worked out in PHP from every row in both tables: what one page of it should hold.
 */
function expectedCartList(string $status, string $search, string $sort, string $direction): array
{
    $recoveries = (new craft\db\Query())
        ->select(['r.id', 'r.status', 'r.cartTotal', 'r.abandonedAt', 'c.email'])
        ->from(['r' => verbb\abandonedcart\db\Table::RECOVERIES])
        ->leftJoin(['c' => verbb\abandonedcart\db\Table::CUSTOMERS], '[[c.id]] = [[r.customerId]]')
        ->all();
    $skipped = (new craft\db\Query())
        ->select(['s.id', 's.cartTotal', 's.abandonedAt', 'c.email'])
        ->from(['s' => verbb\abandonedcart\db\Table::SKIPPED_CARTS])
        ->leftJoin(['c' => verbb\abandonedcart\db\Table::CUSTOMERS], '[[c.id]] = [[s.customerId]]')
        ->all();
    $rows = [];

    foreach ($recoveries as $row) {
        $rows[] = ['kind' => 'recovery', 'state' => match ($row['status']) {
            Recovery::STATUS_ACTIVE => 'recovery',
            Recovery::STATUS_RECOVERED => 'recovered',
            default => 'not',
        }] + $row;
    }

    foreach ($skipped as $row) {
        $rows[] = ['kind' => 'skipped', 'state' => 'skipped'] + $row;
    }

    $rows = array_filter($rows, static fn(array $row): bool => ($status === 'all' || $row['state'] === $status)
        && ($search === '' || stripos((string)$row['email'], $search) !== false));
    $key = match ($sort) {
        'cartTotal' => static fn(array $row) => (float)$row['cartTotal'],
        'customer' => static fn(array $row) => $row['email'],
        default => static fn(array $row) => $row['abandonedAt'],
    };
    // MySQL sorts NULL first and PostgreSQL last, as the database does for the list.
    $nullsLast = Craft::$app->getDb()->getIsPgsql();

    usort($rows, static function(array $a, array $b) use ($key, $direction, $nullsLast): int {
        [$x, $y] = [$key($a), $key($b)];
        $order = match (true) {
            $x === $y => 0,
            $x === null => $nullsLast ? 1 : -1,
            $y === null => $nullsLast ? -1 : 1,
            default => $x <=> $y,
        };

        return ($direction === 'asc' ? $order : -$order) ?: (int)$b['id'] <=> (int)$a['id'];
    });

    return array_map(static fn(array $row): string => $row['kind'] . '-' . $row['id'], array_values($rows));
}

/**
 * The SQL statements a report call runs against the plugin's tables, read from Yii's query profiling.
 */
function reportStatements(callable $report): array
{
    $db = Craft::$app->getDb();
    $logger = Craft::getLogger();
    [$profiling, $flushInterval] = [$db->enableProfiling, $logger->flushInterval];
    $db->enableProfiling = true;
    $logger->flush();
    $logger->flushInterval = PHP_INT_MAX;

    try {
        $report();

        $statements = array_filter($logger->messages, static fn(array $message): bool => $message[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN
            && $message[2] === 'yii\db\Command::query'
            && str_contains($message[0], 'abandonedcart_'));

        return array_values(array_column($statements, 0));
    } finally {
        $db->enableProfiling = $profiling;
        $logger->flushInterval = $flushInterval;
        $logger->flush();
    }
}

it('lists every page of carts in the same order as the whole history, for each view, search and sort', function() {
    seedListHistory();
    $reports = AbandonedCart::$plugin->getReports();

    foreach (['all', 'recovery', 'recovered', 'not', 'skipped'] as $status) {
        foreach (['', 'amber'] as $search) {
            foreach (['abandonedAt', 'cartTotal', 'customer'] as $sort) {
                foreach (['desc', 'asc'] as $direction) {
                    $expected = expectedCartList($status, $search, $sort, $direction);
                    $listed = [];

                    for ($page = 1; $page <= intdiv(count($expected), 3) + 2; $page++) {
                        $result = $reports->getCartList(['status' => $status, 'search' => $search], $page, 3, $sort, $direction);
                        $listed = array_merge($listed, array_map(static fn(array $row): string => $row['kind'] . '-' . $row['id'], $result['rows']));

                        expect($result['total'])->toBe(count($expected), "{$status}/{$search}/{$sort}/{$direction} total");
                    }

                    expect($listed)->toBe($expected, "{$status}/{$search}/{$sort}/{$direction} order");
                }
            }
        }
    }

    expect(array_keys($reports->getCartList(['status' => 'all'], 1, 3)['rows'][0]))
        ->toBe(['kind', 'id', 'orderId', 'customerId', 'sequenceId', 'state', 'reason', 'cartTotal', 'currency', 'abandonedAt', 'email', 'customerUserId']);
});

it('reads only the rows up to the page from each table for the Carts list, not the merged history', function() {
    seedListHistory();
    $reports = AbandonedCart::$plugin->getReports();
    $statements = reportStatements(fn() => $reports->getCartList(['status' => 'all'], 3, 4));
    $merged = array_values(array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'UNION')));

    // One count per table, then one page query that merges each table's first 12 rows (3 pages of 4).
    expect($statements)->toHaveCount(3)
        ->and($merged)->toHaveCount(1)
        ->and($merged[0])->not->toContain('COUNT(')
        ->and(substr_count($merged[0], 'LIMIT 12'))->toBe(2)
        ->and(craft\helpers\Db::findIndex(verbb\abandonedcart\db\Table::SKIPPED_CARTS, ['abandonedAt']))->not->toBeNull()
        ->and(craft\helpers\Db::findIndex(verbb\abandonedcart\db\Table::SKIPPED_CARTS, ['customerId', 'abandonedAt']))->not->toBeNull();

    $skipped = reportStatements(fn() => $reports->getCartList(['status' => 'skipped'], 2, 5));

    expect($skipped)->toHaveCount(2)
        ->and(substr_count($skipped[1], 'LIMIT 10'))->toBe(1);
});

it('aggregates the history once for a page of the Customers list, and still totals a page past the end', function() {
    seedListHistory();
    $reports = AbandonedCart::$plugin->getReports();
    $first = null;
    $statements = reportStatements(function() use ($reports, &$first) {
        $first = $reports->getCustomerList(['status' => 'all'], 1, 4);
    });
    $past = $reports->getCustomerList(['status' => 'all'], 10, 4);
    $search = $reports->getCustomerList(['status' => 'all', 'search' => 'nobody'], 1, 4);

    expect($statements)->toHaveCount(1)
        ->and($first['total'])->toBe(14)
        ->and($first['rows'])->toHaveCount(4)
        ->and($first['rows'][0])->not->toHaveKey('listTotal')
        ->and(array_column($first['rows'], 'email'))->toBe(['amber.shared@list.test', 'birch.s8@list.test', 'amber.s7@list.test', 'birch.s6@list.test'])
        ->and($past)->toBe(['rows' => [], 'total' => 14])
        ->and($search)->toBe(['rows' => [], 'total' => 0]);
});
