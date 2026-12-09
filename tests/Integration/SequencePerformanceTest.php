<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;

use craft\db\Query;
use craft\helpers\Db;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

it('counts each email\'s recoveries in the period its cart was abandoned, as the sequence row does', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-30 days');
    $before = $this->createCart('abandoned.before@example.test', $this->createVariant(40), idleMinutes: 90);
    $inside = $this->createCart('abandoned.inside@example.test', $this->createVariant(25), idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($before);
    $this->completeOrder($inside);

    // The first cart was left two days ago and emailed an hour later, so its order today is still inside the
    // attribution window, but it was abandoned before a one-day period starts.
    $recoveryId = (new Query())->select(['id'])->from([Table::RECOVERIES])->where(['orderId' => $before->id])->scalar();
    Db::update(Table::RECOVERIES, ['abandonedAt' => Db::prepareDateForDb(new DateTime('-2 days'))], ['id' => $recoveryId], [], false);
    Db::update(Table::ATTEMPTS, ['sentAt' => Db::prepareDateForDb(new DateTime('-47 hours'))], ['recoveryId' => $recoveryId, 'status' => 'sent'], [], false);

    $reports = AbandonedCart::$plugin->getReports();
    $since = new DateTime('-1 day');
    $sequenceStats = $reports->getSequenceStats($since)[$sequence->id];
    $emailStats = $reports->getEmailStats($sequence->getEmails(), $since);

    expect($sequenceStats['recovered'])->toBe(1)
        ->and($sequenceStats['revenue'])->toEqual(25.0)
        ->and(array_sum(array_column($emailStats, 'recovered')))->toBe($sequenceStats['recovered'])
        ->and(array_sum(array_column($emailStats, 'revenue')))->toEqual($sequenceStats['revenue']);
});
