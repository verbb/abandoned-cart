<?php

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\m261221_000000_uid_indexes;

use craft\helpers\Db;

// Drops and re-adds indexes, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * A recovery link finds its recovery by `uid`, and an unsubscribe link its customer. Without an index on `uid`, each
 * click reads the whole table.
 */
function uidIndexTables(): array
{
    return [Table::RECOVERIES, Table::CUSTOMERS];
}

function uidIndexCounts(): array
{
    $counts = [];

    foreach (uidIndexTables() as $table) {
        $indexes = Craft::$app->getDb()->getSchema()->findIndexes($table);
        $counts[$table] = count(array_filter($indexes, static fn(array $index): bool => $index['columns'] === ['uid']));
    }

    return $counts;
}

it('indexes recoveries and customers by uid for recovery and unsubscribe links', function() {
    expect(uidIndexCounts())->toBe([Table::RECOVERIES => 1, Table::CUSTOMERS => 1]);
});

it('adds the uid indexes to an existing install once', function() {
    $db = Craft::$app->getDb();

    // Put the tables back the way earlier 5.x releases left them.
    foreach (uidIndexTables() as $table) {
        if ($index = Db::findIndex($table, ['uid'])) {
            $db->createCommand()->dropIndex($index, $table)->execute();
        }
    }

    expect(uidIndexCounts())->toBe([Table::RECOVERIES => 0, Table::CUSTOMERS => 0]);

    // Twice, to show that an index already there isn't added again.
    foreach ([1, 2] as $run) {
        expect((new m261221_000000_uid_indexes(['compact' => true]))->safeUp())->toBeTrue();
    }

    expect(uidIndexCounts())->toBe([Table::RECOVERIES => 1, Table::CUSTOMERS => 1]);
});
