<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\console\controllers\RecoveriesController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\queue\jobs\ProcessRecoveries;
use verbb\abandonedcart\services\Recoveries;
use verbb\abandonedcart\services\Runs;
use verbb\abandonedcart\services\State;

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;

use yii\console\ExitCode;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs `$callback` the way Craft does while Commerce is disabled: its classes still autoload, but its plugin instance
 * isn't loaded, so `Commerce::getInstance()` is null.
 */
function whileCommerceDisabled(callable $callback): mixed
{
    $commerce = Commerce::getInstance();
    Commerce::setInstance(null);

    try {
        return $callback();
    } finally {
        Commerce::setInstance($commerce);
    }
}

/**
 * Enrols the idle cart, which sends its first email, then makes every later email due now.
 */
function enrolWithDueEmails(Order $order): int
{
    AbandonedCart::$plugin->getRecoveries()->run();

    $recoveryId = (int)(new Query())->select(['id'])->from([Table::RECOVERIES])->where(['orderId' => $order->id])->scalar();
    Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recoveryId, 'status' => Attempt::STATUS_SCHEDULED], [], false);

    return $recoveryId;
}

function attemptRows(int $recoveryId): array
{
    return (new Query())
        ->select(['position', 'status', 'leaseExpiresAt', 'failureReason'])
        ->from([Table::ATTEMPTS])
        ->where(['recoveryId' => $recoveryId])
        ->orderBy(['position' => SORT_ASC])
        ->all();
}

function scheduledRunJobs(): int
{
    return (int)(new Query())->from([CraftTable::QUEUE])->where(['description' => 'Sending abandoned cart emails'])->count();
}

it('skips every kind of run while Commerce is disabled, leaving due emails scheduled until it’s back', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveryId = enrolWithDueEmails($this->createCart('commerce.disabled@example.test', idleMinutes: 90));
    $before = attemptRows($recoveryId);
    $due = count(array_filter($before, fn(array $row) => $row['status'] === Attempt::STATUS_SCHEDULED));
    $runs = (int)(new Query())->from([Table::RUNS])->count();
    $mail = $this->sentMailCount();

    expect($due)->toBeGreaterThan(0);

    $summaries = whileCommerceDisabled(function() {
        $summaries = [];

        foreach ([Runs::TRIGGER_CONSOLE, Runs::TRIGGER_QUEUE, Runs::TRIGGER_RUN_NOW, Runs::TRIGGER_LEGACY_URL] as $trigger) {
            $summaries[$trigger] = AbandonedCart::$plugin->getRecoveries()->run(null, $trigger);
        }

        // The queued job finishes quietly rather than failing.
        $id = Craft::$app->getQueue()->push(new ProcessRecoveries());
        Craft::$app->getQueue()->executeJob($id);
        $summaries['job'] = (new Query())->from([CraftTable::QUEUE])->where(['id' => $id])->exists();

        return $summaries;
    });

    // Nothing was claimed, so nothing can later be marked failed as an interrupted send.
    expect($summaries)->toBe([
        Runs::TRIGGER_CONSOLE => ['commerceUnavailable' => true],
        Runs::TRIGGER_QUEUE => ['commerceUnavailable' => true],
        Runs::TRIGGER_RUN_NOW => ['commerceUnavailable' => true],
        Runs::TRIGGER_LEGACY_URL => ['commerceUnavailable' => true],
        'job' => false,
    ])
        ->and(attemptRows($recoveryId))->toBe($before)
        ->and((int)(new Query())->from([Table::RUNS])->count())->toBe($runs)
        ->and($this->sentMailCount())->toBe($mail);

    // Once Commerce is back, the next run sends them.
    $summary = AbandonedCart::$plugin->getRecoveries()->run();
    $statuses = array_column(attemptRows($recoveryId), 'status');

    expect($summary['sent'])->toBeGreaterThanOrEqual($due)
        ->and(array_unique($statuses))->toBe([Attempt::STATUS_SENT]);
});

it('says the run was skipped from the command line while Commerce is disabled', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveryId = enrolWithDueEmails($this->createCart('commerce.disabled@example.test', idleMinutes: 90));
    $before = attemptRows($recoveryId);

    $controller = new class('recoveries', AbandonedCart::$plugin) extends RecoveriesController {
        public string $out = '';

        public function stdout($string)
        {
            $this->out .= $string;

            return strlen($string);
        }

        public function stderr($string)
        {
            $this->out .= $string;

            return strlen($string);
        }
    };

    $exitCode = whileCommerceDisabled(fn() => $controller->actionRun());

    expect($exitCode)->toBe(ExitCode::OK)
        ->and($controller->out)->toBe('Commerce isn’t enabled, so the run was skipped.' . PHP_EOL)
        ->and(attemptRows($recoveryId))->toBe($before);
});

it('doesn’t queue a run from web requests while Commerce is disabled', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $before = scheduledRunJobs();

    // The last run was longer ago than the fallback waits, so a request would normally queue one.
    Db::delete(Table::STATE);
    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-' . (Recoveries::AUTO_RUN_INTERVAL_SECONDS + 1) . ' seconds'))->format(DATE_ATOM));

    whileCommerceDisabled(fn() => $recoveries->queueRunIfDue());

    expect(scheduledRunJobs())->toBe($before);

    $recoveries->queueRunIfDue();

    expect(scheduledRunJobs())->toBe($before + 1);
});

/**
 * Runs `$callback` as if a plugin's files had been updated and `craft up` hadn't run yet, by giving them a newer schema
 * version than the one Craft has stored.
 */
function whileUpdatePending(string $handle, callable $callback): mixed
{
    $plugin = Craft::$app->getPlugins()->getPlugin($handle);
    $schemaVersion = $plugin->schemaVersion;
    $plugin->schemaVersion = $schemaVersion . '.1';

    try {
        return $callback();
    } finally {
        $plugin->schemaVersion = $schemaVersion;
    }
}

it('skips runs from cron and the queue while a plugin has pending migrations, leaving due emails scheduled until they’re applied', function(string $handle) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveryId = enrolWithDueEmails($this->createCart('update.pending@example.test', idleMinutes: 90));
    $before = attemptRows($recoveryId);
    $due = count(array_filter($before, fn(array $row) => $row['status'] === Attempt::STATUS_SCHEDULED));
    $runs = (int)(new Query())->from([Table::RUNS])->count();
    $mail = $this->sentMailCount();

    expect($due)->toBeGreaterThan(0);

    $controller = new class('recoveries', AbandonedCart::$plugin) extends RecoveriesController {
        public string $err = '';

        public function stderr($string)
        {
            $this->err .= $string;

            return strlen($string);
        }
    };

    [$exitCode, $jobLeft] = whileUpdatePending($handle, function() use ($controller) {
        $exitCode = $controller->actionRun();

        // The queued job finishes quietly rather than failing.
        $id = Craft::$app->getQueue()->push(new ProcessRecoveries());
        Craft::$app->getQueue()->executeJob($id);

        return [$exitCode, (new Query())->from([CraftTable::QUEUE])->where(['id' => $id])->exists()];
    });

    // Nothing was claimed, so nothing can later be marked failed as an interrupted send.
    expect($exitCode)->toBe(ExitCode::OK)
        ->and($controller->err)->toBe('Craft has pending migrations, so the run was skipped. Runs start again after `php craft up`.' . PHP_EOL)
        ->and($jobLeft)->toBeFalse()
        ->and(attemptRows($recoveryId))->toBe($before)
        ->and((int)(new Query())->from([Table::RUNS])->count())->toBe($runs)
        ->and($this->sentMailCount())->toBe($mail);

    // Once they're applied, the next run sends them.
    $summary = AbandonedCart::$plugin->getRecoveries()->run();

    expect($summary['sent'])->toBeGreaterThanOrEqual($due)
        ->and(array_unique(array_column(attemptRows($recoveryId), 'status')))->toBe([Attempt::STATUS_SENT]);
})->with([
    'Abandoned Cart' => 'abandoned-cart',
    // An email is claimed before its cart is loaded, so it can be lost to a column Commerce hasn't added yet too.
    'Commerce' => 'commerce',
]);

it('doesn’t queue a run from web requests while a plugin has pending migrations', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $before = scheduledRunJobs();

    // The last run was long enough ago that a request would normally queue one.
    Db::delete(Table::STATE);
    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-1 day'))->format(DATE_ATOM));

    whileUpdatePending('abandoned-cart', fn() => $recoveries->queueRunIfDue());

    expect(scheduledRunJobs())->toBe($before);

    $recoveries->queueRunIfDue();

    expect(scheduledRunJobs())->toBe($before + 1);
});

it('still runs after going back to older plugin files, which Craft doesn’t count as an update', function() {
    $plugin = AbandonedCart::$plugin;
    $schemaVersion = $plugin->schemaVersion;
    $this->turnOn($plugin->getSequences()->getFallbackSequence());
    $this->createCart('older.files@example.test', idleMinutes: 90);
    $plugin->schemaVersion = '5.0.0';

    try {
        $summary = $plugin->getRecoveries()->run();
    } finally {
        $plugin->schemaVersion = $schemaVersion;
    }

    expect($summary)->toMatchArray(['enrolled' => 1, 'sent' => 1]);
});
