<?php

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\m261204_000000_attempt_sent_indexes;

use craft\helpers\Db;

// Drops and re-adds indexes, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * The Overview's Emails Sent count matches `status` and bounds `sentAt`; each email's Sent figure (once per sequence on
 * the Overview, and on the sequence page) also matches `emailId`. Without an index that ends in `sentAt`, both read
 * every email sent in the kept history to count the chosen window.
 */
function sentDateIndexes(): array
{
    return [['status', 'sentAt'], ['emailId', 'status', 'sentAt']];
}

function sentDateIndexCounts(): array
{
    $indexes = Craft::$app->getDb()->getSchema()->findIndexes(Table::ATTEMPTS);
    $counts = [];

    foreach (sentDateIndexes() as $columns) {
        $counts[implode(',', $columns)] = count(array_filter($indexes, static fn(array $index): bool => $index['columns'] === $columns));
    }

    return $counts;
}

it('indexes attempts by status and email, then sent date, for the Overview and email reports', function() {
    expect(sentDateIndexCounts())->toBe(['status,sentAt' => 1, 'emailId,status,sentAt' => 1]);
});

it('adds the sent date indexes to an existing install once', function() {
    $db = Craft::$app->getDb();

    // Put the table back the way earlier 5.0 releases left it.
    foreach (sentDateIndexes() as $columns) {
        if ($index = Db::findIndex(Table::ATTEMPTS, $columns)) {
            $db->createCommand()->dropIndex($index, Table::ATTEMPTS)->execute();
        }
    }

    expect(sentDateIndexCounts())->toBe(['status,sentAt' => 0, 'emailId,status,sentAt' => 0]);

    // Twice, to show that an index already there isn't added again.
    foreach ([1, 2] as $run) {
        expect((new m261204_000000_attempt_sent_indexes(['compact' => true]))->safeUp())->toBeTrue();
    }

    expect(sentDateIndexCounts())->toBe(['status,sentAt' => 1, 'emailId,status,sentAt' => 1]);
});
