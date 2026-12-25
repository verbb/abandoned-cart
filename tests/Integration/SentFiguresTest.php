<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;

use craft\helpers\Db;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * A recovery for a cart left at `$abandonedAt`, with an attempt for each `[email ID, status, sent date]`.
 */
function recoveryWithAttempts(DateTime $abandonedAt, array $attempts = []): void
{
    static $count = 0;

    $db = Craft::$app->getDb();
    $db->createCommand()->insert(Table::CUSTOMERS, ['email' => 'sent.figures' . ++$count . '@example.test', 'status' => 'active'])->execute();
    $db->createCommand()->insert(Table::RECOVERIES, [
        'customerId' => (int)$db->getLastInsertID(),
        'status' => 'ended',
        'cartTotal' => 40,
        'currency' => 'USD',
        'attributionWindowMinutes' => 60,
        'abandonedAt' => Db::prepareDateForDb($abandonedAt),
        'expiresAt' => Db::prepareDateForDb($abandonedAt),
    ])->execute();
    $recoveryId = (int)$db->getLastInsertID();

    foreach ($attempts as $index => [$emailId, $status, $sentAt]) {
        $db->createCommand()->insert(Table::ATTEMPTS, [
            'recoveryId' => $recoveryId,
            'emailId' => $emailId,
            'position' => $index + 1,
            'status' => $status,
            'dueAt' => Db::prepareDateForDb($abandonedAt),
            'sentAt' => $sentAt ? Db::prepareDateForDb($sentAt) : null,
        ])->execute();
    }
}

it('counts each cart of the period once as emailed, and only when an email was sent', function() {
    $end = new DateTime('2026-06-01 00:00:00');
    $start = new DateTime('2026-05-01 00:00:00');
    $inside = new DateTime('2026-05-10 09:00:00');
    $sent = Attempt::STATUS_SENT;
    $emailId = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails()[0]->id;

    // Emailed: two sent emails, one sent after a failed one, one whose email has since been deleted, a cart left as the
    // period starts, and a cart left in its last second and emailed after it.
    recoveryWithAttempts($inside, [[$emailId, $sent, $inside], [$emailId, $sent, $inside]]);
    recoveryWithAttempts($inside, [[$emailId, Attempt::STATUS_FAILED, null], [$emailId, $sent, $inside]]);
    recoveryWithAttempts($inside, [[null, $sent, $inside]]);
    recoveryWithAttempts($start, [[$emailId, $sent, $start]]);
    recoveryWithAttempts(new DateTime('2026-05-31 23:59:59'), [[$emailId, $sent, new DateTime('2026-06-02 00:00:00')]]);

    // Not emailed: no attempts, and one of every other status.
    recoveryWithAttempts($inside);

    foreach (array_diff(array_keys(Attempt::statusLabels()), [$sent]) as $status) {
        recoveryWithAttempts($inside, [[$emailId, $status, null]]);
    }

    // Emailed, but left before the period starts or as it ends.
    recoveryWithAttempts(new DateTime('2026-04-30 23:59:59'), [[$emailId, $sent, $inside]]);
    recoveryWithAttempts($end, [[$emailId, $sent, $end]]);

    $summary = AbandonedCart::$plugin->getReports()->getSummary($start, $end);

    expect($summary['entered'])->toBe(10)
        ->and($summary['emailed'])->toBe(5);
});

it('gives zero for a period with no carts, and for one with carts that weren’t emailed', function() {
    $reports = AbandonedCart::$plugin->getReports();
    $day = new DateTime('2026-05-10 09:00:00');
    recoveryWithAttempts($day);

    $empty = $reports->getSummary(new DateTime('2026-03-01 00:00:00'), new DateTime('2026-04-01 00:00:00'));
    $quiet = $reports->getSummary(new DateTime('2026-05-01 00:00:00'), new DateTime('2026-06-01 00:00:00'));

    expect($empty['entered'])->toBe(0)
        ->and($empty['emailed'])->toBe(0)
        ->and($empty['rate'])->toEqual(0)
        ->and($quiet['entered'])->toBe(1)
        ->and($quiet['emailed'])->toBe(0)
        ->and($quiet['rate'])->toEqual(0);
});

it('counts each email’s sends from the date given, leaving out every other status and email', function() {
    $since = new DateTime('2026-05-01 00:00:00');
    $before = new DateTime('2026-04-30 23:59:59');
    $after = new DateTime('2026-05-10 09:00:00');
    $sent = Attempt::STATUS_SENT;
    $emails = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails();
    [$first, $second, $third] = array_column($emails, 'id');

    // The date itself counts and the second before it doesn't, whenever the cart was left.
    recoveryWithAttempts($before, [[$first, $sent, $since], [$second, $sent, $after]]);
    recoveryWithAttempts($after, [[$first, $sent, $after], [null, $sent, $after]]);
    recoveryWithAttempts($before, [[$first, $sent, $before], [$third, $sent, $before]]);

    // The plugin only dates sent emails. These have a date so that only their status can leave them out.
    foreach (array_diff(array_keys(Attempt::statusLabels()), [$sent]) as $status) {
        recoveryWithAttempts($after, [[$first, $status, $after]]);
    }

    $reports = AbandonedCart::$plugin->getReports();
    $counts = static fn(array $stats): array => array_map(static fn(array $row): int => $row['sent'], $stats);

    expect($counts($reports->getEmailStats($emails, $since)))->toBe([$first => 2, $second => 1, $third => 0])
        ->and($counts($reports->getEmailStats([$emails[1]], $since)))->toBe([$second => 1])
        ->and($counts($reports->getEmailStats($emails, new DateTime('2026-06-01 00:00:00'))))->toBe([$first => 0, $second => 0, $third => 0])
        ->and($reports->getEmailStats([], $since))->toBe([]);
});
