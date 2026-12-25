<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\services\Recoveries;
use verbb\abandonedcart\services\Runs;
use verbb\abandonedcart\services\State;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function addRun(string $trigger, string $ago, array $counts = []): void
{
    Db::insert(Table::RUNS, array_merge([
        'trigger' => $trigger,
        'startedAt' => Db::prepareDateForDb(new DateTime($ago)),
        'uid' => StringHelper::UUID(),
    ], $counts));
}

it('records each run with what started it, and the command line’s PHP for console runs', function() {
    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_CONSOLE);

    $row = (new Query())->from([Table::RUNS])->orderBy(['id' => SORT_DESC])->one();

    expect($row['trigger'])->toBe(Runs::TRIGGER_CONSOLE)
        ->and(AbandonedCart::$plugin->getState()->get(State::CLI_PHP_BINARY))->toBe(PHP_BINARY);
});

it('works out how scheduled runs are being started', function() {
    $runs = AbandonedCart::$plugin->getRuns();
    Db::delete(Table::RUNS);

    expect($runs->getSchedulerMode())->toBeNull();

    addRun(Runs::TRIGGER_CONSOLE, '-1 minute');
    expect($runs->getSchedulerMode())->toBe(Runs::MODE_CONSOLE);

    addRun(Runs::TRIGGER_CONSOLE, '-6 minutes');
    addRun(Runs::TRIGGER_CONSOLE, '-11 minutes');
    addRun(Runs::TRIGGER_RUN_NOW, '-30 seconds');
    expect($runs->getSchedulerMode())->toBe(Runs::MODE_CRON);

    addRun(Runs::TRIGGER_QUEUE, '-10 seconds');
    expect($runs->getSchedulerMode())->toBe(Runs::MODE_QUEUE);
});

it('summarises the last day in half-hour slots and keeps a week of runs', function() {
    $runs = AbandonedCart::$plugin->getRuns();
    Db::delete(Table::RUNS);
    addRun(Runs::TRIGGER_CONSOLE, '-2 minutes', ['sent' => 3]);
    addRun(Runs::TRIGGER_CONSOLE, '-4 minutes', ['sent' => 1, 'failed' => 1]);
    addRun(Runs::TRIGGER_CONSOLE, '-8 days');

    $day = $runs->getDay();
    $busy = array_values(array_filter($day, fn(array $slot) => $slot['runs'] > 0));

    expect($day)->toHaveCount(48)
        ->and(array_sum(array_column($day, 'runs')))->toBe(2)
        ->and(array_sum(array_column($busy, 'sent')))->toBe(4)
        ->and(array_sum(array_column($busy, 'failed')))->toBe(1);

    $runs->purge();

    expect((int)(new Query())->from([Table::RUNS])->count())->toBe(2);
});

function queuedRuns(): int
{
    return (int)(new Query())->from('{{%queue}}')->where(['description' => 'Sending abandoned cart emails'])->count();
}

/**
 * Stands in for Craft's mutex while another process, such as a long cron run, holds the run lock.
 */
function holdRunLock(): yii\mutex\Mutex
{
    $mutex = new class extends yii\mutex\Mutex {
        public array $timeouts = [];

        protected function acquireLock($name, $timeout = 0): bool
        {
            $this->timeouts[] = $timeout;

            return $name !== 'abandoned-cart:run';
        }

        protected function releaseLock($name): bool
        {
            return true;
        }
    };

    Craft::$app->set('mutex', $mutex);

    return $mutex;
}

/**
 * A site whose last run started longer ago than the fallback waits, so a run is due.
 */
function lastRunIsDue(): void
{
    Db::delete(Table::STATE);
    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-' . (Recoveries::AUTO_RUN_INTERVAL_SECONDS + 1) . ' seconds'))->format(DATE_ATOM));
}

it('doesn’t queue the fallback run while a cron run is working', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('during.cron@example.test', idleMinutes: 90);
    lastRunIsDue();
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $before = queuedRuns();

    // A site request finishes while the cron job's run is enrolling the cart.
    $request = fn() => $recoveries->queueRunIfDue();
    $recoveries->on(Recoveries::EVENT_AFTER_ENROLL, $request);

    try {
        $summary = $recoveries->run(null, Runs::TRIGGER_CONSOLE);
    } finally {
        $recoveries->off(Recoveries::EVENT_AFTER_ENROLL, $request);
    }

    expect($summary['enrolled'])->toBe(1)
        ->and(queuedRuns())->toBe($before);
});

it('doesn’t queue the fallback run while a long run holds the lock, and still queues one when nothing is running', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    lastRunIsDue();
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $mutex = Craft::$app->getMutex();
    $before = queuedRuns();
    $held = holdRunLock();

    // Only the first request probes the lock. Finding a run in progress holds off the next request for an interval.
    try {
        $recoveries->queueRunIfDue();
        $recoveries->queueRunIfDue();
    } finally {
        Craft::$app->set('mutex', $mutex);
    }

    expect(queuedRuns())->toBe($before)
        ->and($held->timeouts)->toBe([0]);

    // Sites without cron still get their run once nothing else is working.
    lastRunIsDue();
    $recoveries->queueRunIfDue();
    $recoveries->queueRunIfDue();

    expect(queuedRuns())->toBe($before + 1);
});

it('stops a queued run straight away when another run is working, rather than holding a queue worker', function() {
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $mutex = Craft::$app->getMutex();
    $held = holdRunLock();

    try {
        $queued = $recoveries->run(null, Runs::TRIGGER_QUEUE);
        $console = $recoveries->run(null, Runs::TRIGGER_CONSOLE);
    } finally {
        Craft::$app->set('mutex', $mutex);
    }

    expect($queued)->toBe(['locked' => true])
        ->and($console)->toBe(['locked' => true])
        ->and($held->timeouts)->toBe([0, 5]);
});

it('counts a long run from when it finished, so the next cron run isn’t beaten by a queued one', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('long.run@example.test', idleMinutes: 90);
    Db::delete(Table::STATE);
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $before = queuedRuns();

    // The run started longer before it finishes than the fallback waits.
    $longAgo = '-' . (Recoveries::AUTO_RUN_INTERVAL_SECONDS + 1) . ' seconds';
    $longRun = fn() => AbandonedCart::$plugin->getState()->set(State::LAST_RUN_ACTIVITY_AT, (new DateTime($longAgo))->format(DATE_ATOM));
    $recoveries->on(Recoveries::EVENT_AFTER_ENROLL, $longRun);

    try {
        $summary = $recoveries->run(new DateTime($longAgo), Runs::TRIGGER_CONSOLE);
    } finally {
        $recoveries->off(Recoveries::EVENT_AFTER_ENROLL, $longRun);
    }

    $recoveries->queueRunIfDue();

    expect($summary['enrolled'])->toBe(1)
        ->and(queuedRuns())->toBe($before);
});

it('leaves the run to the cron job when a request arrives just before it, and queues one within another minute without cron', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $before = queuedRuns();
    $lastRun = function(int $secondsAgo): void {
        Db::delete(Table::STATE);

        foreach ([State::LAST_RUN_AT, State::LAST_RUN_ACTIVITY_AT] as $name) {
            AbandonedCart::$plugin->getState()->set($name, (new DateTime("-$secondsAgo seconds"))->format(DATE_ATOM));
        }
    };

    // Cron launched its next run five seconds ago, and Craft is still starting on a slow server.
    $lastRun(305);
    $recoveries->queueRunIfDue();

    expect(queuedRuns())->toBe($before);

    // Emails on a site without cron depend on these requests, so they don't wait much longer than cron would take.
    $lastRun(361);
    $recoveries->queueRunIfDue();

    expect(queuedRuns())->toBe($before + 1);
});
