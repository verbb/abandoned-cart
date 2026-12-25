<?php

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\m261222_000000_sequence_date_index;

use craft\helpers\Db;

// Drops and re-adds an index, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * The Carts list matches `sequenceId` and sorts by `abandonedAt` when a sequence is chosen. Without an index on both,
 * MySQL can read every newer recovery to find the first page of a sequence that stopped taking carts.
 */
function sequenceDateIndexCount(): int
{
    $indexes = Craft::$app->getDb()->getSchema()->findIndexes(Table::RECOVERIES);

    return count(array_filter($indexes, static fn(array $index): bool => $index['columns'] === ['sequenceId', 'abandonedAt']));
}

it('indexes recoveries by sequence, then abandoned date, for the Carts list', function() {
    expect(sequenceDateIndexCount())->toBe(1);
});

it('adds the sequence date index to an existing install once', function() {
    // Put the table back the way earlier 5.x releases left it.
    if ($index = Db::findIndex(Table::RECOVERIES, ['sequenceId', 'abandonedAt'])) {
        Craft::$app->getDb()->createCommand()->dropIndex($index, Table::RECOVERIES)->execute();
    }

    expect(sequenceDateIndexCount())->toBe(0);

    // Twice, to show that an index already there isn't added again.
    foreach ([1, 2] as $run) {
        expect((new m261222_000000_sequence_date_index(['compact' => true]))->safeUp())->toBeTrue();
    }

    expect(sequenceDateIndexCount())->toBe(1);
});
