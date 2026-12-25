<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

use craft\db\Query;
use craft\helpers\Db;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

// Stored dates are UTC, so parse them as UTC and compare elapsed seconds.
function dstUtc(string $value): DateTime
{
    return new DateTime($value, new DateTimeZone('UTC'));
}

function dstDue(int $attemptId): string
{
    return (string)(new Query())->select(['dueAt'])->from(['{{%abandonedcart_attempts}}'])->where(['id' => $attemptId])->scalar();
}

function dstRecovery(string $email): Recovery
{
    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
}

/**
 * The next daylight saving change in Los Angeles at least three days away, in UTC, so the tests keep crossing one
 * whatever the date they run.
 */
function dstNextChange(): DateTime
{
    $from = (new DateTime('now', new DateTimeZone('UTC')))->modify('+3 days')->getTimestamp();
    $transitions = (new DateTimeZone('America/Los_Angeles'))->getTransitions($from, $from + 400 * 86400);

    return (new DateTime('now', new DateTimeZone('UTC')))->setTimestamp($transitions[1]['ts']);
}

function dstInZone(string $zone, callable $callback): mixed
{
    $app = Craft::$app;
    $original = $app->getTimeZone();
    $app->setTimeZone($zone);

    try {
        return $callback();
    } finally {
        $app->setTimeZone($original);
    }
}

it('moves remaining emails by exactly the cart-change gap during a run', function(string $zone) {
    dstInZone($zone, function() use ($zone) {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $email = 'dst.reschedule.' . md5($zone) . '@example.test';
        $order = $this->createCart($email, idleMinutes: 90);
        AbandonedCart::$plugin->getRecoveries()->run();
        $recovery = dstRecovery($email);
        $scheduled = array_values(array_filter($recovery->getAttempts(), fn(Attempt $a) => $a->status === Attempt::STATUS_SCHEDULED));

        expect(count($scheduled))->toBeGreaterThanOrEqual(1);

        // Abandoned 3 hours ago, the customer changed the cart 1 hour ago: a 2-hour gap.
        $abandonedAt = (new DateTime('now', new DateTimeZone('UTC')))->modify('-3 hours');
        Db::update('{{%abandonedcart_recoveries}}', [
            'abandonedAt' => $abandonedAt->format('Y-m-d H:i:s'),
            'expiresAt' => dstNextChange()->modify('+30 days')->format('Y-m-d H:i:s'),
        ], ['id' => $recovery->id], [], false);
        $this->backdateCart($order, 60);

        // The next email is due half an hour before Los Angeles's next clock change, so moving it crosses the change.
        Db::update('{{%abandonedcart_attempts}}', ['dueAt' => dstNextChange()->modify('-30 minutes')->format('Y-m-d H:i:s')], ['id' => $scheduled[0]->id], [], false);
        $before = dstDue($scheduled[0]->id);
        $dateUpdated = (string)(new Query())->select(['dateUpdated'])->from(['{{%elements}}'])->where(['id' => $order->id])->scalar();
        $storedAbandonedAt = (string)(new Query())->select(['abandonedAt'])->from(['{{%abandonedcart_recoveries}}'])->where(['id' => $recovery->id])->scalar();
        $gap = dstUtc($dateUpdated)->getTimestamp() - dstUtc($storedAbandonedAt)->getTimestamp();

        // The run's discovery reschedules the changed cart.
        AbandonedCart::$plugin->getRecoveries()->run();

        $after = dstDue($scheduled[0]->id);
        $moved = dstUtc($after)->getTimestamp() - dstUtc($before)->getTimestamp();

        expect(dstRecovery($email)->status)->toBe(Recovery::STATUS_ACTIVE)
            ->and($moved)->toBe($gap);
    });
})->with(['UTC', 'America/Los_Angeles']);

it('moves later emails earlier by exactly the Send Now gap', function(string $zone) {
    dstInZone($zone, function() use ($zone) {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $email = 'dst.sendnow.' . md5($zone) . '@example.test';
        $this->createCart($email, idleMinutes: 90);
        AbandonedCart::$plugin->getRecoveries()->run();
        $recovery = dstRecovery($email);
        $scheduled = array_values(array_filter($recovery->getAttempts(), fn(Attempt $a) => $a->status === Attempt::STATUS_SCHEDULED));

        expect(count($scheduled))->toBeGreaterThanOrEqual(2);

        // The email Send Now sends is due in exactly one day, and the one after it an hour after Los Angeles's next
        // clock change, so moving it back one day crosses the change.
        $offeredDue = (new DateTime('now', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        Db::update('{{%abandonedcart_recoveries}}', ['expiresAt' => dstNextChange()->modify('+30 days')->format('Y-m-d H:i:s')], ['id' => $recovery->id], [], false);
        Db::update('{{%abandonedcart_attempts}}', ['dueAt' => $offeredDue], ['id' => $scheduled[0]->id], [], false);
        Db::update('{{%abandonedcart_attempts}}', ['dueAt' => dstNextChange()->modify('+1 hour')->format('Y-m-d H:i:s')], ['id' => $scheduled[1]->id], [], false);
        $laterBefore = dstDue($scheduled[1]->id);

        $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);
        $offered = AbandonedCart::$plugin->getAttempts()->getNextScheduledAttempt($recovery);

        expect($offered->id)->toBe($scheduled[0]->id)
            ->and(AbandonedCart::$plugin->getAttempts()->sendNow($recovery, $offered))->toBe('sent');

        $sentAt = (string)(new Query())->select(['sentAt'])->from(['{{%abandonedcart_attempts}}'])->where(['id' => $offered->id])->scalar();
        $earlyBy = dstUtc($offeredDue)->getTimestamp() - dstUtc($sentAt)->getTimestamp();
        $laterAfter = dstDue($scheduled[1]->id);
        $moved = dstUtc($laterBefore)->getTimestamp() - dstUtc($laterAfter)->getTimestamp();

        expect(abs($moved - $earlyBy))->toBeLessThanOrEqual(2);
    });
})->with(['UTC', 'America/Los_Angeles']);
