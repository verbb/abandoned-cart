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
