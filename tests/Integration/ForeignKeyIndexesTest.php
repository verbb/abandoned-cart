<?php

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\Install;
use verbb\abandonedcart\migrations\m261203_000000_foreign_key_indexes;

use craft\helpers\Db;

use craft\commerce\db\Table as CommerceTable;

// Drops and re-adds foreign keys and indexes, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * Foreign keys whose parent rows are deleted in bulk: Commerce purging carts, and the history purge or Delete Customer
 * removing attempts. Without an index, PostgreSQL scans the whole child table for every deleted parent row.
 */
function deletedParentKeys(): array
{
    return [
        [Table::RECOVERIES, 'recoveredOrderId', CommerceTable::ORDERS],
        [Table::VISITS, 'attemptId', Table::ATTEMPTS],
        [Table::ACTIVITIES, 'attemptId', Table::ATTEMPTS],
    ];
}

function singleColumnIndexCount(string $table, string $column): int
{
    $indexes = Craft::$app->getDb()->getSchema()->findIndexes($table);

    return count(array_filter($indexes, fn(array $index) => $index['columns'] === [$column]));
}

function indexCounts(): array
{
    $counts = [];

    foreach (deletedParentKeys() as [$table, $column]) {
        $counts["{$table}.{$column}"] = singleColumnIndexCount($table, $column);
    }

    return $counts;
}

it('indexes every foreign key column whose parent rows are deleted', function() {
    expect(indexCounts())->toBe([
        '{{%abandonedcart_recoveries}}.recoveredOrderId' => 1,
        '{{%abandonedcart_visits}}.attemptId' => 1,
        '{{%abandonedcart_activities}}.attemptId' => 1,
    ]);
});

it('adds the missing foreign key indexes to an existing install once', function() {
    $migration = new Install(['compact' => true]);

    // Put each key back the way earlier 5.0 releases left it: MySQL indexes a foreign key itself, PostgreSQL doesn't.
    foreach (deletedParentKeys() as [$table, $column, $parent]) {
        $migration->dropForeignKey(Db::findForeignKey($table, $column), $table);

        if ($index = Db::findIndex($table, [$column])) {
            $migration->dropIndex($index, $table);
        }

        $migration->addForeignKey(null, $table, [$column], $parent, ['id'], 'SET NULL', null);
    }

    // Twice, to show that an index already there isn't added again.
    foreach ([1, 2] as $run) {
        expect((new m261203_000000_foreign_key_indexes(['compact' => true]))->safeUp())->toBeTrue();
    }

    expect(indexCounts())->toBe([
        '{{%abandonedcart_recoveries}}.recoveredOrderId' => 1,
        '{{%abandonedcart_visits}}.attemptId' => 1,
        '{{%abandonedcart_activities}}.attemptId' => 1,
    ]);
});
