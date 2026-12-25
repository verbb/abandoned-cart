<?php

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\m261221_010000_recovered_date_index;

use craft\helpers\Db;

// Drops and re-adds an index, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * The Overview's revenue chart matches recovered carts and bounds `recoveredAt`, and Recent Recoveries sorts them by
 * it. Without an index that ends in `recoveredAt`, both read every recovered cart in the kept history.
 */
function recoveredDateIndexCount(): int
{
    $indexes = Craft::$app->getDb()->getSchema()->findIndexes(Table::RECOVERIES);

    return count(array_filter($indexes, static fn(array $index): bool => $index['columns'] === ['status', 'recoveredAt']));
}

it('indexes recoveries by status, then recovered date, for the Overview', function() {
    expect(recoveredDateIndexCount())->toBe(1);
});

it('adds the recovered date index to an existing install once', function() {
    // Put the table back the way earlier 5.x releases left it.
    if ($index = Db::findIndex(Table::RECOVERIES, ['status', 'recoveredAt'])) {
        Craft::$app->getDb()->createCommand()->dropIndex($index, Table::RECOVERIES)->execute();
    }

    expect(recoveredDateIndexCount())->toBe(0);

    // Twice, to show that an index already there isn't added again.
    foreach ([1, 2] as $run) {
        expect((new m261221_010000_recovered_date_index(['compact' => true]))->safeUp())->toBeTrue();
    }

    expect(recoveredDateIndexCount())->toBe(1);
});
