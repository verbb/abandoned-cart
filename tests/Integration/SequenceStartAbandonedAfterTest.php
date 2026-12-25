<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\migrations\m261224_000000_sequence_start_abandoned_after;
use verbb\abandonedcart\models\Sequence;

use craft\db\Query;
use craft\helpers\Db;

// Drops and re-adds a column, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

it('records the current Abandoned After of each sequence that’s on when an existing install updates', function() {
    $db = Craft::$app->getDb();
    $sequences = AbandonedCart::$plugin->getSequences();
    $settings = AbandonedCart::$plugin->getSettings();
    $migration = new m261224_000000_sequence_start_abandoned_after(['compact' => true]);
    $fallback = $sequences->getFallbackSequence();
    $override = new Sequence(['name' => 'Own Time', 'enabled' => true, 'abandonedAfterMinutes' => 180]);
    $off = new Sequence(['name' => 'Switched Off', 'abandonedAfterMinutes' => 30]);
    $changed = Db::prepareDateForDb(new DateTime('-1 day'));
    $recorded = fn(): array => array_map(fn(Sequence $sequence) => $sequences->getSequenceById($sequence->id)->enrollmentAbandonedAfterMinutes, [$fallback, $override, $off]);

    try {
        $settings->abandonedAfterMinutes = 90;
        $fallback->enabled = true;

        foreach ([$fallback, $override, $off] as $sequence) {
            expect($sequences->saveSequence($sequence))->toBeTrue();
        }

        Db::update(Table::SEQUENCES, ['dateUpdated' => $changed], [], [], false);

        // Put the table back the way earlier 5.x releases left it.
        $db->createCommand()->dropColumn(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes')->execute();
        expect($db->columnExists(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes'))->toBeFalse()
            ->and($migration->safeUp())->toBeTrue()
            ->and($recorded())->toBe([90, 180, null]);

        // Running it again after the times have changed keeps the first ones.
        $settings->abandonedAfterMinutes = 1440;
        Db::update(Table::SEQUENCES, ['abandonedAfterMinutes' => 2880], ['id' => $override->id], [], false);
        expect($migration->safeUp())->toBeTrue()
            ->and($recorded())->toBe([90, 180, null]);

        // An update that stopped after adding the column is finished by the next one.
        Db::update(Table::SEQUENCES, ['enrollmentAbandonedAfterMinutes' => null], ['id' => $override->id], [], false);
        expect($migration->safeUp())->toBeTrue()
            ->and($recorded())->toBe([90, 2880, null])
            // Last Changed on the sequence page stays as it was.
            ->and((new Query())->from(Table::SEQUENCES)->where(['not', ['dateUpdated' => $changed]])->count())->toEqual(0);
    } finally {
        $migration->safeUp();
        Db::delete(Table::SEQUENCES, ['isFallback' => false]);
        Db::update(Table::SEQUENCES, ['enabled' => false, 'enrollmentStartedAt' => null, 'enrollmentAbandonedAfterMinutes' => null]);
    }
});
