<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SystemStatusController;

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
