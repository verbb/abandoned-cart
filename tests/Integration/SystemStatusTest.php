<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\services\Runs;
use verbb\abandonedcart\services\State;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The System Status health check with the given label.
 */
function systemStatusCheck(string $label): array
{
    $checks = (new SystemStatusController('system-status', AbandonedCart::$plugin))->getChecks();
    $matches = array_values(array_filter($checks, static fn(array $check): bool => $check['label'] === $label));

    expect($matches)->toHaveCount(1);

    return $matches[0];
}

/**
 * Runs `$callback` with Craft's sender address set to `$fromEmail`, as project config from another environment does
 * when it points at an environment variable this one doesn't define.
 */
function withSenderAddress(string $fromEmail, callable $callback): mixed
{
    $projectConfig = Craft::$app->getProjectConfig();
    $original = $projectConfig->get('email.fromEmail');

    $projectConfig->muteEvents = true;
    $projectConfig->set('email.fromEmail', $fromEmail);

    try {
        return $callback();
    } finally {
        $projectConfig->set('email.fromEmail', $original);
        $projectConfig->muteEvents = false;
    }
}

it('flags Sending as a problem when Craft’s sender address resolves to nothing', function() {
    $sending = withSenderAddress('$AC_MISSING_FROM', fn() => systemStatusCheck('Sending'));

    expect($sending['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and($sending['message'])->toBe('Craft’s email settings have no valid sender address, so emails can’t go out.')
        ->and($sending['issue'])->toBe('Craft’s email settings have no valid sender address, so emails can’t go out.');
});

it('flags Sending as a problem when Craft’s sender address isn’t a valid address', function() {
    $sending = withSenderAddress('not-an-address', fn() => systemStatusCheck('Sending'));

    expect($sending['status'])->toBe(SystemStatusController::STATUS_PROBLEM);
});

it('keeps Sending ready with a valid sender, and needing attention while sending is paused', function() {
    $ready = withSenderAddress('shop@example.test', fn() => systemStatusCheck('Sending'));

    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;
    $paused = withSenderAddress('shop@example.test', fn() => systemStatusCheck('Sending'));

    expect($ready['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and($ready['message'])->toContain('(shop@example.test)')
        ->and($paused['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($paused['issue'])->toBe('All sending is paused.');
});

/**
 * Runs `$callback` with Craft's sender set to `$fromEmail` and `$fromName`, as project config from another environment
 * does when the name points at an environment variable this one doesn't define.
 */
function withSender(string $fromEmail, string $fromName, callable $callback): mixed
{
    $projectConfig = Craft::$app->getProjectConfig();
    $original = [$projectConfig->get('email.fromEmail'), $projectConfig->get('email.fromName')];
    $muted = $projectConfig->muteEvents;

    $projectConfig->muteEvents = true;
    $projectConfig->set('email.fromEmail', $fromEmail);
    $projectConfig->set('email.fromName', $fromName);

    try {
        return $callback();
    } finally {
        $projectConfig->set('email.fromEmail', $original[0]);
        $projectConfig->set('email.fromName', $original[1]);
        $projectConfig->muteEvents = $muted;
    }
}

/**
 * The Overview setup checklist's sending step.
 */
function overviewSendingStep(): array
{
    return (new ReflectionMethod(OverviewController::class, '_sendingCheck'))->invoke(new OverviewController('overview', AbandonedCart::$plugin));
}

it('flags Sending as a problem when Craft’s sender name resolves to nothing, even while sending is paused', function() {
    $sending = withSender('shop@example.test', '$AC_MISSING_NAME', fn() => systemStatusCheck('Sending'));

    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;
    $paused = withSender('shop@example.test', '$AC_MISSING_NAME', fn() => systemStatusCheck('Sending'));

    expect($sending['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and($sending['message'])->toBe('Craft’s email settings have no valid sender name, so emails can’t go out.')
        ->and($sending['issue'])->toBe('Craft’s email settings have no valid sender name, so emails can’t go out.')
        ->and($paused['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and($paused['issue'])->toBe('Craft’s email settings have no valid sender name, so emails can’t go out.');
});

it('leaves the Overview’s sending step unticked when Craft’s sender name resolves to nothing', function() {
    $step = withSender('shop@example.test', '$AC_MISSING_NAME', fn() => overviewSendingStep());

    expect($step['ok'])->toBeFalse()
        ->and($step['text'])->toBe('Craft’s email settings have no valid sender name, so emails can’t go out.');
});

it('shows the sender name and address on both screens when both are valid', function() {
    [$sending, $step] = withSender('shop@example.test', 'Example Shop', fn() => [systemStatusCheck('Sending'), overviewSendingStep()]);

    expect($sending['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and($sending['message'])->toBe('Emails go out through Craft’s mailer as **Example Shop** (shop@example.test).')
        ->and($step['ok'])->toBeTrue()
        ->and($step['text'])->toContain('**Example Shop** (shop@example.test)');
});

/**
 * A run history of `$trigger` runs that started `$ago`, newest first, with the newest as the last run. The last
 * scheduled run isn't stored, as on a site from before it was.
 */
function schedulerRunsAgo(string $trigger, array $ago): void
{
    Db::delete(Table::RUNS);

    foreach ($ago as $time) {
        Db::insert(Table::RUNS, ['trigger' => $trigger, 'startedAt' => Db::prepareDateForDb(new DateTime($time)), 'uid' => StringHelper::UUID()]);
    }

    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime($ago[0]))->format(DATE_ATOM));
    Db::delete(Table::STATE, ['name' => State::LAST_SCHEDULED_RUN_AT]);
}

function systemStatusScheduler(): array
{
    return (new SystemStatusController('system-status', AbandonedCart::$plugin))->getScheduler();
}

/**
 * The text of System Status's verdict banner, rendered from the real page as an admin. Tests run as a console request,
 * which can't render the full control panel layout, so the page renders inside a bare layout that only outputs it.
 */
function systemStatusBanner(): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'status-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $response = (new SystemStatusController('system-status', AbandonedCart::$plugin))->actionIndex();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $template = $response->getBehavior(TemplateResponseBehavior::NAME);
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}');
        $html = $view->renderTemplate($template->template, ['parentLayout' => $layout, 'currentUser' => $user] + $template->variables);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    expect(preg_match('#<div class="ac-status-banner[^"]*" role="status">(.*?)</div>\s*</div>#s', $html, $banner))->toBe(1);

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($banner[1]))));
}

it('keeps the scheduler Overdue after Run Now while the cron job has stopped', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    schedulerRunsAgo(Runs::TRIGGER_CONSOLE, ['-35 minutes', '-40 minutes', '-45 minutes']);

    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);
    $scheduler = systemStatusScheduler();

    expect($scheduler['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($scheduler['issue'])->toBe('The scheduler hasn’t run since 35 minutes ago, so no emails are going out.')
        ->and($scheduler['nextRun'])->toBeNull();

    // With the cron job stopped for over two hours, too.
    schedulerRunsAgo(Runs::TRIGGER_CONSOLE, ['-125 minutes', '-130 minutes', '-135 minutes']);
    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);

    expect(systemStatusScheduler()['status'])->toBe(SystemStatusController::STATUS_ATTENTION);
});

it('expects the next run from the last scheduled run, not from Run Now', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    schedulerRunsAgo(Runs::TRIGGER_CONSOLE, ['-10 minutes', '-15 minutes', '-20 minutes']);

    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);
    $scheduler = systemStatusScheduler();

    expect($scheduler['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and($scheduler['mode'])->toBe(Runs::MODE_CRON)
        ->and($scheduler['headline'])->toBe('Last ran 10 minutes ago')
        ->and($scheduler['nextRun']->getTimestamp())->toBeLessThanOrEqual((new DateTime('-5 minutes'))->getTimestamp())
        // The verdict above the card gives the same time as the card.
        ->and(systemStatusBanner())->toBe('Everything’s working Abandoned carts are being picked up and emailed. The last run was 10 minutes ago.');
});

it('remembers the last scheduled run once its run history is purged', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    Db::delete(Table::RUNS);
    Db::delete(Table::STATE, ['name' => State::LAST_SCHEDULED_RUN_AT]);

    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-40 minutes'), Runs::TRIGGER_CONSOLE);
    Db::delete(Table::RUNS);
    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);

    expect(systemStatusScheduler()['issue'])->toBe('The scheduler hasn’t run since 40 minutes ago, so no emails are going out.');
});

it('keeps the last run from before run history as the last scheduled run after Run Now', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    Db::delete(Table::RUNS);
    Db::delete(Table::STATE, ['name' => State::LAST_SCHEDULED_RUN_AT]);
    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-9 days'))->format(DATE_ATOM));

    // The cron job stopped nine days ago and its runs have been purged, then Run Now is used twice.
    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);
    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);
    $scheduler = systemStatusScheduler();

    expect($scheduler['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($scheduler['headline'])->toBe('Last ran 9 days ago')
        ->and($scheduler['issue'])->toBe('The scheduler hasn’t run since 9 days ago, so no emails are going out.');
});

it('says the scheduler hasn’t run when only Run Now has', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    Db::delete(Table::RUNS);
    Db::delete(Table::STATE, ['name' => State::LAST_SCHEDULED_RUN_AT]);

    AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_RUN_NOW);
    $scheduler = systemStatusScheduler();

    expect($scheduler['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($scheduler['issue'])->toBe('The scheduler hasn’t run yet, so no emails are going out.')
        ->and($scheduler['summary'])->not->toBeNull();
});

it('counts a last run with no run history as a scheduled run', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    Db::delete(Table::RUNS);
    Db::delete(Table::STATE, ['name' => State::LAST_SCHEDULED_RUN_AT]);
    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-2 minutes'))->format(DATE_ATOM));

    expect(systemStatusScheduler()['status'])->toBe(SystemStatusController::STATUS_READY);

    AbandonedCart::$plugin->getState()->set(State::LAST_RUN_AT, (new DateTime('-35 minutes'))->format(DATE_ATOM));

    expect(systemStatusScheduler()['status'])->toBe(SystemStatusController::STATUS_ATTENTION);
});
