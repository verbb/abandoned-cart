<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\models\Sequence;

// renderRecoveryPeriodSequencePage() and recoveryPeriodSequencesCheck() come from RecoveryPeriodWarningTest.php.
uses(verbb\abandonedcart\tests\Integration\TestCase::class);

const EMPTY_SEQUENCE_WARNING = 'While this sequence is on with no emails, it still takes the carts it matches, and those customers are sent nothing. Add an email, or switch the sequence off.';

function emptySequence(string $name, bool $enabled = true): Sequence
{
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = new Sequence(['name' => $name, 'enabled' => $enabled]);

    expect($sequences->saveSequence($sequence))->toBeTrue(implode(' ', $sequence->getFirstErrors()));

    return $sequences->getSequenceById($sequence->id);
}

it('warns on the sequence page and in System Status while a sequence with no emails is on', function() {
    $sequence = emptySequence('Blank One');
    $check = recoveryPeriodSequencesCheck();

    expect($sequence->getEmails())->toBe([])
        ->and(renderRecoveryPeriodSequencePage($sequence))->toContain(htmlspecialchars(EMPTY_SEQUENCE_WARNING, ENT_QUOTES))
        ->and($check['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
        ->and($check['issue'])->toBe('Blank One has no emails, so the carts it takes are sent nothing.')
        ->and($check['message'])->toEndWith(' ' . $check['issue']);

    emptySequence('Blank Two');

    expect(recoveryPeriodSequencesCheck()['issue'])->toContain('Blank One')
        ->toContain('Blank Two')
        ->toContain('have no emails, so the carts they take are sent nothing.');
});

it('doesn’t warn about a sequence that’s off, or one with an email', function() {
    $sequence = emptySequence('Being Built', false);

    expect(renderRecoveryPeriodSequencePage($sequence))->not->toContain('on with no emails')
        ->and(recoveryPeriodSequencesCheck()['status'])->toBe(SystemStatusController::STATUS_NOTICE);

    $default = recoveryPeriodSequence(null);

    expect(renderRecoveryPeriodSequencePage($default))->not->toContain('on with no emails')
        ->and(recoveryPeriodSequencesCheck())->toMatchArray(['status' => SystemStatusController::STATUS_READY, 'issue' => null]);
});

it('says both when one sequence has no emails and another has an email due too late', function() {
    emptySequence('Blank One');
    $late = recoveryPeriodSequence(4320);

    expect(recoveryPeriodSequencesCheck()['issue'])->toBe('Blank One has no emails, so the carts it takes are sent nothing. Some emails in ' . $late->name . ' are due when their recovery period ends or later, so they’re never sent.');
});
