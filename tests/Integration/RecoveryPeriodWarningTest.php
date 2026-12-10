<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\models\Sequence;

use craft\elements\User;
use craft\helpers\App;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders a sequence's page as an admin. Craft's control panel chrome needs a session, which the console test app
 * doesn't have, so only the page's own blocks are rendered.
 */
function renderRecoveryPeriodSequencePage(Sequence $sequence, bool $asPosted = false): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'recovery-period-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->setHostInfo('https://shop.test');
    $request->setBaseUrl('');
    $request->setScriptUrl('/index.php');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalView = $app->get('view');

    // Made before the request becomes a control panel one, which would look up the user's preferred locale in a session.
    $app->getFormattingLocale();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);
    // A new view, so its Twig globals such as `currentUser` come from this request.
    $app->set('view', App::viewConfig());

    try {
        // As posted, the page shows this unsaved model, the way a failed save shows it again.
        $page = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id, $asPosted ? $sequence : null)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}{% block details %}{% endblock %}');

        return $view->renderTemplate($page->template, ['parentLayout' => $layout] + $page->variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->set('view', $originalView);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * The System Status Sequences check, and whether the page's verdict counts it as needing attention.
 */
function recoveryPeriodSequencesCheck(): array
{
    $checks = (new SystemStatusController('system-status', AbandonedCart::$plugin))->getChecks();
    $matches = array_values(array_filter($checks, static fn(array $check): bool => $check['label'] === 'Sequences'));

    expect($matches)->toHaveCount(1);

    return $matches[0];
}

/**
 * The default sequence (straight away, 1 day later, 2 days later, so email 3 is due 3 days after the cart is
 * abandoned), switched on with its Recovery Ends After overridden, or following the Recovery Default when null.
 */
function recoveryPeriodSequence(?int $recoveryWindowMinutes): Sequence
{
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $sequences->getFallbackSequence();
    $sequence->enabled = true;
    $sequence->recoveryWindowMinutes = $recoveryWindowMinutes;

    expect(array_map(static fn($email): int => $email->delayMinutes, $sequence->getEmails()))->toBe([0, 1440, 2880])
        ->and($sequences->saveSequence($sequence))->toBeTrue(implode(' ', $sequence->getFirstErrors()));

    return $sequences->getSequenceById($sequence->id);
}

it('warns on the sequence page and in System Status when an email is due as the recovery period ends', function() {
    // Email 3 is due 3 days after the cart is abandoned, the moment a 3-day recovery period ends, so it's never sent.
    $sequence = recoveryPeriodSequence(4320);
    $third = $sequence->getEmails()[2];
    $page = renderRecoveryPeriodSequencePage($sequence);
    $check = recoveryPeriodSequencesCheck();

    expect($page)->toContain(htmlspecialchars('Email 3, “' . $third->subject . '”, will never be sent. It’s due 3 days after the cart is abandoned, but this sequence’s recovery period ends after 3 days. Shorten the delays, or make Recovery Ends After longer than 3 days.', ENT_QUOTES))
        ->and($page)->not->toContain('Email 2, “')
        ->and($check['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($check['message'])->toContain('Some emails in ' . $sequence->name . ' are due when their recovery period ends or later, so they’re never sent.')
        ->and($check['issue'])->toBe('Some emails in ' . $sequence->name . ' are due when their recovery period ends or later, so they’re never sent.');
});

it('names every email due after the recovery period ends, using the Recovery Default when there’s no override', function() {
    // A 2-day Recovery Default ends the period before email 3 (3 days), and after email 2 (1 day).
    AbandonedCart::$plugin->getSettings()->recoveryWindowMinutes = 2880;

    $sequence = recoveryPeriodSequence(null);
    [, $second, $third] = $sequence->getEmails();
    $page = renderRecoveryPeriodSequencePage($sequence);

    // The advice names the email's own due time, which is what Recovery Ends After has to exceed.
    expect($sequence->recoveryWindowMinutes)->toBeNull()
        ->and($page)->toContain(htmlspecialchars('Email 3, “' . $third->subject . '”, will never be sent. It’s due 3 days after the cart is abandoned, but this sequence’s recovery period ends after 2 days. Shorten the delays, or make Recovery Ends After longer than 3 days.', ENT_QUOTES))
        ->and($page)->not->toContain('Email 2, “')
        ->and(recoveryPeriodSequencesCheck()['status'])->toBe(SystemStatusController::STATUS_ATTENTION);

    // With a 1-day override, email 2 (1 day) is due as the period ends too, and each email's advice names its own due time.
    $sequence->recoveryWindowMinutes = 1440;
    expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();

    expect(renderRecoveryPeriodSequencePage($sequence))
        ->toContain(htmlspecialchars('Email 2, “' . $second->subject . '”, will never be sent. It’s due 1 day after the cart is abandoned, but this sequence’s recovery period ends after 1 day. Shorten the delays, or make Recovery Ends After longer than 1 day.', ENT_QUOTES))
        ->toContain(htmlspecialchars('Email 3, “' . $third->subject . '”, will never be sent. It’s due 3 days after the cart is abandoned, but this sequence’s recovery period ends after 1 day. Shorten the delays, or make Recovery Ends After longer than 3 days.', ENT_QUOTES));
});

it('doesn’t warn when every email is due before the recovery period ends, or in System Status while the sequence is off', function() {
    // One minute more than the sequence's 3 days.
    $sequence = recoveryPeriodSequence(4321);

    expect(renderRecoveryPeriodSequencePage($sequence))->not->toContain('will never be sent')
        ->and(recoveryPeriodSequencesCheck()['status'])->toBe(SystemStatusController::STATUS_READY);

    // A sequence that's off sends nothing, so only its own page warns.
    $sequence->recoveryWindowMinutes = 4320;
    $sequence->enabled = false;
    expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();

    expect(renderRecoveryPeriodSequencePage($sequence))->toContain('will never be sent')
        ->and(recoveryPeriodSequencesCheck()['status'])->not->toBe(SystemStatusController::STATUS_ATTENTION);
});

it('doesn’t warn while the Recovery Ends After being shown isn’t a valid period', function() {
    $sequence = recoveryPeriodSequence(4320);

    // A failed save shows the posted 0 again with its field error, which would otherwise flag every email.
    $sequence->recoveryWindowMinutes = 0;

    expect($sequence->validate())->toBeFalse()
        ->and($sequence->hasErrors('recoveryWindowMinutes'))->toBeTrue()
        ->and(renderRecoveryPeriodSequencePage($sequence, true))->not->toContain('will never be sent');

    // A Return Page error fails the save before the posted 0 is validated, so the period has no error of its own.
    $sequence->clearErrors();
    $sequence->addError('returnUrl', 'Only admins can use environment variables here.');

    expect($sequence->hasErrors('recoveryWindowMinutes'))->toBeFalse()
        ->and(renderRecoveryPeriodSequencePage($sequence, true))->not->toContain('will never be sent');
});

it('warns about every email when a config file sets the Recovery Default to 0', function() {
    // A config file value isn't validated, so a 0 ends each recovery as soon as it starts and no email is ever sent.
    AbandonedCart::$plugin->getSettings()->recoveryWindowMinutes = 0;

    $sequence = recoveryPeriodSequence(null);
    [$first, $second, $third] = $sequence->getEmails();
    $check = recoveryPeriodSequencesCheck();

    // "Straight away" doesn't read as a length, so a 0 is given in minutes.
    expect(renderRecoveryPeriodSequencePage($sequence))
        ->toContain(htmlspecialchars('Email 1, “' . $first->subject . '”, will never be sent. It’s due 0 minutes after the cart is abandoned, but this sequence’s recovery period ends after 0 minutes. Shorten the delays, or make Recovery Ends After longer than 0 minutes.', ENT_QUOTES))
        ->toContain(htmlspecialchars('Email 2, “' . $second->subject . '”, will never be sent. It’s due 1 day after the cart is abandoned, but this sequence’s recovery period ends after 0 minutes. Shorten the delays, or make Recovery Ends After longer than 1 day.', ENT_QUOTES))
        ->toContain(htmlspecialchars('Email 3, “' . $third->subject . '”, will never be sent. It’s due 3 days after the cart is abandoned, but this sequence’s recovery period ends after 0 minutes. Shorten the delays, or make Recovery Ends After longer than 3 days.', ENT_QUOTES))
        ->and($check['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($check['issue'])->toBe('Some emails in ' . $sequence->name . ' are due when their recovery period ends or later, so they’re never sent.');
});
