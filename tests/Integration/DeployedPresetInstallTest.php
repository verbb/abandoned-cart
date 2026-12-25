<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\models\Preset;
use verbb\abandonedcart\services\EmailTemplates;
use verbb\abandonedcart\services\Presets;
use verbb\abandonedcart\services\Sequences;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\services\ProjectConfig;

use yii\base\Event;

// Installing creates tables, which MySQL commits immediately.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * Craft saves its project config as a request ends, and the next request reads it again.
 */
function startNextDeployRequest(): void
{
    $projectConfig = Craft::$app->getProjectConfig();
    $projectConfig->saveModifiedConfigData();

    // Resetting adds Craft's own handler again, so without this every later change in the run would be handled many times.
    foreach ([ProjectConfig::EVENT_ADD_ITEM, ProjectConfig::EVENT_UPDATE_ITEM, ProjectConfig::EVENT_REMOVE_ITEM] as $event) {
        $projectConfig->off($event, [$projectConfig, 'handleChangeEvent']);
    }

    $projectConfig->reset();
    Craft::$app->getDb()->getSchema()->refresh();
}

/**
 * Changes the presets as a development site would, and leaves the project config files for an environment that doesn't
 * have the plugin yet. Returns the plugin's part of those files.
 */
function deployToNewEnvironment(callable $develop): array
{
    $projectConfig = Craft::$app->getProjectConfig();
    $develop(AbandonedCart::$plugin->getPresets()->getPresetByHandle(Presets::PRESET_THREE_REMINDERS));
    $projectConfig->writeYamlFiles(true);
    $deployed = $projectConfig->get(EmailTemplates::CONFIG_KEY_ROOT);

    Craft::$app->getPlugins()->uninstallPlugin('abandoned-cart');
    startNextDeployRequest();

    return $deployed;
}

function putFreshInstallBack(): void
{
    FileHelper::clearDirectory(Craft::$app->getPath()->getProjectConfigPath());
    startNextDeployRequest();
    $plugins = Craft::$app->getPlugins();

    if ($plugins->isPluginInstalled('abandoned-cart')) {
        $plugins->uninstallPlugin('abandoned-cart');
        startNextDeployRequest();
    }

    $plugins->installPlugin('abandoned-cart');
    startNextDeployRequest();
}

/**
 * The default sequence's emails, each with its subject and the handle of the template chosen for it.
 */
function defaultSequenceEmails(): array
{
    $templates = AbandonedCart::$plugin->getEmailTemplates();

    return array_map(static fn(Email $email): array => [
        $email->subject,
        $email->emailTemplateId ? $templates->getTemplateById($email->emailTemplateId)?->handle : null,
    ], AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails());
}

function useBrandedReminders(Preset $preset): void
{
    AbandonedCart::$plugin->getEmailTemplates()->saveTemplate(new EmailTemplate(['name' => 'Branded', 'handle' => 'branded', 'htmlTemplate' => '_emails/branded']));
    $emails = $preset->emails;
    $emails[0]['subject'] = 'Your bag is packed, {firstName}';
    $emails[1]['emailTemplate'] = 'branded';
    $preset->emails = $emails;
    AbandonedCart::$plugin->getPresets()->savePreset($preset);
}

function expectDeployedConfigOnce(array $deployed): void
{
    $projectConfig = Craft::$app->getProjectConfig();
    $templates = (new Query())->select(['uid'])->from(Table::EMAIL_TEMPLATES)->column();

    expect($projectConfig->get(EmailTemplates::CONFIG_KEY_ROOT))->toEqual($deployed)
        ->and($templates)->toEqualCanonicalizing(array_keys($deployed['emailTemplates']))
        ->and((int)(new Query())->from(Table::SEQUENCES)->count())->toBe(1);
}

it('makes the default sequence from the store’s own preset when a deploy installs the plugin', function() {
    try {
        $deployed = deployToNewEnvironment(useBrandedReminders(...));
        Craft::$app->getPlugins()->installPlugin('abandoned-cart');

        $emails = [
            ['Your bag is packed, {firstName}', null],
            ['Still thinking it over?', 'branded'],
            ['A final reminder about your cart', null],
        ];
        expect(defaultSequenceEmails())->toBe($emails);

        // Craft can write this over the project config files, so the install has to leave the store's templates and presets
        // as they were.
        expect(Craft::$app->getProjectConfig()->get(EmailTemplates::CONFIG_KEY_ROOT))->toEqual($deployed);

        // `craft up` applies the project config files straight after the install.
        Craft::$app->getProjectConfig()->applyExternalChanges();
        startNextDeployRequest();

        expectDeployedConfigOnce($deployed);
        expect(defaultSequenceEmails())->toBe($emails);
    } finally {
        putFreshInstallBack();
    }
});

it('keeps the deployed email templates when the install fails the first time', function() {
    $refuse = static function(SequenceEvent $event): void {
        $event->isValid = false;
    };

    try {
        $deployed = deployToNewEnvironment(useBrandedReminders(...));
        Event::on(Sequences::class, Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $refuse);

        expect(fn() => Craft::$app->getPlugins()->installPlugin('abandoned-cart'))->toThrow(Exception::class);

        Event::off(Sequences::class, Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $refuse);
        startNextDeployRequest();
        Craft::$app->getPlugins()->installPlugin('abandoned-cart');
        Craft::$app->getProjectConfig()->applyExternalChanges();
        startNextDeployRequest();

        expectDeployedConfigOnce($deployed);
        expect(defaultSequenceEmails()[1])->toBe(['Still thinking it over?', 'branded']);
    } finally {
        Event::off(Sequences::class, Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $refuse);
        putFreshInstallBack();
    }
});

it('uses the built-in Three Reminders when the deployed one can’t make a sequence', function(Closure $develop) {
    try {
        $deployed = deployToNewEnvironment($develop);
        Craft::$app->getPlugins()->installPlugin('abandoned-cart');
        Craft::$app->getProjectConfig()->applyExternalChanges();
        startNextDeployRequest();

        expectDeployedConfigOnce($deployed);
        expect(defaultSequenceEmails())->toBe([
            ['You left something behind', null],
            ['Still thinking it over?', null],
            ['A final reminder about your cart', null],
        ]);
    } finally {
        putFreshInstallBack();
    }
})->with([
    'deleted' => [fn(Preset $preset) => AbandonedCart::$plugin->getPresets()->deletePreset($preset)],
    // Settings doesn't allow this since 5.2.0, but a preset saved before then can still have it.
    'a heading that’s too long' => [function(Preset $preset) {
        $emails = $preset->emails;
        $emails[0]['subject'] = 'Your bag is packed, {firstName}';
        $emails[0]['heading'] = str_repeat('a', 256);
        $preset->emails = $emails;
        Craft::$app->getProjectConfig()->set(Presets::CONFIG_KEY . '.' . $preset->uid, $preset->getConfig());
    }],
    // Settings has no field for this one, so it takes project config edited by hand.
    'a recovery period of zero' => [function(Preset $preset) {
        $preset->overrides = ['recoveryWindowMinutes' => 0];
        Craft::$app->getProjectConfig()->set(Presets::CONFIG_KEY . '.' . $preset->uid, $preset->getConfig());
    }],
]);

it('only ticks Review your emails once an email is added or deleted, however many the deployed preset has', function(int $count) {
    $reviewed = static fn(): bool => (new ReflectionMethod(OverviewController::class, '_emailsEdited'))->invoke(
        new OverviewController('overview', AbandonedCart::$plugin),
        AbandonedCart::$plugin->getSequences()->getFallbackSequence(),
    );

    // Changes in the first minute count as part of the install, so this moves the install back.
    $installedEarlier = static function(): void {
        $date = Db::prepareDateForDb(new DateTime('-2 hours'));

        foreach ([Table::SEQUENCES, Table::EMAILS] as $table) {
            Db::update($table, ['dateCreated' => $date, 'dateUpdated' => $date], '', [], false);
        }
    };

    try {
        deployToNewEnvironment(static function(Preset $preset) use ($count): void {
            $preset->emails = array_slice([...$preset->emails, $preset->emails[2]], 0, $count);

            expect(AbandonedCart::$plugin->getPresets()->savePreset($preset))->toBeTrue();
        });
        Craft::$app->getPlugins()->installPlugin('abandoned-cart');

        $emails = AbandonedCart::$plugin->getEmails();
        $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();

        expect($sequence->getEmails())->toHaveCount($count)
            ->and($reviewed())->toBeFalse();

        $installedEarlier();

        expect($reviewed())->toBeFalse()
            ->and($emails->saveEmail(new Email(['sequenceId' => $sequence->id, 'delayMinutes' => 1440, 'subject' => 'One more reminder'])))->toBeTrue()
            ->and($reviewed())->toBeTrue();

        $installedEarlier();

        expect($emails->deleteEmail($sequence->getEmails()[0]))->toBeTrue()
            ->and($reviewed())->toBeTrue();
    } finally {
        putFreshInstallBack();
    }
})->with([
    'two emails' => [2],
    'three emails' => [3],
    'four emails' => [4],
]);
