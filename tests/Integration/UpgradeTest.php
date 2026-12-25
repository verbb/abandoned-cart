<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\migrations\Install;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\services\Customers;
use verbb\abandonedcart\services\EmailTemplates;
use verbb\abandonedcart\services\Activities;

use craft\db\Migration;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\errors\MigrateException;
use craft\errors\MigrationException;
use craft\helpers\Db;
use craft\helpers\StringHelper;

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;

use yii\base\Event;

uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

/**
 * Turns this install back into a 3.x (Craft 4) or 4.x (Craft 5) one: the 4.x carts table, the 4.x settings in project
 * config and the migration history of that release. `$fourX` also runs the 4.x migrations, so rows can carry the
 * columns they added.
 */
function rebuildLegacyInstall(array $settings, bool $fourX): void
{
    $db = Craft::$app->getDb();
    $projectConfig = Craft::$app->getProjectConfig();

    $projectConfig->muteEvents = true;
    $projectConfig->remove('abandoned-cart');
    $projectConfig->muteEvents = false;
    (new Install())->dropTables();

    $migration = new class(['db' => $db, 'compact' => true]) extends Migration {
        public function safeUp(): bool
        {
            return true;
        }
    };
    $migration->createTable(Table::CARTS, [
        'id' => $migration->primaryKey(),
        'orderId' => $migration->integer()->notNull(),
        'email' => $migration->string()->notNull()->defaultValue(''),
        'clicked' => $migration->boolean()->defaultValue(false),
        'isScheduled' => $migration->boolean()->defaultValue(false),
        'firstReminder' => $migration->boolean()->defaultValue(false),
        'secondReminder' => $migration->boolean()->defaultValue(false),
        'isRecovered' => $migration->boolean()->defaultValue(false),
        'isSent' => $migration->boolean()->defaultValue(false),
        'dateCreated' => $migration->dateTime()->notNull(),
        'dateUpdated' => $migration->dateTime()->notNull(),
        'uid' => $migration->uid(),
    ]);
    $migration->createIndex(null, Table::CARTS, ['orderId']);
    $migration->addForeignKey(null, Table::CARTS, ['orderId'], CommerceTable::ORDERS, ['id'], 'CASCADE', null);

    $legacy = ['m261002_000000_recipient_controls', 'm261003_000000_recovery_expiry_anchor', 'm261003_010000_unique_order_id', 'm261106_000000_upgrade_to_5'];
    Db::delete(CraftTable::MIGRATIONS, ['track' => 'plugin:abandoned-cart', 'name' => $legacy]);

    $projectConfig->set('plugins.abandoned-cart.settings', $settings);
    $projectConfig->set('plugins.abandoned-cart.schemaVersion', $fourX ? '2.3.0' : '1.0.1');
    resetPluginComponents();

    if ($fourX) {
        $migrator = AbandonedCart::$plugin->getMigrator();

        foreach (array_slice($legacy, 0, 3) as $name) {
            $migrator->migrateUp($name);
        }
    }
}

function resetPluginComponents(): void
{
    $plugin = AbandonedCart::$plugin;

    foreach ($plugin->getComponents(true) as $id => $definition) {
        if (!is_object($definition)) {
            $plugin->set($id, $definition);
        }
    }
}

function insertLegacyCart(Order $order, array $values): void
{
    $now = new DateTime();

    Craft::$app->getDb()->createCommand()->insert(Table::CARTS, [
        'orderId' => $order->id,
        'email' => $order->getEmail(),
        'uid' => StringHelper::UUID(),
        ...$values,
        'dateCreated' => Db::prepareDateForDb($values['dateCreated'] ?? $now),
        'dateUpdated' => Db::prepareDateForDb($values['dateUpdated'] ?? $now),
    ], false)->execute();
}

function upgradeToFive(): void
{
    AbandonedCart::$plugin->getMigrator()->up();
    resetPluginComponents();
}

function restoreFreshInstall(array $orders): void
{
    foreach ($orders as $order) {
        if ($order = Order::find()->id($order->id)->status(null)->one()) {
            Craft::$app->getElements()->deleteElement($order, true);
        }
    }

    $plugins = Craft::$app->getPlugins();

    if ($plugins->isPluginInstalled('abandoned-cart')) {
        $plugins->uninstallPlugin('abandoned-cart');
    }

    $plugins->installPlugin('abandoned-cart');
    resetPluginComponents();
}

function recoveryForOrder(Order $order): ?Recovery
{
    $id = (new Query())->select(['id'])->from(Table::RECOVERIES)->where(['orderId' => $order->id])->scalar();

    return $id ? AbandonedCart::$plugin->getRecoveries()->getRecoveryById((int)$id) : null;
}

/**
 * 4.x settings with a custom value for everything the 5.0 upgrade converts.
 */
function customLegacySettings(): array
{
    return [
        'firstReminderDelay' => 2,
        'secondReminderDelay' => 24,
        'restoreExpiryHours' => 168,
        'recipientCooldownHours' => 72,
        'discountCode' => 'WELCOME10',
        'firstReminderTemplate' => '_emails/cart-first',
        'firstReminderSubject' => 'Hi again',
        'secondReminderSubject' => 'Last call',
        'recoveryUrl' => 'shop/basket',
        'previousOrderRequired' => true,
        'blacklist' => 'blocked@example.test,@spam.test',
    ];
}

/**
 * The control panel updater saves project config as the request ends, even after a failed update, and the retry is
 * a new request.
 */
function startRequestAfterFailedUpdate(): void
{
    $projectConfig = Craft::$app->getProjectConfig();
    $projectConfig->saveModifiedConfigData();
    $projectConfig->reset();
    Craft::$app->getDb()->getSchema()->refresh();
    resetPluginComponents();
}

/**
 * Checks that the upgrade converted customLegacySettings() into the 5.0 settings, sequence, templates and Do Not Email.
 */
function expectCustomLegacySettingsConverted(): void
{
    $plugin = AbandonedCart::$plugin;
    $projectConfig = Craft::$app->getProjectConfig();
    $settings = $projectConfig->get('plugins.abandoned-cart.settings');
    $emails = $plugin->getSequences()->getFallbackSequence()->getEmails();
    $templates = (array)$projectConfig->get(EmailTemplates::CONFIG_KEY);
    $templateRows = (new Query())->select(['uid'])->from(Table::EMAIL_TEMPLATES)->column();

    expect($settings['returnUrl'] ?? null)->toBe('shop/basket')
        ->and($settings['recoveryWindowMinutes'] ?? null)->toBe(10080)
        ->and($settings['contactLimitMinutes'] ?? null)->toBe(4320)
        ->and($settings['returningCustomersOnly'] ?? null)->toBeTrue()
        ->and($settings['blockedDomains'] ?? null)->toBe(['spam.test'])
        ->and(array_map(fn($email) => $email->subject, $emails))->toBe(['Hi again', 'Last call'])
        ->and(array_map(fn($email) => $email->delayMinutes, $emails))->toBe([120, 1320])
        ->and(array_map(fn($email) => $email->discountCode, $emails))->toBe(['WELCOME10', 'WELCOME10'])
        ->and($plugin->getEmailTemplates()->getTemplateById((int)($emails[0]->emailTemplateId ?? 0))?->htmlTemplate)->toBe('_emails/cart-first')
        ->and($plugin->getCustomers()->getCustomerByEmail('blocked@example.test')?->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and(count(array_filter($templates, static fn(array $template): bool => !empty($template['isDefault']))))->toBe(1)
        ->and(array_diff(array_keys($templates), $templateRows))->toBe([]);
}

it('upgrades a 4.x install on Craft 5', function() {
    $orders = [];
    // One of the blocklist's addresses belongs to a user account.
    $blockedUser = Craft::$app->getUsers()->ensureUserByEmail('blocked@example.test');

    try {
        $orders['recovered'] = $this->createCart('back.again@example.test', idleMinutes: 300);
        $orders['partWay'] = $this->createCart('part.way@example.test', idleMinutes: 300);
        $orders['finished'] = $this->createCart('both.sent@example.test', idleMinutes: 300);
        $orders['unsent'] = $this->createCart('never.sent@example.test', idleMinutes: 300);
        $orders['stalled'] = $this->createCart('stalled@example.test', idleMinutes: 300);
        $orders['international'] = $this->createCart('kunde@münchen.de', idleMinutes: 300);
        $this->completeOrder($orders['recovered']);

        rebuildLegacyInstall([
            'pluginName' => 'Cart Reminders',
            'passKey' => 'legacy-pass-key',
            'restoreExpiryHours' => 72,
            'firstReminderDelay' => 2,
            'secondReminderDelay' => 26,
            'recipientCooldownHours' => 48,
            'maxEnrollmentsPerRun' => 100,
            'staleRecordRetentionDays' => 90,
            'discountCode' => 'WELCOME10',
            'firstReminderTemplate' => '_emails/cart-first',
            'secondReminderTemplate' => 'abandoned-cart/emails/second',
            'firstReminderSubject' => 'Still thinking it over?',
            'secondReminderSubject' => 'Last call for your cart',
            'recoveryUrl' => 'shop/checkout',
            'disableSecondReminder' => false,
            'previousOrderRequired' => true,
            'blacklist' => 'Blocked@Example.test, Jörg@Example.de, spam.example, @junk.example',
            'includeBlacklisted' => true,
        ], true);

        $hoursAgo = static fn(int $hours): DateTime => new DateTime("-$hours hours");
        insertLegacyCart($orders['recovered'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'clicked' => true, 'isRecovered' => true, 'dateCreated' => $hoursAgo(40), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(2)), 'recipientKey' => 'back.again@example.test']);
        insertLegacyCart($orders['partWay'], ['firstReminder' => true, 'isSent' => true, 'isScheduled' => false, 'dateCreated' => $hoursAgo(5), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(3)), 'recipientKey' => 'part.way@example.test']);
        insertLegacyCart($orders['finished'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'dateCreated' => $hoursAgo(240), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(214))]);
        insertLegacyCart($orders['unsent'], ['isScheduled' => true, 'dateCreated' => $hoursAgo(1)]);
        insertLegacyCart($orders['stalled'], ['firstReminder' => true, 'isSent' => true, 'dateCreated' => $hoursAgo(240), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(238))]);
        insertLegacyCart($orders['international'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'dateCreated' => $hoursAgo(240), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(214))]);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $settings = $plugin->getSettings();
        $sequence = $plugin->getSequences()->getFallbackSequence();
        $emails = $sequence->getEmails();
        $customTemplate = $plugin->getEmailTemplates()->getTemplateById((int)$emails[0]->emailTemplateId);
        $blocked = $plugin->getCustomers()->getCustomerByEmail('blocked@example.test');
        $partWay = recoveryForOrder($orders['partWay']);
        $partWayAttempts = $partWay->getAttempts();

        expect(Craft::$app->getDb()->tableExists(Table::CARTS))->toBeFalse()
            ->and($plugin->getEmailTemplates()->getDefaultTemplate())->not->toBeNull()
            ->and($settings->pluginName)->toBe('Cart Reminders')
            ->and($settings->getPassKey())->toBe('legacy-pass-key')
            ->and($settings->returnUrl)->toBe('shop/checkout')
            ->and($settings->recoveryWindowMinutes)->toBe(4320)
            ->and($settings->contactLimitMinutes)->toBe(2880)
            ->and($settings->returningCustomersOnly)->toBeTrue()
            ->and($settings->blockedDomains)->toBe(['spam.example', 'junk.example'])
            ->and($settings->historyRetentionDays)->toBe(365)
            ->and($sequence->enabled)->toBeTrue()
            ->and($sequence->enrollmentStartedAt)->not->toBeNull()
            ->and($sequence->enrollmentAbandonedAfterMinutes)->toBe(60)
            ->and(array_map(fn($email) => $email->delayMinutes, $emails))->toBe([120, 1440])
            ->and(array_map(fn($email) => $email->subject, $emails))->toBe(['Still thinking it over?', 'Last call for your cart'])
            ->and(array_map(fn($email) => $email->discountCode, $emails))->toBe(['WELCOME10', 'WELCOME10'])
            ->and($customTemplate?->htmlTemplate)->toBe('_emails/cart-first')
            ->and($emails[1]->emailTemplateId)->toBeNull()
            ->and($blocked?->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
            ->and($blocked?->statusSource)->toBe(Customer::SOURCE_UPGRADE)
            ->and($blocked?->userId)->toBe($blockedUser->id)
            ->and($plugin->getCustomers()->getCustomerByEmail('jörg@example.de')?->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
            ->and($plugin->getCustomers()->getCustomerByEmail('jörg@example.de')?->userId)->toBeNull()
            ->and(recoveryForOrder($orders['international'])?->endReason)->toBe(Recovery::END_FINISHED)
            ->and(recoveryForOrder($orders['recovered'])?->status)->toBe(Recovery::STATUS_RECOVERED)
            ->and(recoveryForOrder($orders['recovered'])?->clickedBeforeOrder)->toBeTrue()
            ->and(recoveryForOrder($orders['finished'])?->endReason)->toBe(Recovery::END_FINISHED)
            ->and(recoveryForOrder($orders['unsent']))->toBeNull()
            ->and(recoveryForOrder($orders['stalled'])?->endReason)->toBe(Recovery::END_IMPORTED)
            ->and($partWay->status)->toBe(Recovery::STATUS_ACTIVE)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $partWayAttempts))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED])
            ->and(abs($partWayAttempts[1]->dueAt->getTimestamp() - (new DateTime('+21 hours'))->getTimestamp()))->toBeLessThan(120);
    } finally {
        restoreFreshInstall($orders);
        Craft::$app->getElements()->deleteElement($blockedUser, true);
    }
});

it('converts the configuration file on each environment that upgrades while it still has the 4.x settings', function() {
    $projectConfig = Craft::$app->getProjectConfig();
    $configFile = Craft::$app->getPath()->getConfigPath() . '/abandoned-cart.php';
    $orders = [];

    // Stands in for the incoming project config YAML, which Craft reads into its external config.
    $setIncomingConfig = static function(?array $config) use ($projectConfig): void {
        (function() use ($config): void {
            $this->_externalConfig = $config === null ? null : Craft::createObject(craft\models\ReadOnlyProjectConfigData::class, [
                'data' => $config,
                'projectConfig' => $this,
            ]);
        })->call($projectConfig);
    };

    $writeConfigFile = static function(array $config) use ($configFile): void {
        file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($configFile, true);
        }
    };

    // The store only configured Abandoned Cart in its configuration file, so no 4.x settings are in project config.
    $fourX = [
        'restoreExpiryHours' => 72,
        'firstReminderDelay' => 2,
        'secondReminderDelay' => 24,
        'firstReminderSubject' => 'Did you forget something?',
        'secondReminderSubject' => 'Last chance for your cart',
        'discountCode' => 'COMEBACK10',
        'blacklist' => 'sam@example.net, example.org',
    ];
    $fiveX = [
        'recoveryWindowMinutes' => 4320,
        'blockedDomains' => ['example.org'],
    ];
    // The Abandoned After each environment's sequence is switched on with.
    $abandonedAfter = [];

    try {
        $orders['partWay'] = $this->createCart('part.way@example.test', idleMinutes: 300);
        $abandonedAt = new DateTime('-5 hours');
        $sentAt = new DateTime('-3 hours');

        // Each environment upgrades the same 4.x data, with a cart that was sent the first reminder.
        $upgrade = static function() use ($orders, $abandonedAt, $sentAt, &$abandonedAfter): array {
            rebuildLegacyInstall([], true);
            // The request that upgrades starts with the file's value, or else the default. Craft reads a null as 0.
            AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = (int)['abandonedAfterMinutes' => 60, ...Craft::$app->getConfig()->getConfigFromFile('abandoned-cart')]['abandonedAfterMinutes'];
            insertLegacyCart($orders['partWay'], ['firstReminder' => true, 'isSent' => true, 'dateCreated' => $abandonedAt, 'dateLastSent' => Db::prepareDateForDb($sentAt)]);
            upgradeToFive();

            $plugin = AbandonedCart::$plugin;
            $abandonedAfter[] = $plugin->getSequences()->getFallbackSequence()->enrollmentAbandonedAfterMinutes;

            return [
                'emails' => array_map(fn($email) => [$email->delayMinutes, $email->subject, $email->discountCode], $plugin->getSequences()->getFallbackSequence()->getEmails()),
                'sam' => $plugin->getCustomers()->getCustomerByEmail('sam@example.net')?->status,
                'expiresAt' => recoveryForOrder($orders['partWay'])?->expiresAt?->getTimestamp(),
            ];
        };

        // Development upgrades first, and its project config, now at 5.0, is deployed with the upgrade. Abandoned After
        // was made a day in General Settings in between.
        $writeConfigFile([...$fourX, 'abandonedAfterMinutes' => 2880]);
        $development = $upgrade();
        $incoming = $projectConfig->get();
        $incoming['plugins']['abandoned-cart']['schemaVersion'] = AbandonedCart::$plugin->schemaVersion;
        $incoming['plugins']['abandoned-cart']['settings']['abandonedAfterMinutes'] = 1440;

        // Production upgrades with that config incoming. Its file has the 5.0 settings, and keeps the 4.x ones until
        // every environment has upgraded, as the upgrade guide says.
        $writeConfigFile([...$fourX, ...$fiveX]);
        $setIncomingConfig($incoming);
        $production = $upgrade();

        // Another environment gets the same config, and its file sets a time of its own.
        $writeConfigFile([...$fourX, ...$fiveX, 'abandonedAfterMinutes' => 4320]);
        $another = $upgrade();

        // Abandoned Cart 5 reads its own settings from that file and ignores the 4.x ones.
        $settings = new verbb\abandonedcart\models\Settings();
        $settings->setAttributes(Craft::$app->getConfig()->getConfigFromFile('abandoned-cart'), false);

        // A last environment's file reads the time from an environment variable that isn't set. Craft runs with 0 there, not the incoming time.
        $writeConfigFile([...$fourX, ...$fiveX, 'abandonedAfterMinutes' => null]);
        $unset = $upgrade();

        expect($development['emails'])->toBe([[120, 'Did you forget something?', 'COMEBACK10'], [1320, 'Last chance for your cart', 'COMEBACK10']])
            ->and($development['sam'])->toBe(Customer::STATUS_DO_NOT_EMAIL)
            ->and($development['expiresAt'])->toBe((clone $abandonedAt)->modify('+72 hours')->getTimestamp())
            ->and($production)->toBe($development)
            ->and($another)->toBe($development)
            ->and($unset)->toBe($development)
            ->and($abandonedAfter)->toBe([2880, 1440, 4320, 0])
            ->and($settings->validate())->toBeTrue()
            ->and($settings->recoveryWindowMinutes)->toBe(4320)
            ->and($settings->blockedDomains)->toBe(['example.org']);
    } finally {
        $setIncomingConfig(null);
        @unlink($configFile);
        restoreFreshInstall($orders);
    }
});

it('upgrades a 3.x install from Craft 4, running the 4.x migrations on the way', function() {
    $orders = [];

    try {
        $orders['sent'] = $this->createCart('one.reminder@example.test', idleMinutes: 300);
        $orders['recovered'] = $this->createCart('came.back@example.test', idleMinutes: 300);
        $this->completeOrder($orders['recovered']);

        rebuildLegacyInstall([
            'pluginName' => 'Abandoned Carts',
            'passKey' => 'legacy-pass-key',
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'disableSecondReminder' => true,
            'recoveryUrl' => 'shop/cart',
            'blacklist' => '',
        ], false);

        insertLegacyCart($orders['sent'], ['firstReminder' => true, 'isSent' => true, 'dateCreated' => new DateTime('-3 hours'), 'dateUpdated' => new DateTime('-2 hours')]);
        insertLegacyCart($orders['recovered'], ['firstReminder' => true, 'isSent' => true, 'clicked' => true, 'isRecovered' => true, 'dateCreated' => new DateTime('-30 hours'), 'dateUpdated' => new DateTime('-26 hours')]);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $sequence = $plugin->getSequences()->getFallbackSequence();
        $emails = $sequence->getEmails();
        $applied = (new Query())->select(['name'])->from(CraftTable::MIGRATIONS)->where(['track' => 'plugin:abandoned-cart'])->column();

        expect($applied)->toContain('m261002_000000_recipient_controls', 'm261003_000000_recovery_expiry_anchor', 'm261003_010000_unique_order_id', 'm261106_000000_upgrade_to_5')
            ->and(Craft::$app->getDb()->tableExists(Table::CARTS))->toBeFalse()
            ->and($sequence->enabled)->toBeTrue()
            ->and($emails)->toHaveCount(1)
            ->and($emails[0]->delayMinutes)->toBe(60)
            ->and($emails[0]->emailTemplateId)->toBeNull()
            ->and($plugin->getSettings()->recoveryWindowMinutes)->toBe(2880)
            ->and($plugin->getSettings()->blockedDomains)->toBe([])
            ->and(recoveryForOrder($orders['sent'])?->endReason)->toBe(Recovery::END_FINISHED)
            ->and(recoveryForOrder($orders['recovered'])?->status)->toBe(Recovery::STATUS_RECOVERED);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('resolves 4.x environment variables in settings that 5.0 stores as plain text', function() {
    $env = [
        'AC_DISCOUNT' => 'COMEBACK10',
        'AC_FIRST_SUBJECT' => 'Your cart misses you',
        'AC_SECOND_SUBJECT' => 'Last chance',
        'AC_FIRST_TEMPLATE' => '_emails/env-first',
        'AC_SECOND_TEMPLATE' => 'abandoned-cart/emails/second',
        'AC_RETURN_URL' => 'shop/env-cart',
    ];

    foreach ($env as $name => $value) {
        putenv("$name=$value");
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    try {
        rebuildLegacyInstall([
            'pluginName' => 'Abandoned Carts',
            'passKey' => 'legacy-pass-key',
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'discountCode' => '$AC_DISCOUNT',
            'firstReminderTemplate' => '$AC_FIRST_TEMPLATE',
            'secondReminderTemplate' => '$AC_SECOND_TEMPLATE',
            'firstReminderSubject' => '$AC_FIRST_SUBJECT',
            'secondReminderSubject' => '$AC_SECOND_SUBJECT',
            'recoveryUrl' => '$AC_RETURN_URL',
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $emails = $plugin->getSequences()->getFallbackSequence()->getEmails();
        $firstTemplate = $emails[0]->emailTemplateId ? $plugin->getEmailTemplates()->getTemplateById((int)$emails[0]->emailTemplateId) : null;

        // 5.0 doesn't resolve variables in these, so they get the values 4.x sent with.
        expect(array_map(fn($email) => $email->discountCode, $emails))->toBe(['COMEBACK10', 'COMEBACK10'])
            ->and(array_map(fn($email) => $email->subject, $emails))->toBe(['Your cart misses you', 'Last chance'])
            ->and($firstTemplate?->htmlTemplate)->toBe('_emails/env-first')
            ->and($emails[1]->emailTemplateId)->toBeNull()
            // 5.0 resolves the return URL itself, so the reference is kept.
            ->and($plugin->getSettings()->returnUrl)->toBe('$AC_RETURN_URL')
            ->and($plugin->getSettings()->getReturnUrl())->toBe('shop/env-cart');
    } finally {
        restoreFreshInstall([]);

        foreach (array_keys($env) as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }
});

it('converts 4.x numbers that point at environment variables', function(array $env, array $expected) {
    $names = ['restoreExpiryHours' => 'AC_EXPIRY', 'recipientCooldownHours' => 'AC_COOLDOWN', 'staleRecordRetentionDays' => 'AC_KEEP', 'maxEnrollmentsPerRun' => 'AC_MAX', 'firstReminderDelay' => 'AC_FIRST', 'secondReminderDelay' => 'AC_SECOND'];
    $env = array_combine($names, $env);

    foreach ($env as $name => $value) {
        if ($value !== null) {
            putenv("$name=$value");
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    try {
        rebuildLegacyInstall([
            'pluginName' => 'Abandoned Carts',
            'recoveryUrl' => 'shop/cart',
            'disableSecondReminder' => false,
            'blacklist' => '',
            ...array_map(fn(string $name) => "$$name", $names),
        ], true);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $stored = Craft::$app->getProjectConfig()->get('plugins.abandoned-cart.settings');
        $emails = $plugin->getSequences()->getFallbackSequence()->getEmails();

        // Project config takes these four to every other environment.
        expect([$stored['recoveryWindowMinutes'], $stored['contactLimitMinutes'], $stored['historyRetentionDays'], $stored['maxEnrollmentsPerRun']])->toBe(array_slice($expected, 0, 4))
            ->and(array_map(fn($email) => $email->delayMinutes, $emails))->toBe(array_slice($expected, 4));
    } finally {
        restoreFreshInstall([]);

        foreach (array_keys($env) as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }
})->with([
    'set to numbers' => [['72', '48', '120', '250', '2', '6'], [4320, 2880, 120, 250, 120, 240]],
    // The 4.x defaults, where the 90 days of history give way to 5.0's 365.
    'not set' => [[null, null, null, null, '1', '12'], [2880, 1440, 365, 100, 60, 660]],
    'empty' => [['', '', '', '', '1', '12'], [2880, 1440, 365, 100, 60, 660]],
    'set to a word' => [['lots', 'lots', 'lots', 'lots', '1', '12'], [2880, 1440, 365, 100, 60, 660]],
    'set to 0' => [['0', '0', '0', '0', '1', '12'], [2880, 1440, 365, 100, 60, 660]],
    // 4.x sent without waiting for a delay of 0, or one whose variable wasn't set.
    'delays of 0' => [['72', '48', '120', '250', '0', '0'], [4320, 2880, 120, 250, 0, 0]],
    'delays not set' => [['72', '48', '120', '250', null, null], [4320, 2880, 120, 250, 0, 0]],
]);

it('keeps a part-way 4.x cart active when the recovery period comes from a variable with no value', function() {
    $orders = [];

    try {
        $orders['partWay'] = $this->createCart('part.way@example.test', idleMinutes: 240);

        rebuildLegacyInstall([
            'restoreExpiryHours' => '$AC_EXPIRY',
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        // 4.x sent reminder 1 two hours ago, and reminder 2 isn't due yet.
        insertLegacyCart($orders['partWay'], ['firstReminder' => true, 'isSent' => true, 'isScheduled' => false, 'dateCreated' => new DateTime('-3 hours'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-2 hours')), 'recipientKey' => 'part.way@example.test']);

        upgradeToFive();

        $recovery = recoveryForOrder($orders['partWay']);

        expect($recovery->status)->toBe(Recovery::STATUS_ACTIVE)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts()))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED])
            ->and($recovery->expiresAt->getTimestamp() - $recovery->abandonedAt->getTimestamp())->toBe(48 * 3600);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('keeps the discount code that emails sent before the upgrade apply, once the email changes', function() {
    $orders = [];

    try {
        $plugin = AbandonedCart::$plugin;
        $first = $this->turnOn($plugin->getSequences()->getFallbackSequence())->getEmails()[0];
        $first->discountCode = 'SAVE10';
        $plugin->getEmails()->saveEmail($first);

        $orders[] = $this->createCart('sent.before@example.test', idleMinutes: 90);
        $plugin->getRecoveries()->run();
        $recovery = recoveryForOrder($orders[0]);
        [$sent, $scheduled] = $recovery->getAttempts();

        // Back to a 5.0 install that didn't record the code an email showed.
        Craft::$app->getDb()->createCommand()->dropColumn(Table::ATTEMPTS, 'discountCode')->execute();
        Db::delete(CraftTable::MIGRATIONS, ['track' => 'plugin:abandoned-cart', 'name' => 'm261202_000000_attempt_discount_code']);
        upgradeToFive();

        $first->discountCode = 'SAVE5';
        $plugin->getEmails()->saveEmail($first);
        $attempts = $plugin->getAttempts();

        expect($attempts->getAttemptById($sent->id)->discountCode)->toBe('SAVE10')
            ->and($attempts->getAttemptById($sent->id)->getDiscountCode())->toBe('SAVE10')
            ->and($attempts->getAttemptById($scheduled->id)->discountCode)->toBeNull();
    } finally {
        restoreFreshInstall($orders);
    }
});

it('imports a 4.x reminder that was marked but never sent as unsent', function() {
    $orders = [];

    try {
        $orders['cancelled'] = $this->createCart('cancelled@example.test', idleMinutes: 1260);
        $orders['ordered'] = $this->createCart('ordered@example.test', idleMinutes: 1260);
        $orders['sent'] = $this->createCart('sent@example.test', idleMinutes: 1860);
        $orders['older'] = $this->createCart('older@example.test', idleMinutes: 300);
        $orders['ordered'] = $this->completeOrder($orders['ordered']);

        rebuildLegacyInstall([
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'recipientCooldownHours' => 24,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        // 4.x started recording `isSent` when this migration ran, so a cart from before then can't be judged by it.
        Db::update(CraftTable::MIGRATIONS, ['applyTime' => Db::prepareDateForDb(new DateTime('-60 days'))], ['track' => 'plugin:abandoned-cart', 'name' => 'm250516_000000_sent_column']);

        $hoursAgo = static fn(int $hours): DateTime => new DateTime("-$hours hours");

        // Both reminders were marked, then cancelled by a `beforeMailSend` listener, so `isSent` stayed off.
        insertLegacyCart($orders['cancelled'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => false, 'dateCreated' => $hoursAgo(20), 'dateUpdated' => $hoursAgo(7), 'recipientKey' => 'cancelled@example.test']);
        insertLegacyCart($orders['ordered'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => false, 'isRecovered' => true, 'dateCreated' => $hoursAgo(20), 'recipientKey' => 'ordered@example.test']);
        insertLegacyCart($orders['sent'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'dateCreated' => $hoursAgo(30), 'dateUpdated' => $hoursAgo(17), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(17)), 'recipientKey' => 'sent@example.test']);
        insertLegacyCart($orders['older'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => false, 'dateCreated' => $hoursAgo(24 * 70), 'dateUpdated' => $hoursAgo(24 * 69), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(24 * 69)), 'recipientKey' => 'older@example.test']);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $statuses = static fn(Recovery $recovery): array => array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts());
        $cancelled = recoveryForOrder($orders['cancelled']);
        $ordered = recoveryForOrder($orders['ordered']);
        $summary = $plugin->getReports()->getSummary(new DateTime('-30 days'), new DateTime('tomorrow'));

        // The customer whose reminders were cancelled leaves a new cart, which the Contact Limit doesn't hold back.
        $orders['cancelledNew'] = $this->createCart('cancelled@example.test', idleMinutes: 0);
        $plugin->getRecoveries()->run(new DateTime('+90 minutes'));

        expect($cancelled->status)->toBe(Recovery::STATUS_ENDED)
            ->and($cancelled->endReason)->toBe(Recovery::END_IMPORTED)
            ->and($statuses($cancelled))->toBe([])
            ->and($ordered->status)->toBe(Recovery::STATUS_ENDED)
            ->and($ordered->endReason)->toBe(Recovery::END_COMPLETED_BEFORE_EMAIL)
            ->and($statuses($ordered))->toBe([])
            ->and(recoveryForOrder($orders['sent'])?->endReason)->toBe(Recovery::END_FINISHED)
            ->and($statuses(recoveryForOrder($orders['sent'])))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT])
            ->and($statuses(recoveryForOrder($orders['older'])))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT])
            ->and($summary['emailed'])->toBe(1)
            ->and($summary['emailsSent'])->toBe(2)
            ->and($summary['recovered'])->toBe(0)
            ->and(recoveryForOrder($orders['cancelledNew'])?->status)->toBe(Recovery::STATUS_ACTIVE);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('says no email was sent in the history of a 4.x recovered cart ordered before its first reminder', function() {
    $orders = [];

    try {
        $orders['early'] = $this->createCart('early@example.test', idleMinutes: 180);
        $orders['early'] = $this->completeOrder($orders['early']);

        rebuildLegacyInstall([
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'recipientCooldownHours' => 24,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        // 4.x queued reminder 1, then marked the cart recovered when the customer checked out before it went.
        insertLegacyCart($orders['early'], ['isScheduled' => true, 'isRecovered' => true, 'dateCreated' => new DateTime('-3 hours'), 'recipientKey' => 'early@example.test']);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $recovery = recoveryForOrder($orders['early']);
        $recovered = array_values(array_filter($plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), static fn(array $activity): bool => $activity['type'] === Activities::TYPE_RECOVERED));
        $number = $orders['early']->reference ?: $orders['early']->getShortNumber();

        // The 4.x import keeps the cart as recovered, with no email to credit.
        expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
            ->and($recovery->creditedAttemptId)->toBeNull()
            ->and($recovered)->toHaveCount(1)
            ->and($plugin->getActivities()->describe($recovered[0]))->toBe("Order $number completed with no email sent");
    } finally {
        restoreFreshInstall($orders);
    }
});

it('imports every marked 4.x reminder as sent when upgrading from a release before 4.x recorded sends', function() {
    $orders = [];

    try {
        $orders['unknown'] = $this->createCart('unknown@example.test', idleMinutes: 1260);

        rebuildLegacyInstall(['pluginName' => 'Abandoned Cart'], true);

        // A release before 4.0.6 hasn't run the migration that added `isSent`. It runs in the same update as the upgrade,
        // so no cart has a trustworthy `isSent` yet.
        Db::delete(CraftTable::MIGRATIONS, ['track' => 'plugin:abandoned-cart', 'name' => 'm250516_000000_sent_column']);

        $hoursAgo = static fn(int $hours): DateTime => new DateTime("-$hours hours");
        insertLegacyCart($orders['unknown'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => false, 'dateCreated' => $hoursAgo(30), 'dateUpdated' => $hoursAgo(17), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(17))]);

        upgradeToFive();

        $recovery = recoveryForOrder($orders['unknown']);

        expect($recovery?->endReason)->toBe(Recovery::END_FINISHED)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts()))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT]);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('keeps one customer’s newest part-way 4.x cart active and ends the earlier one', function() {
    $orders = [];

    try {
        // Before per-recipient limits, 4.x reminded a customer about each cart they left, such as one per device.
        $orders['phone'] = $this->createCart('two.carts@example.test', $this->createVariant(100), idleMinutes: 300);
        $orders['laptop'] = $this->createCart('two.carts@example.test', $this->createVariant(40), idleMinutes: 240);

        rebuildLegacyInstall([
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        $hoursAgo = static fn(int $hours): DateTime => new DateTime("-$hours hours");
        insertLegacyCart($orders['phone'], ['firstReminder' => true, 'isSent' => true, 'recipientKey' => null, 'dateCreated' => $hoursAgo(4), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(3))]);
        // 4.x kept the address as it was typed, so the same customer can appear with different capitalisation.
        insertLegacyCart($orders['laptop'], ['email' => 'Two.Carts@example.test', 'firstReminder' => true, 'isSent' => true, 'recipientKey' => null, 'dateCreated' => $hoursAgo(3), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(2))]);

        upgradeToFive();

        $phone = recoveryForOrder($orders['phone']);
        $laptop = recoveryForOrder($orders['laptop']);

        expect($laptop->customerId)->toBe($phone->customerId)
            ->and($phone->status)->toBe(Recovery::STATUS_ENDED)
            ->and($phone->endReason)->toBe(Recovery::END_NEWER_CART)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $phone->getAttempts()))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED])
            ->and($laptop->status)->toBe(Recovery::STATUS_ACTIVE)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $laptop->getAttempts()))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED]);

        // Email 2 goes once, and an order from the newest cart counts once.
        $before = $this->sentMailCount();
        AbandonedCart::$plugin->getRecoveries()->run(new DateTime('+10 hours'));
        $sent = $this->sentMailCount() - $before;

        $this->completeOrder($orders['laptop']);
        $summary = AbandonedCart::$plugin->getReports()->getSummary(new DateTime('-30 days'), new DateTime('tomorrow'));

        expect($sent)->toBe(1)
            ->and(recoveryForOrder($orders['laptop'])->status)->toBe(Recovery::STATUS_RECOVERED)
            ->and(recoveryForOrder($orders['phone'])->status)->toBe(Recovery::STATUS_ENDED)
            ->and((int)$summary['recovered'])->toBe(1)
            ->and((float)$summary['revenue'])->toBe(40.0);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('keeps the 4.x gap before email 2 when the second reminder delay is no longer than the first', function(int $firstHours, int $secondHours, int $linkHours, int $spareMinutes) {
    $orders = [];

    try {
        $orders['partWay'] = $this->createCart('part.way@example.test', idleMinutes: $firstHours * 60 + 90);

        rebuildLegacyInstall([
            'restoreExpiryHours' => $linkHours,
            'firstReminderDelay' => $firstHours,
            'secondReminderDelay' => $secondHours,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        // 4.x sent reminder 1 half an hour ago, the first delay after the cart was abandoned, and would have sent
        // reminder 2 the second delay after it.
        $firstSentAt = new DateTime('-30 minutes');
        insertLegacyCart($orders['partWay'], ['firstReminder' => true, 'isSent' => true, 'isScheduled' => false, 'dateCreated' => (clone $firstSentAt)->modify("-$firstHours hours"), 'dateLastSent' => Db::prepareDateForDb($firstSentAt), 'recipientKey' => 'part.way@example.test']);

        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $sequence = $plugin->getSequences()->getFallbackSequence();
        $delays = array_map(fn($email) => $email->delayMinutes, $sequence->getEmails());
        $recovery = recoveryForOrder($orders['partWay']);
        $attempts = $recovery->getAttempts();
        $emailTwoDue = (clone $firstSentAt)->modify("+$secondHours hours");

        // `$spareMinutes` is how long the recovery period runs on after email 2 is due, for a new cart and for this one.
        // At 0, email 2 falls at the end of the period, so it's cancelled rather than sent.
        expect($delays)->toBe([$firstHours * 60, $secondHours * 60])
            ->and($sequence->getRecoveryWindowMinutes() - array_sum($delays))->toBe($spareMinutes)
            ->and(array_map(fn(Attempt $attempt) => $attempt->status, $attempts))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED])
            ->and($attempts[1]->dueAt->getTimestamp())->toBe($emailTwoDue->getTimestamp())
            ->and($recovery->expiresAt->getTimestamp() - $attempts[1]->dueAt->getTimestamp())->toBe($spareMinutes * 60);

        // The first run after the upgrade doesn't send email 2 early.
        $before = $this->sentMailCount();
        $plugin->getRecoveries()->run(new DateTime());

        expect($this->sentMailCount() - $before)->toBe(0);

        $plugin->getRecoveries()->run($emailTwoDue);
        $recovery = recoveryForOrder($orders['partWay']);

        expect($this->sentMailCount() - $before)->toBe($spareMinutes > 0 ? 1 : 0)
            ->and($recovery->getAttempts()[1]->status)->toBe($spareMinutes > 0 ? Attempt::STATUS_SENT : Attempt::STATUS_CANCELLED)
            ->and($recovery->endReason)->toBe($spareMinutes > 0 ? null : Recovery::END_EXPIRED);
    } finally {
        restoreFreshInstall($orders);
    }
})->with([
    'equal delays' => [24, 24, 72, 1440],
    'second delay shorter than the first' => [2, 1, 72, 4140],
    // 4.x counted its 48-hour default from each reminder, and the recovery period counts from abandonment.
    'equal delays with 4.x’s default 48-hour links' => [24, 24, 48, 0],
]);

it('imports 4.x carts whose order belongs to a site deleted since', function() {
    $orders = [];
    $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

    try {
        $orders['primary'] = $this->createCart('primary.site@example.test', idleMinutes: 300);
        $orders['deletedSite'] = $this->createCart('deleted.site@example.test', idleMinutes: 300);
        $this->completeOrder($orders['deletedSite']);

        // Commerce keeps an order's site ID when the site is deleted and garbage collection removes its row, so the
        // order points at a site that no longer exists.
        $missingSiteId = (int)(new Query())->from(CraftTable::SITES)->max('id') + 100;
        Db::update(CommerceTable::ORDERS, ['orderSiteId' => $missingSiteId], ['id' => $orders['deletedSite']->id], [], false);

        rebuildLegacyInstall(['pluginName' => 'Abandoned Cart'], true);

        insertLegacyCart($orders['deletedSite'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'dateCreated' => new DateTime('-45 days'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-44 days'))]);
        insertLegacyCart($orders['primary'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'dateCreated' => new DateTime('-40 days'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-39 days'))]);

        upgradeToFive();

        expect(Craft::$app->getDb()->tableExists(Table::CARTS))->toBeFalse()
            ->and(recoveryForOrder($orders['deletedSite']))->not->toBeNull()
            ->and(recoveryForOrder($orders['deletedSite'])->siteId)->toBeNull()
            ->and(recoveryForOrder($orders['primary'])?->siteId)->toBe($primarySiteId);
    } finally {
        if (isset($orders['deletedSite'])) {
            Db::update(CommerceTable::ORDERS, ['orderSiteId' => $primarySiteId], ['id' => $orders['deletedSite']->id], [], false);
        }

        restoreFreshInstall($orders);
    }
});

it('imports the 4.x history once when the upgrade is run again after stopping part-way', function() {
    $orders = [];
    $db = Craft::$app->getDb();
    $projectConfig = Craft::$app->getProjectConfig();

    try {
        $orders['recovered'] = $this->createCart('came.back.retry@example.test', idleMinutes: 300);
        $orders['finished'] = $this->createCart('both.sent.retry@example.test', idleMinutes: 300);
        $orders['newest'] = $this->createCart('newest.retry@example.test', idleMinutes: 300);
        $this->completeOrder($orders['recovered']);

        $legacySettings = ['firstReminderTemplate' => '_emails/cart-first'];
        rebuildLegacyInstall($legacySettings, true);

        $daysAgo = static fn(int $days): DateTime => new DateTime("-$days days");

        foreach (['recovered' => 30, 'finished' => 20, 'newest' => 10] as $key => $days) {
            insertLegacyCart($orders[$key], [
                'firstReminder' => true,
                'secondReminder' => true,
                'isSent' => true,
                'clicked' => $key === 'recovered',
                'isRecovered' => $key === 'recovered',
                'dateCreated' => $daysAgo($days),
                'dateLastSent' => Db::prepareDateForDb($daysAgo($days - 1)),
            ]);
        }

        // The newest cart is imported last, so failing on its customer stops the upgrade after the others are imported,
        // as a deploy timeout or a failing row would.
        AbandonedCart::$plugin->getCustomers()->on(Customers::EVENT_BEFORE_SAVE_CUSTOMER, function(CustomerEvent $event) {
            if ($event->customer->email === 'newest.retry@example.test') {
                throw new RuntimeException('Stopped part-way.');
            }
        });

        expect(fn() => upgradeToFive())->toThrow(MigrationException::class);

        // A new `craft up` process starts with fresh components and schema cache, and without this run's project config
        // changes, which Craft only saves when the request finishes.
        resetPluginComponents();
        $db->getSchema()->refresh();
        $projectConfig->muteEvents = true;
        $projectConfig->remove(EmailTemplates::CONFIG_KEY);
        $projectConfig->set('plugins.abandoned-cart.settings', $legacySettings);
        $projectConfig->muteEvents = false;

        $sequenceAlreadyConverted = $db->tableExists(Table::SEQUENCES) && AbandonedCart::$plugin->getSequences()->getFallbackSequence();
        $savesOnRetry = 0;
        AbandonedCart::$plugin->getEmails()->on(verbb\abandonedcart\services\Emails::EVENT_BEFORE_SAVE_EMAIL, function() use (&$savesOnRetry) {
            $savesOnRetry++;
        });
        upgradeToFive();

        if ($sequenceAlreadyConverted) {
            expect($savesOnRetry)->toBe(0);
        }

        $recoveries = (new Query())->select(['orderId', 'count' => 'COUNT(*)'])->from(Table::RECOVERIES)->groupBy(['orderId'])->pairs();
        $templateUids = (new Query())->select(['uid'])->from(Table::EMAIL_TEMPLATES)->column();
        $templatesInConfig = array_keys((array)$projectConfig->get(EmailTemplates::CONFIG_KEY));
        sort($templateUids);
        sort($templatesInConfig);

        expect($db->tableExists(Table::CARTS))->toBeFalse()
            ->and($recoveries)->toEqual([$orders['recovered']->id => 1, $orders['finished']->id => 1, $orders['newest']->id => 1])
            ->and((int)(new Query())->from(Table::ATTEMPTS)->where(['status' => Attempt::STATUS_SENT])->count())->toBe(6)
            ->and((int)(new Query())->from(Table::ACTIVITIES)->where(['type' => Activities::TYPE_IMPORTED])->count())->toBe(3)
            ->and((int)(new Query())->from(Table::VISITS)->count())->toBe(1)
            ->and(recoveryForOrder($orders['recovered'])?->status)->toBe(Recovery::STATUS_RECOVERED)
            ->and($templateUids)->toHaveCount(2)
            ->and($templatesInConfig)->toBe($templateUids);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('keeps a recovery the 5.0 scheduler enrolled when the upgrade is run again after stopping part-way', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        // PostgreSQL rolls the stopped run back, so there are no 5.0 tables for the scheduler to write to.
        $this->markTestSkipped('Only a stopped MySQL run keeps the 5.0 tables.');
    }

    $orders = [];

    try {
        $orders['finished'] = $this->createCart('both.sent.enrolled@example.test', idleMinutes: 300);
        $orders['newest'] = $this->createCart('newest.enrolled@example.test', idleMinutes: 300);

        rebuildLegacyInstall([], true);

        foreach (['finished' => 20, 'newest' => 10] as $key => $days) {
            insertLegacyCart($orders[$key], [
                'firstReminder' => true,
                'secondReminder' => true,
                'isSent' => true,
                'dateCreated' => new DateTime("-$days days"),
                'dateLastSent' => Db::prepareDateForDb(new DateTime('-' . ($days - 1) . ' days')),
            ]);
        }

        AbandonedCart::$plugin->getCustomers()->on(Customers::EVENT_BEFORE_SAVE_CUSTOMER, function(CustomerEvent $event) {
            if ($event->customer->email === 'newest.enrolled@example.test') {
                throw new RuntimeException('Stopped part-way.');
            }
        });

        expect(fn() => upgradeToFive())->toThrow(MigrationException::class);

        // While the upgrade is pending, a cron job runs the 5.0 scheduler, which enrols the finished cart again and
        // sends email 1.
        $imported = (new Query())->from(Table::RECOVERIES)->where(['orderId' => $orders['finished']->id])->one();
        $emailId = (new Query())->select(['emailId'])->from(Table::ATTEMPTS)->where(['recoveryId' => $imported['id'], 'position' => 1])->scalar();
        $now = Db::prepareDateForDb(new DateTime());

        $db->createCommand()->insert(Table::RECOVERIES, [
            'orderId' => $orders['finished']->id,
            'customerId' => $imported['customerId'],
            'sequenceId' => $imported['sequenceId'],
            'sequenceVersionId' => $imported['sequenceVersionId'],
            'status' => Recovery::STATUS_ACTIVE,
            'attributionWindowMinutes' => $imported['attributionWindowMinutes'],
            'abandonedAt' => Db::prepareDateForDb(new DateTime('-2 hours')),
            'expiresAt' => Db::prepareDateForDb(new DateTime('+2 days')),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], false)->execute();
        $enrolledId = (int)$db->getLastInsertID();

        $db->createCommand()->insert(Table::ATTEMPTS, [
            'recoveryId' => $enrolledId,
            'emailId' => $emailId,
            'position' => 1,
            'status' => Attempt::STATUS_SENT,
            'dueAt' => $now,
            'sentAt' => $now,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], false)->execute();
        $attemptId = (int)$db->getLastInsertID();

        foreach ([Activities::TYPE_ENROLLED => null, Activities::TYPE_SENT => $attemptId] as $type => $activityAttemptId) {
            $db->createCommand()->insert(Table::ACTIVITIES, [
                'recoveryId' => $enrolledId,
                'attemptId' => $activityAttemptId,
                'type' => $type,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ], false)->execute();
        }

        resetPluginComponents();
        $db->getSchema()->refresh();

        upgradeToFive();

        $recoveries = (new Query())->select(['orderId', 'count' => 'COUNT(*)'])->from(Table::RECOVERIES)->groupBy(['orderId'])->pairs();
        $activities = (new Query())->select(['type'])->from(Table::ACTIVITIES)->where(['recoveryId' => $enrolledId])->orderBy(['id' => SORT_ASC])->column();

        expect($db->tableExists(Table::CARTS))->toBeFalse()
            ->and($recoveries)->toEqual([$orders['finished']->id => 2, $orders['newest']->id => 1])
            ->and((new Query())->select(['status'])->from(Table::RECOVERIES)->where(['id' => $enrolledId])->scalar())->toBe(Recovery::STATUS_ACTIVE)
            ->and((new Query())->select(['status'])->from(Table::ATTEMPTS)->where(['recoveryId' => $enrolledId])->column())->toBe([Attempt::STATUS_SENT])
            ->and($activities)->toBe([Activities::TYPE_ENROLLED, Activities::TYPE_SENT])
            ->and((int)(new Query())->from(Table::ACTIVITIES)->where(['type' => Activities::TYPE_IMPORTED])->count())->toBe(2);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('converts the 4.x settings when the upgrade is retried after failing in the control panel updater', function() {
    $orders = [];
    $failingEmail = 'stops.upgrade@example.test';
    $stopUpgrade = static function(CustomerEvent $event) use ($failingEmail): void {
        if ($event->customer->email === $failingEmail) {
            throw new RuntimeException('The upgrade stopped part-way.');
        }
    };

    try {
        $orders['reminded'] = $this->createCart($failingEmail, idleMinutes: 300);

        rebuildLegacyInstall(customLegacySettings(), true);
        insertLegacyCart($orders['reminded'], ['firstReminder' => true, 'isSent' => true, 'dateCreated' => new DateTime('-2 days'), 'dateLastSent' => Db::prepareDateForDb(new DateTime('-1 day'))]);

        // The control panel updater runs migrations through Updates::runMigrations(), which rolls back the database
        // when one fails. Unlike `craft up`, it doesn't discard project config, which is saved as the request ends.
        Event::on(Customers::class, Customers::EVENT_BEFORE_SAVE_CUSTOMER, $stopUpgrade);

        try {
            Craft::$app->getUpdates()->runMigrations(['abandoned-cart']);
            $failed = false;
        } catch (MigrateException) {
            $failed = true;
        } finally {
            Event::off(Customers::class, Customers::EVENT_BEFORE_SAVE_CUSTOMER, $stopUpgrade);
        }

        startRequestAfterFailedUpdate();
        $settingsAfterFailure = Craft::$app->getProjectConfig()->get('plugins.abandoned-cart.settings');

        Craft::$app->getUpdates()->runMigrations(['abandoned-cart']);
        resetPluginComponents();

        expect($failed)->toBeTrue()
            ->and($settingsAfterFailure['firstReminderSubject'] ?? null)->toBe('Hi again');
        expectCustomLegacySettingsConverted();
    } finally {
        restoreFreshInstall($orders);
    }
});

it('converts the 4.x settings when a later plugin fails in the same control panel update', function() {
    try {
        rebuildLegacyInstall(customLegacySettings(), true);

        $plugin = AbandonedCart::$plugin;
        $db = Craft::$app->getDb();
        $projectConfig = Craft::$app->getProjectConfig();

        // As Updates::runMigrations() does when the plugin after this one fails: this plugin's migrations ran and its
        // schema version was recorded, then the whole update is rolled back.
        $transaction = $db->beginTransaction();

        try {
            $plugin->getMigrator()->up();
            Craft::$app->getPlugins()->updatePluginVersionInfo($plugin);
        } finally {
            $transaction->rollBack();
        }

        startRequestAfterFailedUpdate();

        // What the retry reads to decide whether project config already holds the 5.0 templates and settings. The
        // test app doesn't write YAML, so this falls back to the stored config.
        $schemaVersionAfterFailure = $projectConfig->get('plugins.abandoned-cart.schemaVersion', true);
        $settingsAfterFailure = $projectConfig->get('plugins.abandoned-cart.settings');

        Craft::$app->getUpdates()->runMigrations(['abandoned-cart']);
        resetPluginComponents();

        // PostgreSQL rolls back the whole update, so the retry converts the 4.x install again. MySQL kept this
        // plugin's migrations, as it commits them with their DDL, so its retry has nothing left to run.
        if ($db->getIsPgsql()) {
            expect($schemaVersionAfterFailure)->toBe('2.3.0')
                ->and($settingsAfterFailure['firstReminderSubject'] ?? null)->toBe('Hi again');
        } else {
            expect($schemaVersionAfterFailure)->toBe($plugin->schemaVersion);
        }

        expect($projectConfig->get('plugins.abandoned-cart.schemaVersion'))->toBe($plugin->schemaVersion);
        expectCustomLegacySettingsConverted();
    } finally {
        restoreFreshInstall([]);
    }
});

it('finishes an upgrade that stopped part-way in a release without the newer sequence column', function() {
    $db = Craft::$app->getDb();

    try {
        rebuildLegacyInstall([], true);

        // MySQL keeps the tables that the update created before it stopped.
        $install = new Install(['compact' => true]);
        $install->createTables();
        $install->createIndexes();
        $install->addForeignKeys();
        $db->createCommand()->dropColumn(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes')->execute();

        upgradeToFive();

        expect($db->tableExists(Table::CARTS))->toBeFalse()
            ->and($db->columnExists(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes'))->toBeTrue()
            ->and(AbandonedCart::$plugin->getSequences()->getFallbackSequence())->not->toBeNull();
    } finally {
        restoreFreshInstall([]);
    }
});

it('runs safely on a fresh 5.0 install', function() {
    $sequences = count(AbandonedCart::$plugin->getSequences()->getAllSequences());

    expect((new verbb\abandonedcart\migrations\m261106_000000_upgrade_to_5())->safeUp())->toBeTrue()
        ->and(AbandonedCart::$plugin->getSequences()->getAllSequences())->toHaveCount($sequences);
});

it('caps a 4.x configuration file maxEnrollmentsPerRun above 1000 instead of stopping the upgrade', function() {
    // 4.x accepted any value in config/abandoned-cart.php and used at most 1000. 5.0's settings reject more than 1000.
    $configFile = Craft::$app->getPath()->getConfigPath() . '/abandoned-cart.php';
    $original = file_exists($configFile) ? file_get_contents($configFile) : null;

    try {
        rebuildLegacyInstall([
            'pluginName' => 'Abandoned Carts',
            'restoreExpiryHours' => 48,
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 12,
            'maxEnrollmentsPerRun' => 100,
            'recoveryUrl' => 'shop/cart',
            'blacklist' => '',
        ], true);
        file_put_contents($configFile, "<?php\n\nreturn ['maxEnrollmentsPerRun' => 2000];\n");

        upgradeToFive();

        $applied = (new Query())->from(CraftTable::MIGRATIONS)->where(['track' => 'plugin:abandoned-cart', 'name' => 'm261106_000000_upgrade_to_5'])->exists();

        expect($applied)->toBeTrue()
            ->and(Craft::$app->getProjectConfig()->get('plugins.abandoned-cart.settings.maxEnrollmentsPerRun'))->toBe(1000)
            ->and(AbandonedCart::$plugin->getSettings()->maxEnrollmentsPerRun)->toBe(1000);
    } finally {
        if ($original !== null) {
            file_put_contents($configFile, $original);
        } else {
            @unlink($configFile);
        }

        restoreFreshInstall([]);
    }
});

it('links the 4.x reminder templates on an environment that receives the upgrade through project config', function() {
    $projectConfig = Craft::$app->getProjectConfig();

    // Stands in for the incoming project config YAML, which Craft reads into its external config.
    $setIncomingConfig = static function(?array $config) use ($projectConfig): void {
        (function() use ($config): void {
            $this->_externalConfig = $config === null ? null : Craft::createObject(craft\models\ReadOnlyProjectConfigData::class, [
                'data' => $config,
                'projectConfig' => $this,
            ]);
        })->call($projectConfig);
    };

    // A path no other test converts, so its template can't already be in Craft's loaded config.
    $settings = [
        'firstReminderTemplate' => '_emails/second-environment',
        'secondReminderTemplate' => 'abandoned-cart/emails/second',
        'disableSecondReminder' => false,
        'blacklist' => '',
    ];

    try {
        // The environment that upgrades first converts the templates and writes them to project config, along with
        // the new schema version Craft records once the migrations have run.
        rebuildLegacyInstall($settings, true);
        upgradeToFive();
        $incoming = $projectConfig->get();
        $incoming['plugins']['abandoned-cart']['schemaVersion'] = AbandonedCart::$plugin->schemaVersion;

        // Another environment with the same 4.x data runs the migrations with that config incoming, as `craft up`
        // does, then applies the incoming email templates. Unlike `craft up`, it doesn't save and reset the project
        // config between the two steps, so the apply may skip paths the migration already committed.
        rebuildLegacyInstall($settings, true);
        $setIncomingConfig($incoming);
        upgradeToFive();
        $projectConfig->applyConfigChanges(array_merge($projectConfig->get(), ['abandoned-cart' => $incoming['abandoned-cart']]));
        resetPluginComponents();

        $plugin = AbandonedCart::$plugin;
        $emails = $plugin->getSequences()->getFallbackSequence()->getEmails();
        $template = $emails[0]->emailTemplateId ? $plugin->getEmailTemplates()->getTemplateById((int)$emails[0]->emailTemplateId) : null;

        expect($template?->handle)->toBe('reminder1from4x')
            ->and($template?->htmlTemplate)->toBe('_emails/second-environment')
            ->and($emails[1]->emailTemplateId)->toBeNull()
            ->and($plugin->getEmailTemplates()->getAllTemplates())->toHaveCount(2);
    } finally {
        $setIncomingConfig(null);
        restoreFreshInstall([]);
    }
});

it('preserves and delivers long 4.x reminder subjects, including their Twig', function() {
    $orders = [];
    $firstPrefix = str_repeat('Your first cart reminder. ', 12);
    $secondPrefix = str_repeat('Your final cart reminder. ', 12);
    $subjects = [$firstPrefix . 'Order {{ order.id }}', $secondPrefix . 'Order {{ order.id }}'];

    try {
        rebuildLegacyInstall([
            'firstReminderSubject' => $subjects[0],
            'secondReminderSubject' => $subjects[1],
            'firstReminderDelay' => 1,
            'secondReminderDelay' => 2,
        ], true);
        upgradeToFive();

        $plugin = AbandonedCart::$plugin;
        $sequence = $this->turnOn($plugin->getSequences()->getFallbackSequence());
        expect(array_map(fn($email) => $email->subject, $sequence->getEmails()))->toBe($subjects);

        $orders[] = $order = $this->createCart('long.subject@example.test', idleMinutes: 90);
        $before = $this->sentMailCount();
        $plugin->getRecoveries()->run();
        $plugin->getRecoveries()->run(new DateTime('+2 hours'));
        $attempts = recoveryForOrder($order)->getAttempts();
        expect($this->sentMailCount())->toBe($before + 2)
            ->and(array_map(fn($attempt) => $attempt->status, $attempts))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT])
            ->and(array_map(fn($attempt) => $attempt->subject, $attempts))->toBe([$firstPrefix . 'Order ' . $order->id, $secondPrefix . 'Order ' . $order->id]);
    } finally {
        restoreFreshInstall($orders);
    }
});

it('rolls back the first email when a listener stops the second during conversion', function() {
    $plugin = AbandonedCart::$plugin;
    $first = str_repeat('Your first cart reminder. ', 12) . 'Order {{ order.id }}';
    $second = str_repeat('Your last cart reminder. ', 12) . 'Order {{ order.id }}';
    $footer = ' [module footer]';
    $firstTransaction = null;
    $interrupt = true;
    rebuildLegacyInstall(['firstReminderSubject' => $first, 'secondReminderSubject' => $second], true);
    $handler = function($event) use ($first, $second, $footer, &$firstTransaction, &$interrupt) {
        if ($event->email->subject === $first) {
            $firstTransaction ??= Craft::$app->getDb()->getMasterPdo()->inTransaction();
            $event->email->message .= $footer;
        }
        if ($event->email->subject === $second && $interrupt) {
            throw new RuntimeException('Simulated module interruption at email two');
        }
    };
    $class = verbb\abandonedcart\services\Emails::class;
    $name = $class::EVENT_BEFORE_SAVE_EMAIL;
    Event::on($class, $name, $handler);
    try {
        expect(fn() => upgradeToFive())->toThrow(MigrationException::class);
        startRequestAfterFailedUpdate();
        $existing = Craft::$app->getDb()->tableExists(Table::SEQUENCES) ? $plugin->getSequences()->getFallbackSequence() : null;
        $footersAfterFailure = $existing ? substr_count((string)$existing->getEmails()[0]->message, $footer) : 0;
        $interrupt = false;
        upgradeToFive();
        $emails = $plugin->getSequences()->getFallbackSequence()->getEmails();
        $footersAfterRetry = substr_count((string)$emails[0]->message, $footer);
        $subjectsMatch = array_map(fn($email) => $email->subject, $emails) === [$first, $second];
        expect($firstTransaction)->toBeTrue()->and($footersAfterFailure)->toBe(0)->and($footersAfterRetry)->toBe(1)->and($subjectsMatch)->toBeTrue();
    } finally {
        Event::off($class, $name, $handler);
        restoreFreshInstall([]);
    }
});
