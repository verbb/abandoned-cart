<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;

// Project config keeps its own copy of what it has applied, so these tests clean up through the service instead of a
// rolled-back transaction, which would leave the two out of step.

function restoreDefaultTemplate(): void
{
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $default = $templates->getTemplateByHandle('default');
    $default->isDefault = true;
    $templates->saveTemplate($default);

    foreach ($templates->getAllTemplates() as $template) {
        if ($template->handle !== 'default') {
            $templates->deleteTemplate($template);
        }
    }
}

it('saves a template to project config and its table', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial', 'htmlTemplate' => '_emails/abandoned-cart/editorial']);

    try {
        expect($templates->saveTemplate($template))->toBeTrue()
            ->and($template->id)->not->toBeNull()
            ->and($templates->getTemplateByHandle('editorial')?->htmlTemplate)->toBe('_emails/abandoned-cart/editorial')
            ->and(Craft::$app->getProjectConfig()->get('abandoned-cart.emailTemplates.' . $template->uid . '.handle'))->toBe('editorial')
            ->and($templates->saveTemplate(new EmailTemplate(['name' => 'Copy', 'handle' => 'editorial'])))->toBeFalse();
    } finally {
        restoreDefaultTemplate();
    }
});

it('checks handles that differ only in case the way the database compares them', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();

    // MySQL's default collations treat `blackFriday` and `blackfriday` as the same handle, like its unique index does.
    // PostgreSQL compares them case-sensitively, as it does for Craft's own handles.
    $caseInsensitive = Craft::$app->getDb()->getIsMysql();

    $storedDefaults = fn() => (new \craft\db\Query())
        ->select(['handle'])
        ->from([\verbb\abandonedcart\db\Table::EMAIL_TEMPLATES])
        ->where(['isDefault' => true])
        ->column();

    try {
        $blackFriday = new EmailTemplate(['name' => 'Black Friday', 'handle' => 'blackFriday']);
        $winBack = new EmailTemplate(['name' => 'Win Back', 'handle' => 'winBack']);

        expect($templates->saveTemplate($blackFriday))->toBeTrue()
            ->and($templates->saveTemplate($winBack))->toBeTrue();

        // A template can always change the case of its own handle.
        $blackFriday = $templates->getTemplateByHandle('blackFriday');
        $blackFriday->handle = 'BlackFriday';

        expect($templates->saveTemplate($blackFriday))->toBeTrue();

        // A new template that's also the default, so a save that fails part way would show up as a lost default.
        $clash = new EmailTemplate(['name' => 'Blackfriday', 'handle' => 'blackfriday', 'isDefault' => true]);

        // An existing template renamed to the same handle in a different case.
        $renamed = $templates->getTemplateByHandle('winBack');
        $renamed->handle = 'BLACKFRIDAY';

        if ($caseInsensitive) {
            expect($templates->saveTemplate($clash))->toBeFalse()
                ->and($clash->getFirstError('handle'))->toBe('This handle is already in use.')
                ->and($templates->saveTemplate($renamed))->toBeFalse()
                ->and($renamed->getFirstError('handle'))->toBe('This handle is already in use.')
                ->and($storedDefaults())->toBe(['default'])
                ->and($templates->getDefaultTemplate()?->handle)->toBe('default')
                ->and(Craft::$app->getProjectConfig()->get('abandoned-cart.emailTemplates.' . $templates->getTemplateByHandle('default')->uid . '.isDefault'))->toBeTrue()
                ->and($templates->getTemplateByHandle('winBack'))->not->toBeNull();
        } else {
            expect($templates->saveTemplate($clash))->toBeTrue()
                ->and($templates->saveTemplate($renamed))->toBeTrue()
                ->and($storedDefaults())->toBe(['blackfriday'])
                ->and($templates->getTemplateByHandle('BLACKFRIDAY'))->not->toBeNull();
        }
    } finally {
        restoreDefaultTemplate();
    }
});

it('keeps exactly one default template', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $editorial = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial', 'isDefault' => true]);

    try {
        $templates->saveTemplate($editorial);
        $original = $templates->getTemplateByHandle('default');

        expect($templates->getDefaultTemplate()?->handle)->toBe('editorial')
            ->and($original->isDefault)->toBeFalse();

        // The default can only move to another template, never be switched off or deleted.
        $editorial = $templates->getTemplateByHandle('editorial');
        $editorial->isDefault = false;

        expect($templates->saveTemplate($editorial))->toBeFalse()
            ->and($templates->deleteTemplate($templates->getTemplateByHandle('editorial')))->toBeFalse()
            ->and(array_filter($templates->getAllTemplates(), fn(EmailTemplate $template) => $template->isDefault))->toHaveCount(1);
    } finally {
        restoreDefaultTemplate();
    }
});

it('falls back to the default template when an email’s template is deleted', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $editorial = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial']);
    $email = null;

    try {
        $templates->saveTemplate($editorial);
        $email = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails()[0];
        $email->emailTemplateId = $editorial->id;
        AbandonedCart::$plugin->getEmails()->saveEmail($email);

        expect(AbandonedCart::$plugin->getEmails()->getEmailById($email->id)->getEmailTemplate()?->handle)->toBe('editorial')
            ->and($templates->deleteTemplate($templates->getTemplateByHandle('editorial')))->toBeTrue();

        $reloaded = AbandonedCart::$plugin->getEmails()->getEmailById($email->id);

        expect($reloaded->emailTemplateId)->toBeNull()
            ->and($reloaded->getEmailTemplate()?->handle)->toBe('default');
    } finally {
        if ($email) {
            $email->emailTemplateId = null;
            AbandonedCart::$plugin->getEmails()->saveEmail($email);
        }

        restoreDefaultTemplate();
    }
});

it('saves an email that still names a deleted template with the default template', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $emails = AbandonedCart::$plugin->getEmails();
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $holiday = new EmailTemplate(['name' => 'Holiday', 'handle' => 'holiday']);
    $email = null;
    $subject = null;
    $added = null;

    try {
        $templates->saveTemplate($holiday);
        $email = $sequence->getEmails()[0];
        $subject = $email->subject;
        $email->emailTemplateId = $holiday->id;
        $emails->saveEmail($email);

        // A control panel page loaded before the deletion still posts the deleted template's ID.
        expect($templates->deleteTemplate($templates->getTemplateByHandle('holiday')))->toBeTrue();

        $email->subject = 'Changed subject';
        $added = new Email(['sequenceId' => $sequence->id, 'subject' => 'Added', 'emailTemplateId' => $holiday->id]);

        expect($emails->saveEmail($email))->toBeTrue()
            ->and($email->emailTemplateId)->toBeNull()
            ->and($emails->getEmailById($email->id)->subject)->toBe('Changed subject')
            ->and($emails->getEmailById($email->id)->emailTemplateId)->toBeNull()
            ->and($emails->saveEmail($added))->toBeTrue()
            ->and($emails->getEmailById($added->id)->emailTemplateId)->toBeNull()
            ->and($emails->getEmailById($added->id)->getEmailTemplate()?->handle)->toBe('default');
    } finally {
        if ($added?->id) {
            $emails->deleteEmail($added);
        }

        if ($email) {
            $email = $emails->getEmailById($email->id);
            $email->subject = $subject;
            $email->emailTemplateId = null;
            $emails->saveEmail($email);
        }

        restoreDefaultTemplate();
    }
});
