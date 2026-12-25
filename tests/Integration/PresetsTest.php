<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\PresetsController;
use verbb\abandonedcart\events\RegisterAudiencesEvent;
use verbb\abandonedcart\events\RegisterPresetsEvent;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Preset;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Audiences;
use verbb\abandonedcart\services\Presets;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

it('offers the four built-in presets in order', function() {
    $handles = array_map(fn(Preset $preset) => $preset->handle, (new Presets())->getAllPresets());

    expect($handles)->toBe(['threeReminders', 'remindersThenDiscount', 'highValueCarts', 'singleReminder']);
});

it('lets a module add presets, remove built-in ones, and ignores invalid ones', function() {
    $presets = new Presets();
    $presets->on(Presets::EVENT_REGISTER_PRESETS, function(RegisterPresetsEvent $event) {
        $event->presets = array_values(array_filter($event->presets, fn(Preset $preset) => $preset->handle !== 'singleReminder'));
        $event->presets[] = ['handle' => 'vipWinBack', 'name' => 'VIP Win-Back', 'audienceType' => Sequence::AUDIENCE_RETURNING, 'emails' => [['subject' => 'Your cart is saved']]];
        $event->presets[] = ['handle' => 'broken', 'name' => 'Broken', 'audienceType' => 'nonsense'];
    });

    $handles = array_map(fn(Preset $preset) => $preset->handle, $presets->getAllPresets());

    expect($handles)->toBe(['threeReminders', 'remindersThenDiscount', 'highValueCarts', 'vipWinBack']);
});

it('accepts presets for audiences a module registers', function() {
    $audiences = new Audiences();
    $audiences->on(Audiences::EVENT_REGISTER_AUDIENCES, function(RegisterAudiencesEvent $event) {
        $event->audiences['wholesale'] = ['label' => 'Wholesale Customers', 'description' => 'Trade accounts'];
    });
    $original = AbandonedCart::$plugin->getAudiences();
    AbandonedCart::$plugin->set('audiences', $audiences);

    try {
        $presets = new Presets();
        $presets->on(Presets::EVENT_REGISTER_PRESETS, function(RegisterPresetsEvent $event) {
            $event->presets[] = ['handle' => 'tradeFollowUp', 'name' => 'Trade Follow-Up', 'audienceType' => 'wholesale', 'emails' => [['subject' => 'Your order is waiting']]];
        });

        $handles = array_map(fn(Preset $preset) => $preset->handle, $presets->getAllPresets());
    } finally {
        AbandonedCart::$plugin->set('audiences', $original);
    }

    expect($handles)->toContain('tradeFollowUp');
});

it('creates a switched-off copy and notes anything the site doesn’t have', function() {
    $presets = new Presets();
    $preset = new Preset([
        'handle' => 'vipWinBack',
        'name' => 'VIP Win-Back',
        'audienceType' => Sequence::AUDIENCE_RETURNING,
        'audienceSettings' => ['minOrders' => 5],
        'overrides' => ['attributionWindowMinutes' => 1440],
        'emails' => [
            ['subject' => 'Your cart is saved', 'delayMinutes' => 120],
            ['subject' => 'On us: free shipping', 'delayMinutes' => 2880, 'discountCode' => 'FREESHIP', 'emailTemplate' => 'missing'],
            ['subject' => 'Last chance', 'delayMinutes' => 4320, 'emailTemplate' => 'missing'],
        ],
    ]);
    $notices = [];
    $sequence = $presets->createSequenceFromPreset($preset, [], $notices);

    // Changing the preset afterwards doesn't touch the sequence made from it.
    $preset->emails[0]['subject'] = 'Changed later';
    $emails = $sequence->getEmails();

    expect($sequence->hasErrors())->toBeFalse()
        ->and($sequence->enabled)->toBeFalse()
        ->and($sequence->audienceSettings)->toBe(['minOrders' => 5])
        ->and($sequence->attributionWindowMinutes)->toBe(1440)
        ->and(array_map(fn(Email $email) => [$email->subject, $email->delayMinutes, $email->discountCode, $email->emailTemplateId], $emails))->toBe([
            ['Your cart is saved', 120, null, null],
            ['On us: free shipping', 2880, 'FREESHIP', null],
            ['Last chance', 4320, null, null],
        ])
        ->and($notices)->toHaveCount(2);
});

it('keeps the built-in presets in project config, where Settings can change them', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $settingsPresets = $presets->getSettingsPresets();

    expect(array_map(fn(Preset $preset) => $preset->handle, $settingsPresets))->toBe(['threeReminders', 'remindersThenDiscount', 'highValueCarts', 'singleReminder'])
        ->and(array_unique(array_map(fn(Preset $preset) => $preset->isEditable, $settingsPresets)))->toBe([true])
        ->and(Craft::$app->getProjectConfig()->get(Presets::CONFIG_KEY . '.' . $settingsPresets[0]->uid . '.handle'))->toBe('threeReminders');
});

it('saves, reorders and deletes presets, and keeps handles unique', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $preset = new Preset([
        'name' => 'VIP Win-Back',
        'handle' => 'vipWinBack',
        'audienceType' => Sequence::AUDIENCE_RETURNING,
        'emails' => [['delayMinutes' => 60, 'subject' => 'Your cart is saved']],
    ]);

    expect($presets->savePreset($preset))->toBeTrue()
        ->and($presets->getPresetByHandle('vipWinBack')?->isEditable)->toBeTrue()
        ->and(array_map(fn(Preset $p) => $p->handle, $presets->getAllPresets()))->toBe(['threeReminders', 'remindersThenDiscount', 'highValueCarts', 'singleReminder', 'vipWinBack']);

    $duplicate = new Preset(['name' => 'Another', 'handle' => 'vipWinBack', 'emails' => [['subject' => 'Hi']]]);
    $noSubject = new Preset(['name' => 'Empty', 'handle' => 'empty', 'emails' => [['delayMinutes' => 0]]]);

    expect($presets->savePreset($duplicate))->toBeFalse()
        ->and($duplicate->getErrors('handle'))->not->toBeEmpty()
        ->and($presets->savePreset($noSubject))->toBeFalse()
        ->and($noSubject->getErrors('emails'))->not->toBeEmpty();

    $uids = array_map(fn(Preset $p) => $p->uid, $presets->getSettingsPresets());
    $presets->reorderPresets([$uids[4], ...array_slice($uids, 0, 4)]);

    expect($presets->getAllPresets()[0]->handle)->toBe('vipWinBack');

    expect($presets->deletePreset($presets->getSettingsPresetByUid($preset->uid)))->toBeTrue()
        ->and($presets->getPresetByHandle('vipWinBack'))->toBeNull();
});

it('lists presets a plugin adds as read-only', function() {
    $presets = new Presets();
    $presets->on(Presets::EVENT_REGISTER_PRESETS, function(RegisterPresetsEvent $event) {
        $event->presets[] = new Preset(['handle' => 'fromPlugin', 'name' => 'From a Plugin', 'emails' => [['subject' => 'Hello']]]);
    });

    expect(array_map(fn(Preset $p) => $p->handle, $presets->getPluginPresets()))->toBe(['fromPlugin'])
        ->and($presets->getPresetByHandle('fromPlugin')->getCpEditUrl())->toBeNull()
        ->and($presets->deletePreset($presets->getPresetByHandle('fromPlugin')))->toBeFalse();
});

it('says the discount preset’s code is applied when the customer returns', function() {
    $preset = (new Presets())->getPresetByHandle(Presets::PRESET_REMINDERS_THEN_DISCOUNT);
    $last = end($preset->emails);

    expect($last['message'])->not->toContain('at checkout')
        ->and($last['previewText'])->not->toContain('at checkout')
        ->and($last['message'])->toContain('applied');
});

it('doesn’t tell customers their items can still be bought, which nothing checks before an email is sent', function() {
    $copy = [];

    foreach ((new Presets())->getBuiltInPresets() as $preset) {
        foreach ($preset->emails as $email) {
            array_push($copy, $email['subject'], $email['previewText'] ?? '', $email['heading'] ?? '', $email['message']);
        }
    }

    expect($copy)->not->toBeEmpty()
        ->and(preg_grep('/\b(available|in stock)\b/i', $copy))->toBe([]);
});

it('doesn’t save a preset with email copy too long for a sequence, but still lists one already saved', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $preset = new Preset(['name' => 'Long Copy', 'handle' => 'longCopy', 'emails' => [
        ['subject' => 'Your cart is saved', 'heading' => str_repeat('a', 255)],
        ['subject' => str_repeat('Your cart is saved. ', 20), 'previewText' => str_repeat('a', 256)],
    ]]);

    expect($presets->savePreset($preset))->toBeFalse()
        ->and($preset->getErrors('emails'))->toBe(['Email 2: Preview Text should contain at most 255 characters.']);

    $listed = new Presets();
    $listed->on(Presets::EVENT_REGISTER_PRESETS, function(RegisterPresetsEvent $event) use ($preset) {
        $event->presets[] = $preset->getConfig();
    });

    expect(array_map(fn(Preset $item) => $item->handle, $listed->getAllPresets()))->toContain('longCopy');

    $emails = $preset->emails;
    $emails[1]['previewText'] = str_repeat('a', 255);
    $preset->emails = $emails;
    expect($presets->savePreset($preset))->toBeTrue();
});

it('converts a preset email’s decimal delay the way the email editor does', function() {
    $controller = new PresetsController('presets', AbandonedCart::$plugin);
    $method = new ReflectionMethod($controller, '_emails');

    $emails = $method->invoke($controller, [
        ['delayValue' => '1.5', 'delayUnit' => 'hours', 'subject' => 'One'],
        ['delayValue' => '0.5', 'delayUnit' => 'days', 'subject' => 'Two'],
        ['delayValue' => '2', 'delayUnit' => 'days', 'subject' => 'Three'],
        ['delayValue' => '45', 'delayUnit' => 'minutes', 'subject' => 'Four'],
        ['delayValue' => '', 'delayUnit' => 'hours', 'subject' => 'Five'],
        ['delayValue' => '-1', 'delayUnit' => 'hours', 'subject' => 'Six'],
        ['delayValue' => 'abc', 'delayUnit' => 'hours', 'subject' => 'Seven'],
    ]);

    expect(array_column($emails, 'delayMinutes'))->toBe([90, 720, 2880, 45, 0, 0, 0]);
});

it('still counts a preset email delay in an unknown unit as hours', function() {
    $controller = new PresetsController('presets', AbandonedCart::$plugin);
    $method = new ReflectionMethod($controller, '_emails');

    $emails = $method->invoke($controller, [['delayValue' => '3', 'delayUnit' => 'weeks', 'subject' => 'One']]);

    expect($emails[0]['delayMinutes'])->toBe(180);
});
