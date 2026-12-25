<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Presets;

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
        'deletedEmailStats' => $reports->getDeletedEmailStats($start),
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

it('gives a recovered cart’s customer an account ID only while they have an account', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovered = $this->createCart('report.account@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($recovered);

    $reports = AbandonedCart::$plugin->getReports();
    // Commerce gives every guest an inactive user.
    $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('report.account@example.test');
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('report.account@example.test');
    $linkTo = fn(?int $userId) => Craft::$app->getDb()->createCommand()->update(verbb\abandonedcart\db\Table::CUSTOMERS, ['userId' => $userId], ['id' => $customer->id])->execute();

    foreach ([null, $user->id] as $userId) {
        $linkTo($userId);
        expect($reports->getRecentRecoveries()[0])->toMatchArray(['accountId' => null, 'photoUrl' => null]);
    }

    $user->username = $user->email;
    Craft::$app->getUsers()->activateUser($user);
    expect($reports->getRecentRecoveries()[0])->toMatchArray(['accountId' => $user->id, 'photoUrl' => null]);

    Craft::$app->getUsers()->deactivateUser($user);
    expect($reports->getRecentRecoveries()[0]['accountId'])->toBeNull();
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

it('leaves emails deleted from their sequence out of the Overview’s next 24 hours', function() {
    $plugin = AbandonedCart::$plugin;
    $presets = $plugin->getPresets();
    $bigCarts = $this->turnOn($presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_THREE_REMINDERS), [
        'name' => 'Big Carts',
        'audienceType' => Sequence::AUDIENCE_CART_VALUE,
        'audienceSettings' => ['operator' => 'atLeast', 'amount' => 100],
    ]));
    $default = $this->turnOn($plugin->getSequences()->getFallbackSequence());
    $this->createCart('due.default@example.test', idleMinutes: 90);
    $this->createCart('due.big@example.test', $this->createVariant(150), idleMinutes: 90);
    $plugin->getRecoveries()->run();

    // Email 1 has gone out to both carts. Emails 2 and 3 of each are due within the day.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('+2 hours'))], ['status' => 'scheduled']);
    $rightNow = fn(): array => array_intersect_key($plugin->getReports()->getRightNow(), ['inRecovery' => true, 'scheduled' => true]);

    expect($rightNow())->toBe(['inRecovery' => 2, 'scheduled' => 4])
        ->and($plugin->getEmails()->deleteEmail($default->getEmails()[1]))->toBeTrue()
        ->and($rightNow())->toBe(['inRecovery' => 2, 'scheduled' => 3])
        // Deleting a sequence deletes its emails. Its carts stay in recovery until their recovery period ends.
        ->and($plugin->getSequences()->deleteSequence($bigCarts))->toBeTrue()
        ->and($rightNow())->toBe(['inRecovery' => 2, 'scheduled' => 1]);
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

it('leaves emails due as the recovery period ends, or later, out of the Overview’s next 24 hours', function() {
    $plugin = AbandonedCart::$plugin;
    $sequence = $plugin->getSequences()->getFallbackSequence();
    // Email 2 is due 1 day after email 1, the moment a 1-day recovery period ends.
    $sequence->recoveryWindowMinutes = 1440;
    $this->turnOn($sequence);
    $this->createCart('late.count@example.test', idleMinutes: 90);
    $plugin->getRecoveries()->run();

    $customer = $plugin->getCustomers()->getCustomerByEmail('late.count@example.test');
    $recovery = $plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    $second = $recovery->getAttempts()[1];
    $scheduled = function(string $change) use ($plugin, $recovery, $second): int {
        craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb((clone $recovery->expiresAt)->modify($change))], ['id' => $second->id]);

        return $plugin->getReports()->getRightNow()['scheduled'];
    };

    expect($second->dueAt->getTimestamp())->toBe($recovery->expiresAt->getTimestamp())
        ->and($scheduled('-1 minute'))->toBe(1)
        ->and($scheduled('+0 minutes'))->toBe(0)
        ->and($scheduled('+1 minute'))->toBe(0)
        ->and($plugin->getReports()->getRightNow()['inRecovery'])->toBe(1);
});

it('counts a restored visit as a click on the sent email it came from', function() {
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $this->turnOn($sequence);
    $this->createCart('clicked.one@example.test', idleMinutes: 90);
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $recoveries->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('clicked.one@example.test');
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];
    $attempts = $recovery->getAttempts();
    $recoveries->recordVisit($recovery, $attempts[0], 'restored');

    // A visit through an email that hasn't gone out isn't a click on it.
    $recoveries->recordVisit($recovery, $attempts[1], 'restored');

    $emails = $sequence->getEmails();
    $stats = AbandonedCart::$plugin->getReports()->getEmailStats($emails, new DateTime('-30 days'));

    expect($stats[$emails[0]->id]['sent'])->toBe(1)
        ->and($stats[$emails[0]->id]['clicked'])->toBe(1)
        ->and($stats[$emails[1]->id]['clicked'])->toBe(0);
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
 * A Commerce order for skipped carts without a customer, which are listed under its email. Commerce keeps the address as
 * it was entered, so it can have capitals.
 */
function createGuestOrder(string $email): int
{
    $commerce = craft\commerce\Plugin::getInstance();
    $order = new craft\commerce\elements\Order([
        'number' => $commerce->getCarts()->generateCartNumber(),
        'orderSiteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'storeId' => $commerce->getStores()->getPrimaryStore()->id,
    ]);
    $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail(strtolower($email)));
    Craft::$app->getElements()->saveElement($order, false);
    craft\helpers\Db::update(craft\commerce\db\Table::ORDERS, ['email' => $email], ['id' => $order->id], [], false);

    return $order->id;
}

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

    // The skipped cart without a customer keeps its Commerce order, which gives the list its email.
    $guestOrderId = createGuestOrder('Amber.Guest@List.test');

    foreach ([[15, 'noConsent', 15], [25, 'noConsent', 35], [25, 'contactLimit', 35], [35, 'noConsent', 55], [45, 'contactLimit', 75], [55, 'noConsent', 15], [65, 'noConsent', 95], [75, 'contactLimit', 55], [85, 'noConsent', 35]] as $i => [$minutes, $reason, $total]) {
        $db->createCommand()->insert(verbb\abandonedcart\db\Table::SKIPPED_CARTS, [
            'customerId' => $i === 4 ? null : $customer(($i % 2 ? 'amber' : 'birch') . ".s{$i}@list.test"),
            'orderId' => $i === 4 ? $guestOrderId : null,
            'reason' => $reason,
            'cartTotal' => $total,
            'currency' => 'USD',
            'abandonedAt' => $at($minutes),
        ])->execute();
    }
}

/**
 * Runs the scheduler while a module refuses the new customer for `$email`, as `docs/developers/events.md` shows, so that
 * cart is skipped without a customer.
 */
function runRefusingCustomer(string $email): void
{
    $customers = AbandonedCart::$plugin->getCustomers();
    $refuse = function(verbb\abandonedcart\events\CustomerEvent $event) use ($email) {
        $event->isValid = $event->customer->email !== $email;
    };
    $customers->on(verbb\abandonedcart\services\Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);

    try {
        AbandonedCart::$plugin->getRecoveries()->run();
    } finally {
        $customers->off(verbb\abandonedcart\services\Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);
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
        ->select(['s.id', 's.cartTotal', 's.abandonedAt', 'c.email', 'orderEmail' => 'o.email'])
        ->from(['s' => verbb\abandonedcart\db\Table::SKIPPED_CARTS])
        ->leftJoin(['c' => verbb\abandonedcart\db\Table::CUSTOMERS], '[[c.id]] = [[s.customerId]]')
        ->leftJoin(['o' => craft\commerce\db\Table::ORDERS], '[[o.id]] = [[s.orderId]]')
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
        // A skipped cart without a customer is listed under its order's email, in lower case.
        $row['email'] ??= $row['orderEmail'] === null ? null : strtolower($row['orderEmail']);
        unset($row['orderEmail']);
        $rows[] = ['kind' => 'skipped', 'state' => 'skipped'] + $row;
    }

    $rows = array_filter($rows, static fn(array $row): bool => ($status === 'all' || $row['state'] === $status)
        && ($search === '' || stripos((string)$row['email'], $search) !== false));
    $key = match ($sort) {
        'cartTotal' => static fn(array $row) => (float)$row['cartTotal'],
        'customer' => static fn(array $row) => $row['email'],
        default => static fn(array $row) => $row['abandonedAt'],
    };

    usort($rows, static function(array $a, array $b) use ($key, $direction): int {
        // A cart without an email address sorts before every address, on each database.
        $order = $key($a) <=> $key($b);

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

it('searches each part of the Carts list for one email column, so a search can start from the matching customers', function() {
    seedListHistory();
    $reports = AbandonedCart::$plugin->getReports();
    $statements = reportStatements(fn() => $reports->getCartList(['status' => 'all', 'search' => 'amber'], 1, 4));
    $counts = array_values(array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'COUNT(')));
    $likes = array_map(static fn(string $sql): int => preg_match_all('/\bi?like\b/i', $sql), $counts);

    // Recoveries, skipped carts with a customer, and skipped carts without one, each counted with a single match. One
    // condition matching the customer's email or the order's would read every cart in the history.
    expect($counts)->toHaveCount(3)
        ->and($likes)->toBe([1, 1, 1])
        ->and($reports->getCartList(['status' => 'all', 'search' => 'amber'], 1, 4)['total'])->toBe(count(expectedCartList('all', 'amber', 'abandonedAt', 'desc')));
});

it('reads a Carts search that matches many carts in list order, and leaves out the parts that match none', function() {
    seedListHistory();
    $db = Craft::$app->getDb();
    $db->createCommand()->insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => 'dense@list.test', 'status' => 'active'])->execute();
    $customerId = (int)$db->getLastInsertID();
    $orderId = createGuestOrder('Crowd@List.test');
    $now = new DateTime();
    $rows = [];

    // More matching carts than a part reads whole, two to a minute so the ID breaks ties. One search matches carts with a
    // customer, and the other carts without one, which are found by their order's email.
    foreach ([[$customerId, null], [null, $orderId]] as [$cartCustomerId, $cartOrderId]) {
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = [$cartCustomerId, $cartOrderId, 'noConsent', 10 + $i % 7, 'USD', craft\helpers\Db::prepareDateForDb((clone $now)->modify('-' . (90 + intdiv($i, 2)) . ' minutes'))];
        }
    }

    craft\helpers\Db::batchInsert(verbb\abandonedcart\db\Table::SKIPPED_CARTS, ['customerId', 'orderId', 'reason', 'cartTotal', 'currency', 'abandonedAt'], $rows);
    $reports = AbandonedCart::$plugin->getReports();
    $page = static fn(array $result): array => array_map(static fn(array $row): string => $row['kind'] . '-' . $row['id'], $result['rows']);
    $pageStatements = static fn(string $search, string $sort): array => array_values(array_filter(
        reportStatements(fn() => $reports->getCartList(['status' => 'all', 'search' => $search], 2, 3, $sort)),
        static fn(string $sql): bool => !str_contains($sql, 'COUNT('),
    ));
    $pages = $pageStatements('dense', 'abandonedAt');
    $guestPages = $pageStatements('crowd', 'customer');
    $none = reportStatements(fn() => $reports->getCartList(['status' => 'all', 'search' => 'nobody'], 1, 3));

    // Only the skipped carts match, so the page reads that part alone, in list order up to the end of the page.
    expect($pages)->toHaveCount(1)
        ->and($pages[0])->toMatch("/COALESCE\\([^)]*, ''\\)/")
        ->and(substr_count($pages[0], 'LIMIT 6'))->toBe(1)
        ->and($guestPages)->toHaveCount(1)
        ->and($guestPages[0])->toMatch("/COALESCE\\(LOWER\\([^)]*\\), ''\\)/")
        ->and(substr_count($guestPages[0], 'LIMIT 6'))->toBe(1)
        ->and($none)->toHaveCount(3)
        ->and($reports->getCartList(['status' => 'all', 'search' => 'nobody'], 1, 3))->toBe(['rows' => [], 'total' => 0]);

    foreach (['dense', 'crowd'] as $search) {
        foreach (['abandonedAt' => 'desc', 'cartTotal' => 'asc', 'customer' => 'asc'] as $sort => $direction) {
            $expected = expectedCartList('all', $search, $sort, $direction);

            foreach ([1, 2, 40] as $number) {
                $result = $reports->getCartList(['status' => 'all', 'search' => $search], $number, 3, $sort, $direction);

                expect($result['total'])->toBe(1001)
                    ->and($page($result))->toBe(array_slice($expected, ($number - 1) * 3, 3), "{$search}/{$sort}/{$direction} page {$number}");
            }
        }
    }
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

/**
 * Gives the order of the only skipped cart an address with a capital letter, as a customer could type it at checkout.
 * Customer emails are stored in lower case, but Commerce keeps the order's as it was entered.
 */
function capitaliseSkippedOrderEmail(string $email): void
{
    $orderId = (new craft\db\Query())->select(['orderId'])->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->scalar();
    craft\helpers\Db::update(craft\commerce\db\Table::ORDERS, ['email' => ucfirst($email)], ['id' => $orderId], [], false);
}

it('lists a cart whose customer a module refused under its order’s email', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('refused.list@example.test', idleMinutes: 90);
    $this->createCart('listed.list@example.test', idleMinutes: 90);
    runRefusingCustomer('refused.list@example.test');
    capitaliseSkippedOrderEmail('refused.list@example.test');

    $reports = AbandonedCart::$plugin->getReports();
    $skipped = $reports->getCartList(['status' => 'skipped'], 1, 10)['rows'];
    $found = $reports->getCartList(['status' => 'all', 'search' => 'efused.list'], 1, 10)['rows'];
    $sorted = $reports->getCartList(['status' => 'all', 'search' => '.list@'], 1, 10, 'customer', 'asc')['rows'];

    // The order keeps the capital, but the row shows the address in lower case, and searching for that finds it.
    $exact = $reports->getCartList(['status' => 'all', 'search' => 'refused.list@example.test'], 1, 10)['rows'];

    expect($skipped)->toHaveCount(1)
        ->and($skipped[0]['customerId'])->toBeNull()
        ->and($skipped[0]['email'])->toBe('refused.list@example.test')
        ->and(array_column($found, 'email'))->toBe(['refused.list@example.test'])
        ->and(array_column($exact, 'email'))->toBe(['refused.list@example.test'])
        ->and(array_column($sorted, 'email'))->toBe(['listed.list@example.test', 'refused.list@example.test']);
});

it('searches and sorts carts when the plugin’s tables and Commerce’s have different collations', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        $this->markTestSkipped('Only MySQL compares values with different collations strictly.');
    }

    // Sites upgraded from Craft 4 often have Commerce's tables in an older collation than tables created on MySQL 8.
    // The customers table is converted to a collation that differs from the order email's for this test.
    $customers = $db->getSchema()->getRawTableName(verbb\abandonedcart\db\Table::CUSTOMERS);
    $orders = $db->getSchema()->getRawTableName(craft\commerce\db\Table::ORDERS);
    $columns = fn(string $table) => (new craft\db\Query())
        ->select(['COLUMN_NAME', 'COLLATION_NAME'])
        ->from('information_schema.COLUMNS')
        ->where(['TABLE_SCHEMA' => new yii\db\Expression('DATABASE()'), 'TABLE_NAME' => $table])
        ->pairs($db);
    $tableCollation = (new craft\db\Query())
        ->select(['TABLE_COLLATION'])
        ->from('information_schema.TABLES')
        ->where(['TABLE_SCHEMA' => new yii\db\Expression('DATABASE()'), 'TABLE_NAME' => $customers])
        ->scalar($db);
    $orderEmail = $columns($orders)['email'];
    $mixed = $orderEmail === 'utf8mb4_unicode_ci' ? 'utf8mb4_0900_ai_ci' : 'utf8mb4_unicode_ci';
    $convert = fn(string $collation) => $db->createCommand('ALTER TABLE ' . $db->quoteTableName($customers) . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . $collation)->execute();
    $before = $columns($customers);

    // MySQL commits an open transaction when a table is altered. The test's transaction is ended first, and the data
    // is written in its own transaction, rolled back before the table is converted back.
    $db->getTransaction()?->rollBack();
    $converted = false;
    $transaction = null;

    try {
        $convert($mixed);
        $converted = true;
        $during = $columns($customers)['email'];
        $transaction = $db->beginTransaction();

        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $this->createCart('refused.mixed@example.test', idleMinutes: 90);
        $this->createCart('listed.mixed@example.test', idleMinutes: 90);
        runRefusingCustomer('refused.mixed@example.test');
        capitaliseSkippedOrderEmail('refused.mixed@example.test');

        $reports = AbandonedCart::$plugin->getReports();
        $found = $reports->getCartList(['status' => 'all', 'search' => 'efused.mixed'], 1, 10)['rows'];
        $sorted = $reports->getCartList(['status' => 'all', 'search' => '.mixed@'], 1, 10, 'customer', 'asc')['rows'];
    } finally {
        $transaction?->rollBack();

        if ($converted) {
            $convert($tableCollation);
        }
    }

    expect($during)->toBe($mixed)->not->toBe($orderEmail)
        ->and(array_column($found, 'email'))->toBe(['refused.mixed@example.test'])
        ->and(array_column($sorted, 'email'))->toBe(['listed.mixed@example.test', 'refused.mixed@example.test'])
        ->and($columns($customers))->toBe($before);
});

it('sorts a Carts search with many matches by Customer as the page does when the tables have different collations', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        $this->markTestSkipped('Only MySQL compares values with different collations strictly.');
    }

    // As in the test above, the customers table is converted to a collation that differs from the order email's. MySQL
    // then compares the list's combined email in binary, where `m1@` sorts before `m@`, while either collation puts
    // `m@` first.
    $customers = $db->getSchema()->getRawTableName(verbb\abandonedcart\db\Table::CUSTOMERS);
    $orders = $db->getSchema()->getRawTableName(craft\commerce\db\Table::ORDERS);
    $columns = fn(string $table) => (new craft\db\Query())
        ->select(['COLUMN_NAME', 'COLLATION_NAME'])
        ->from('information_schema.COLUMNS')
        ->where(['TABLE_SCHEMA' => new yii\db\Expression('DATABASE()'), 'TABLE_NAME' => $table])
        ->pairs($db);
    $tableCollation = (new craft\db\Query())
        ->select(['TABLE_COLLATION'])
        ->from('information_schema.TABLES')
        ->where(['TABLE_SCHEMA' => new yii\db\Expression('DATABASE()'), 'TABLE_NAME' => $customers])
        ->scalar($db);
    $orderEmail = $columns($orders)['email'];
    $mixed = $orderEmail === 'utf8mb4_unicode_ci' ? 'utf8mb4_0900_ai_ci' : 'utf8mb4_unicode_ci';
    $convert = fn(string $collation) => $db->createCommand('ALTER TABLE ' . $db->quoteTableName($customers) . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . $collation)->execute();
    $before = $columns($customers);
    $email = 'COALESCE([[c.email]], LOWER([[o.email]]))';
    $pages = [];
    $expected = [];
    $first = [];

    $db->getTransaction()?->rollBack();
    $converted = false;
    $transaction = null;

    try {
        $convert($mixed);
        $converted = true;
        $during = $columns($customers)['email'];
        $transaction = $db->beginTransaction();
        $now = new DateTime();
        $rows = [];

        // More matching carts than a part reads whole, 600 for each customer.
        foreach (['m@sort.test', 'm1@sort.test'] as $address) {
            $db->createCommand()->insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => $address, 'status' => 'active'])->execute();
            $customerId = (int)$db->getLastInsertID();

            for ($i = 0; $i < 600; $i++) {
                $rows[] = [$customerId, 'noConsent', 10, 'USD', craft\helpers\Db::prepareDateForDb((clone $now)->modify('-' . (90 + $i) . ' minutes'))];
            }
        }

        craft\helpers\Db::batchInsert(verbb\abandonedcart\db\Table::SKIPPED_CARTS, ['customerId', 'reason', 'cartTotal', 'currency', 'abandonedAt'], $rows);
        $reports = AbandonedCart::$plugin->getReports();

        foreach (['asc' => SORT_ASC, 'desc' => SORT_DESC] as $direction => $order) {
            // Every match sorted by the page's own expression, with no limit per part.
            $all = (new craft\db\Query())
                ->select(['s.id', 'c.email'])
                ->from(['s' => verbb\abandonedcart\db\Table::SKIPPED_CARTS])
                ->leftJoin(['c' => verbb\abandonedcart\db\Table::CUSTOMERS], '[[c.id]] = [[s.customerId]]')
                ->leftJoin(['o' => craft\commerce\db\Table::ORDERS], '[[o.id]] = [[s.orderId]] AND [[s.customerId]] IS NULL')
                ->where(['like', 'c.email', 'sort.test'])
                ->orderBy([$email => $order, 's.id' => SORT_DESC])
                ->all();
            $first[$direction] = $all[0]['email'];

            // Page 120 ends with the first customer's last carts, and page 121 starts with the other's.
            foreach ([1, 2, 120, 121] as $number) {
                $result = $reports->getCartList(['status' => 'all', 'search' => 'sort.test'], $number, 5, 'customer', $direction);
                $pages["{$direction} {$number}"] = [$result['total'], array_map(static fn(array $row): string => $row['kind'] . '-' . $row['id'], $result['rows'])];
                $expected["{$direction} {$number}"] = [1200, array_map(static fn(array $row): string => 'skipped-' . $row['id'], array_slice($all, ($number - 1) * 5, 5))];
            }
        }
    } finally {
        $transaction?->rollBack();

        if ($converted) {
            $convert($tableCollation);
        }
    }

    // The page's order has to be the binary one, or the parts could be cut in either order without a difference.
    expect($during)->toBe($mixed)->not->toBe($orderEmail)
        ->and($first)->toBe(['asc' => 'm1@sort.test', 'desc' => 'm@sort.test'])
        ->and($pages)->toBe($expected)
        ->and($columns($customers))->toBe($before);
});

it('shows the order’s email on the page of a cart whose customer a module refused', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    // Commerce keeps the address as it was entered, and the page shows it in lower case, as the Carts list does.
    $this->createCart('Refused.page@example.test', idleMinutes: 90);
    runRefusingCustomer('refused.page@example.test');

    $id = (int)(new craft\db\Query())->select(['id'])->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->scalar();
    $skipped = AbandonedCart::$plugin->getRecoveries()->getSkippedCartById($id);
    $order = craft\commerce\elements\Order::find()->id($skipped->orderId)->status(null)->one();
    $template = Craft::$app->getView()->resolveTemplate('abandoned-cart/carts/_skipped', craft\web\View::TEMPLATE_MODE_CP);

    // Craft's CP layout and the sidebar toggle in the main block need a web request, so the page renders without them,
    // as its own variables and details sidebar, and prints its title.
    $source = preg_replace(['/^{% extends .+? %}\n/', '/{% block main %}.*?{% endblock %}\n/s'], '', file_get_contents($template)) . '<h1>{{ title }}</h1>';

    // The variables CartsController::actionViewSkipped() passes.
    $html = Craft::$app->getView()->renderString($source, [
        'skipped' => $skipped,
        'order' => $order,
        'cart' => verbb\abandonedcart\models\CartSummary::fromOrder($order),
        'customer' => null,
        'customerName' => null,
        'consentField' => null,
    ], craft\web\View::TEMPLATE_MODE_CP);

    expect($order->getEmail())->toBe('Refused.page@example.test')
        ->and($html)->toContain('<h1>refused.page@example.test</h1>')
        ->and($html)->toContain('refused.page@<wbr>example.test');
});

it('totals each local day of recovered revenue as adding up the orders does, across clock changes', function(string $timezone, string $from, string $to) {
    $app = Craft::$app;
    $db = $app->getDb();
    $original = $app->getTimeZone();
    $app->setTimeZone($timezone);

    try {
        $db->createCommand()->insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => 'daily.revenue@example.test', 'status' => 'active'])->execute();
        $customerId = (int)$db->getLastInsertID();
        $zone = new DateTimeZone($timezone);
        $start = new DateTime($from, $zone);
        $end = new DateTime($to, $zone);
        $expected = [];

        for ($day = clone $start; $day < $end; $day->modify('+1 day')) {
            $expected[$day->format('Y-m-d')] = 0.0;
        }

        // An order every 25 minutes, from just before the period to just after it.
        for ($time = $start->getTimestamp() - 3600, $i = 1; $time < $end->getTimestamp() + 3600; $time += 1500, $i++) {
            $total = $i + 0.25;
            $rows[] = [$customerId, Recovery::STATUS_RECOVERED, $total, 'USD', 60, $at = gmdate('Y-m-d H:i:s', $time), $at, $at];

            if ($time >= $start->getTimestamp() && $time < $end->getTimestamp()) {
                $expected[(new DateTime('@' . $time))->setTimezone($zone)->format('Y-m-d')] += $total;
            }
        }

        $db->createCommand()->batchInsert(verbb\abandonedcart\db\Table::RECOVERIES, ['customerId', 'status', 'orderTotal', 'currency', 'attributionWindowMinutes', 'abandonedAt', 'recoveredAt', 'expiresAt'], $rows)->execute();
        $daily = null;
        $statements = reportStatements(function() use (&$daily, $start, $end) {
            $daily = AbandonedCart::$plugin->getReports()->getDailyRevenue($start, $end);
        });
    } finally {
        $app->setTimeZone($original);
    }

    expect($daily)->toEqual($expected)
        ->and(array_keys($daily))->toBe(array_keys($expected))
        ->and(implode(' ', $statements))->toContain('SUM(');
})->with([
    'no clock changes, with a half-hour offset' => ['Asia/Kolkata', '2026-03-01', '2026-03-05'],
    'clocks go back' => ['Australia/Melbourne', '2026-04-03', '2026-04-07'],
    'clocks go forward' => ['America/New_York', '2026-03-06', '2026-03-10'],
    'clocks change by half an hour' => ['Australia/Lord_Howe', '2026-10-02', '2026-10-06'],
    'UTC' => ['UTC', '2026-06-01', '2026-06-03'],
]);

it('shows each email’s results on the Overview without more queries for more sequences', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $this->turnOn($sequences->getFallbackSequence());
    $this->createCart('overview.emails@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $overview = function(): array {
        $app = Craft::$app;
        [$request, $response] = [$app->get('request'), $app->get('response')];
        $app->set('request', new craft\web\Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
        $app->set('response', new craft\web\Response());

        try {
            $result = (new verbb\abandonedcart\controllers\OverviewController('overview', AbandonedCart::$plugin))->actionIndex();

            return $result->variables['sequences'];
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
        }
    };
    $one = count(reportStatements($overview));

    foreach (['Second', 'Third', 'Fourth'] as $i => $name) {
        $sequence = new verbb\abandonedcart\models\Sequence(['name' => $name, 'handle' => strtolower($name)]);
        expect($sequences->saveSequence($sequence))->toBeTrue();

        for ($position = 1; $position <= $i + 1; $position++) {
            expect(AbandonedCart::$plugin->getEmails()->saveEmail(new verbb\abandonedcart\models\Email(['sequenceId' => $sequence->id, 'position' => $position, 'delayMinutes' => 60 * $position, 'subject' => "{$name} {$position}"])))->toBeTrue();
        }
    }

    $shown = [];
    $four = count(reportStatements(function() use ($overview, &$shown) {
        $shown = $overview();
    }));
    $since = (new DateTime('tomorrow'))->sub(new DateInterval('P30D'));

    foreach ($shown as $item) {
        $emails = $item['sequence']->getEmails();

        // The first step is the cart being abandoned, and each email follows in order.
        expect(array_column(array_slice($item['emails'], 1), 'subject'))->toBe(array_map(fn($email) => $email->subject, $emails))
            ->and($item['emailStats'])->toEqual(AbandonedCart::$plugin->getReports()->getEmailStats($emails, $since));
    }

    expect(count($shown))->toBeGreaterThanOrEqual(4)
        ->and($four)->toBe($one)
        ->and(array_sum(array_map(fn($item) => array_sum(array_column($item['emailStats'], 'sent')), $shown)))->toBe(1);
});
