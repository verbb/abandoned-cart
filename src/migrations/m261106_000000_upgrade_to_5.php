<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\models\Settings;
use verbb\abandonedcart\services\Activities;
use verbb\abandonedcart\services\EmailTemplates;

use Craft;
use craft\db\Connection;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use DateTime;
use DateTimeZone;
use RuntimeException;
use Throwable;

use craft\commerce\db\Table as CommerceTable;

/**
 * Converts a 4.x install (Abandoned Cart 3.x on Craft 4, or 4.x on Craft 5) to 5.0.
 *
 * The 4.x settings become the default sequence, email templates, Do Not Email statuses and the 5.0 settings,
 * and the 4.x reminder history is imported, so the Overview and customer history start with what 4.x sent.
 */
class m261106_000000_upgrade_to_5 extends Migration
{
    // Constants
    // =========================================================================

    public const BUNDLED_FIRST_TEMPLATE = 'abandoned-cart/emails/first';
    public const BUNDLED_SECOND_TEMPLATE = 'abandoned-cart/emails/second';

    private const RESUME_REMINDER = 'upgradeResumeReminder';

    // 4.x defaults, used where a 4.x setting was never saved.
    private const LEGACY_DEFAULTS = [
        'restoreExpiryHours' => 48,
        'firstReminderDelay' => 1,
        'secondReminderDelay' => 12,
        'recipientCooldownHours' => 24,
        'staleRecordRetentionDays' => 90,
        'maxEnrollmentsPerRun' => 100,
        'firstReminderTemplate' => self::BUNDLED_FIRST_TEMPLATE,
        'secondReminderTemplate' => self::BUNDLED_SECOND_TEMPLATE,
        'firstReminderSubject' => 'You‘ve left some items in your cart',
        'secondReminderSubject' => 'Your items are still waiting - don‘t miss out',
        'recoveryUrl' => 'shop/cart',
        'disableSecondReminder' => false,
        'previousOrderRequired' => false,
        'blacklist' => null,
        'discountCode' => null,
    ];

    // A store counts as sending when 4.x sent a reminder this recently.
    private const SENDING_WITHIN_DAYS = 30;


    // Properties
    // =========================================================================

    private array $_legacy = [];
    private DateTime $_now;


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // A fresh 5.0 install creates everything itself and has nothing to convert.
        if (!$this->db->tableExists(Table::CARTS) && $this->db->tableExists(Table::SEQUENCES)) {
            return true;
        }

        $this->_now = new DateTime('now', new DateTimeZone('UTC'));
        $projectConfig = Craft::$app->getProjectConfig();

        // Read the 4.x settings before anything writes the 5.0 ones. On an environment that receives this upgrade
        // through project config, Craft's stored config still holds the 4.x settings while migrations run.
        // Values in config/abandoned-cart.php took precedence over the control panel in 4.x, so they win here too.
        $notNull = static fn($value): bool => $value !== null;
        $fileConfig = Craft::$app->getConfig()->getConfigFromFile('abandoned-cart');
        $fileConfig = is_array($fileConfig) ? $fileConfig : [];
        $this->_legacy = array_merge(
            self::LEGACY_DEFAULTS,
            array_filter((array)($projectConfig->get('plugins.abandoned-cart.settings') ?? []), $notNull),
            array_filter($fileConfig, $notNull),
        );

        if (!$this->db->tableExists(Table::SEQUENCES)) {
            $install = new Install(['db' => $this->db]);
            $install->createTables();
            $install->createIndexes();
            $install->addForeignKeys();
        } else {
            // Tables left by an update that stopped in an earlier release don't have this column, which reading a
            // sequence needs.
            (new m261224_000000_sequence_start_abandoned_after(['db' => $this->db]))->safeUp();

            // MySQL keeps tables and preset emails when an old update fails at the 255-character limit. Remember
            // the unfinished reminder before widening the columns, so even another interrupted retry can resume it.
            $existing = AbandonedCart::$plugin->getSequences()->getFallbackSequence();

            if ($existing && $this->db->getTableSchema(Table::EMAILS)->getColumn('subject')->size === 255) {
                $lastPosition = $this->_legacyBool('disableSecondReminder') ? 1 : 2;

                foreach ($existing->getEmails() as $email) {
                    if ($email->position > $lastPosition) {
                        continue;
                    }

                    $key = $email->position === 1 ? 'firstReminderSubject' : 'secondReminderSubject';

                    if (mb_strlen($this->_legacyEnvString($key) ?? '') > 255) {
                        AbandonedCart::$plugin->getState()->set(self::RESUME_REMINDER, $email->position);

                        break;
                    }
                }
            }

            (new m261211_000000_reminder_subjects(['db' => $this->db]))->safeUp();
        }

        // Project config changes are only made once: where the incoming config already has 5.0, it brings the
        // templates and settings with it.
        $configIsCurrent = version_compare((string)$projectConfig->get('plugins.abandoned-cart.schemaVersion', true), '5.0.0', '>=');

        // Both branches can change project config: the incoming templates are applied below, so a failed update
        // puts them back too.
        $this->_restoreConfigOnRollback();

        if ($configIsCurrent) {
            // Craft only applies incoming config after migrations, so the templates are applied now for the default
            // sequence's emails to link to below. Each one is applied by UID so it reaches the template handler.
            foreach (array_keys((array)$projectConfig->get(EmailTemplates::CONFIG_KEY, true)) as $uid) {
                $projectConfig->processConfigChanges(EmailTemplates::CONFIG_KEY . '.' . $uid, true);
            }
        } else {
            $this->_createEmailTemplates();
            $this->_saveSettings();
        }

        // The sequence is switched on with the Abandoned After the store will run with, worked out as Craft does when it
        // loads the plugin. Incoming project config is only applied after migrations, and saving the converted settings
        // replaced the configuration file's value in memory.
        $settings = new Settings();
        $settings->setAttributes(array_merge((array)$projectConfig->get('plugins.abandoned-cart.settings', $configIsCurrent), $fileConfig), false);
        AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = $settings->abandonedAfterMinutes;

        $sequence = $this->_convertSequence();
        $this->_convertBlocklist();

        if ($this->db->tableExists(Table::CARTS)) {
            $this->_importHistory($sequence);
            $this->dropTable(Table::CARTS);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261106_000000_upgrade_to_5 cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * When an update fails, Craft's control panel updater rolls back the database but still saves the project config
     * changes, unlike `craft up`. The next attempt would then read the 5.0 settings this one saved as the 4.x ones, and
     * create a second default email template. If the update is rolled back before this migration is recorded, the 4.x
     * settings are put back, and so are the email templates if their rows went with the rollback. MySQL keeps the
     * tables and template rows it created. The updater also records the plugin's schema version inside the same
     * transaction, so when a later plugin's migration fails, that is put back too, or the next attempt would take the
     * project config as already converted and skip the templates and settings.
     */
    private function _restoreConfigOnRollback(): void
    {
        $db = $this->db;
        $projectConfig = Craft::$app->getProjectConfig();
        $previous = [
            'plugins.abandoned-cart.schemaVersion' => $projectConfig->get('plugins.abandoned-cart.schemaVersion'),
            'plugins.abandoned-cart.settings' => $projectConfig->get('plugins.abandoned-cart.settings'),
            EmailTemplates::CONFIG_KEY => $projectConfig->get(EmailTemplates::CONFIG_KEY),
        ];
        $onCommit = null;
        $onRollback = null;

        // Only the outermost transaction triggers these: the updater's around all its migrations, or this migration's.
        $detach = static function() use ($db, &$onCommit, &$onRollback): void {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
        };

        $onCommit = $detach;
        $onRollback = static function() use ($db, $projectConfig, $previous, $detach): void {
            $detach();

            // This migration was recorded and kept (MySQL commits it with the DDL), so a later migration in the same
            // update failed, and the retry won't run it again.
            if (AbandonedCart::$plugin->getMigrator()->hasRun('m261106_000000_upgrade_to_5')) {
                return;
            }

            // Keep the templates this attempt added while their rows are still there to match them, as on MySQL.
            $added = array_diff(
                array_keys((array)$projectConfig->get(EmailTemplates::CONFIG_KEY)),
                array_keys((array)$previous[EmailTemplates::CONFIG_KEY]),
            );
            $rows = $db->tableExists(Table::EMAIL_TEMPLATES, true)
                ? (int)(new Query())->from(Table::EMAIL_TEMPLATES)->where(['uid' => $added])->count('*', $db)
                : 0;

            if ($rows === count($added)) {
                unset($previous[EmailTemplates::CONFIG_KEY]);
            }

            // Muted, as the rollback already put the database back to match these values.
            $muteEvents = $projectConfig->muteEvents;
            $projectConfig->muteEvents = true;

            try {
                foreach ($previous as $path => $value) {
                    $projectConfig->set($path, $value, 'Restore the 4.x settings after a failed upgrade');
                }
            } finally {
                $projectConfig->muteEvents = $muteEvents;
            }
        };

        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
    }

    private function _legacyInt(string $key): int
    {
        return max(0, (int)App::parseEnv((string)$this->_legacy[$key]));
    }

    private function _legacyBool(string $key): bool
    {
        return (bool)App::parseBooleanEnv($this->_legacy[$key]);
    }

    private function _legacyString(string $key): ?string
    {
        $value = trim((string)($this->_legacy[$key] ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * A 4.x text setting with any environment variable or alias resolved, as 4.x's settings getters did when sending.
     * 5.0 doesn't resolve them in email subjects or discount codes, so these take the value on the environment running
     * the upgrade. Settings 5.0 resolves itself, such as the return URL, keep the reference through `_legacyString()`.
     */
    private function _legacyEnvString(string $key): ?string
    {
        $value = trim((string)App::parseEnv($this->_legacyString($key)));

        return $value !== '' ? $value : null;
    }

    /**
     * The file a 4.x template setting pointed at, or null for a bundled or empty one. 4.x resolved environment
     * variables and aliases in template paths, and 5.0 renders an email template's path as saved, so the template
     * gets the resolved path. Its UID still comes from the saved 4.x value, which every environment shares.
     */
    private function _customTemplatePath(?string $path): ?string
    {
        $path = trim((string)App::parseEnv($path));

        return $path !== '' && !in_array($path, [self::BUNDLED_FIRST_TEMPLATE, self::BUNDLED_SECOND_TEMPLATE], true) ? $path : null;
    }

    /**
     * Email 1's wait after the cart is abandoned, and email 2's wait after email 1. Both 4.x delays were documented
     * as hours after the cart was abandoned, and both versions mark a cart abandoned after an hour without activity.
     *
     * 4.x actually queued the second reminder on a later pass, once the first had gone, so it arrived the second delay
     * after the first reminder. A second delay no longer than the first only works that way, so it keeps that gap
     * rather than sending both emails at once.
     */
    private function _delays(): array
    {
        $first = $this->_legacyInt('firstReminderDelay') * 60;
        $second = $this->_legacyInt('secondReminderDelay') * 60;

        return [$first, $second > $first ? $second - $first : $second];
    }

    private function _templateUid(string $path): string
    {
        // Stable, so every environment that runs this upgrade agrees on the template.
        $hash = md5('abandoned-cart-4x-template:' . $path);

        return sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    private function _createEmailTemplates(): void
    {
        $emailTemplates = AbandonedCart::$plugin->getEmailTemplates();

        // On MySQL, a `craft up` that stopped part-way keeps the templates it created, but not their project config,
        // which it resets when a migration fails. Saving them again puts them back in project config, and changes
        // nothing where they're already there.
        $template = $emailTemplates->getDefaultTemplate() ?? new EmailTemplate(['name' => Craft::t('abandoned-cart', 'Default'), 'handle' => 'default', 'isDefault' => true]);

        if (!$emailTemplates->saveTemplate($template)) {
            throw new RuntimeException('Unable to create the default email template: ' . implode(' ', $template->getFirstErrors()));
        }

        // A custom 4.x template keeps working as an email template that points at it.
        foreach ($this->_customTemplatePaths() as $position => $path) {
            $uid = $this->_templateUid($path);

            $template = new EmailTemplate([
                'name' => Craft::t('abandoned-cart', '4.x Reminder {position}', ['position' => $position]),
                'handle' => StringHelper::toHandle('reminder' . $position . 'From4x'),
                'htmlTemplate' => $this->_customTemplatePath($path),
            ]);

            $projectConfig = Craft::$app->getProjectConfig();
            $template->uid = $uid;
            $template->sortOrder = $position + 1;
            $projectConfig->set(EmailTemplates::CONFIG_KEY . '.' . $uid, $template->getConfig(), 'Convert the 4.x reminder templates');
        }
    }

    /**
     * Custom (not bundled) 4.x template paths, by reminder position. Two reminders sharing a path share a template.
     */
    private function _customTemplatePaths(): array
    {
        $paths = [];
        $first = $this->_legacyString('firstReminderTemplate');
        $second = $this->_legacyString('secondReminderTemplate');

        if ($this->_customTemplatePath($first)) {
            $paths[1] = $first;
        }

        if (!$this->_legacyBool('disableSecondReminder') && $this->_customTemplatePath($second) && $second !== $first) {
            $paths[2] = $second;
        }

        return $paths;
    }

    private function _templateIdForPath(?string $path): ?int
    {
        if (!$this->_customTemplatePath($path)) {
            return null;
        }

        $id = Db::idByUid(Table::EMAIL_TEMPLATES, $this->_templateUid($path));

        return $id ? (int)$id : null;
    }

    private function _saveSettings(): void
    {
        $plugin = AbandonedCart::$plugin;
        $settings = new Settings();
        $settings->pluginName = $this->_legacyString('pluginName') ?? $settings->pluginName;
        $settings->returnUrl = $this->_legacyString('recoveryUrl') ?? $settings->returnUrl;
        // A variable that isn't set where the upgrade runs gives 0, and project config takes these to every environment.
        $settings->recoveryWindowMinutes = ($this->_legacyInt('restoreExpiryHours') ?: self::LEGACY_DEFAULTS['restoreExpiryHours']) * 60;
        $settings->contactLimitMinutes = ($this->_legacyInt('recipientCooldownHours') ?: self::LEGACY_DEFAULTS['recipientCooldownHours']) * 60;
        $settings->returningCustomersOnly = $this->_legacyBool('previousOrderRequired');
        $settings->passKey = $this->_legacyString('passKey');
        $settings->blockedDomains = $this->_blocklist()['domains'];

        // 4.x accepted any value in the configuration file and used at most 1000, which is also 5.0's maximum.
        $settings->maxEnrollmentsPerRun = min(1000, $this->_legacyInt('maxEnrollmentsPerRun') ?: self::LEGACY_DEFAULTS['maxEnrollmentsPerRun']);

        // 4.x kept unfinished carts for 90 days by default. A changed value carries over; the default gives way to 5.0's.
        $retention = $this->_legacyInt('staleRecordRetentionDays') ?: self::LEGACY_DEFAULTS['staleRecordRetentionDays'];

        if ($retention !== self::LEGACY_DEFAULTS['staleRecordRetentionDays']) {
            $settings->historyRetentionDays = max(Settings::MIN_HISTORY_RETENTION_DAYS, $retention);
        }

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray())) {
            throw new RuntimeException('Unable to save the converted settings: ' . implode(' ', $plugin->getSettings()->getFirstErrors()));
        }
    }

    private function _blocklist(): array
    {
        $items = App::parseEnv((string)($this->_legacy['blacklist'] ?? ''));
        $items = array_filter(array_map(static fn(string $item): string => mb_strtolower(trim($item)), explode(',', $items)));
        $addresses = [];
        $domains = [];

        foreach (array_unique($items) as $item) {
            if (str_starts_with($item, '@')) {
                $domains[] = substr($item, 1);
            } elseif (str_contains($item, '@')) {
                $addresses[] = $item;
            } else {
                $domains[] = $item;
            }
        }

        return ['addresses' => $addresses, 'domains' => array_values(array_unique(array_filter($domains)))];
    }

    private function _convertBlocklist(): void
    {
        $customers = AbandonedCart::$plugin->getCustomers();

        foreach ($this->_blocklist()['addresses'] as $address) {
            if (!Customer::isValidEmail($address)) {
                continue;
            }

            $customer = $customers->getOrCreateCustomer($address, $customers->getUserIdByEmail($address));

            if ($customer->status !== Customer::STATUS_DO_NOT_EMAIL) {
                $customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_UPGRADE, Craft::t('abandoned-cart', 'On the 4.x blocklist'));
            }
        }
    }

    private function _convertSequence(): Sequence
    {
        $pdo = $this->db->getMasterPdo();

        if (!$this->db->getTransaction() || $pdo->inTransaction()) {
            return $this->db->transaction(fn() => $this->_createSequence());
        }

        // MySQL committed the migration’s outer transaction when it created or widened the tables. Yii still sees
        // that transaction, so a nested Yii transaction cannot start one. Keep the email saves and retry marker atomic.
        $pdo->beginTransaction();

        try {
            $sequence = $this->_createSequence();
            $pdo->commit();

            return $sequence;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    private function _createSequence(): Sequence
    {
        $plugin = AbandonedCart::$plugin;
        $sequences = $plugin->getSequences();
        $emails = $plugin->getEmails();

        $sequence = $sequences->getFallbackSequence();
        $resumeAt = $plugin->getState()->get(self::RESUME_REMINDER);

        if ($sequence && $resumeAt === null) {
            return $sequence;
        }

        $sequence ??= $sequences->createFallbackSequence();
        [$firstDelay, $secondDelay] = $this->_delays();
        $discount = $this->_legacyEnvString('discountCode');
        $positions = $this->_legacyBool('disableSecondReminder') ? 1 : 2;
        $settings = [
            1 => ['delay' => $firstDelay, 'subject' => $this->_legacyEnvString('firstReminderSubject'), 'template' => $this->_legacyString('firstReminderTemplate')],
            2 => ['delay' => $secondDelay, 'subject' => $this->_legacyEnvString('secondReminderSubject'), 'template' => $this->_legacyString('secondReminderTemplate')],
        ];

        // Removing from the end keeps positions stable.
        foreach (array_reverse($emails->getEmailsBySequenceId($sequence->id)) as $email) {
            if ($email->position > $positions) {
                $emails->deleteEmail($email);
            }
        }

        foreach ($emails->getEmailsBySequenceId($sequence->id) as $email) {
            if ($resumeAt !== null && $email->position < $resumeAt) {
                continue;
            }

            $config = $settings[$email->position];
            $email->delayMinutes = $config['delay'];
            $email->subject = $config['subject'] ?? $email->subject;
            $email->discountCode = $discount;
            $email->emailTemplateId = $this->_templateIdForPath($config['template']);

            if (!$emails->saveEmail($email)) {
                throw new RuntimeException('Unable to convert reminder ' . $email->position . ': ' . implode(' ', $email->getFirstErrors()));
            }
        }

        // A store that was sending keeps sending; enrolment starts now, so older carts aren't swept in.
        if ($this->_wasSending()) {
            $sequence = $sequences->getSequenceById($sequence->id);
            $sequence->enabled = true;

            if (!$sequences->saveSequence($sequence)) {
                throw new RuntimeException('Unable to turn on the default sequence: ' . implode(' ', $sequence->getFirstErrors()));
            }
        }

        if ($resumeAt !== null) {
            Db::delete(Table::STATE, ['name' => self::RESUME_REMINDER]);
        }

        return $sequences->getSequenceById($sequence->id);
    }

    private function _wasSending(): bool
    {
        if (!$this->db->tableExists(Table::CARTS)) {
            return false;
        }

        $since = Db::prepareDateForDb((clone $this->_now)->modify('-' . self::SENDING_WITHIN_DAYS . ' days'));

        return (new Query())
            ->from([Table::CARTS])
            ->where(['or', ['firstReminder' => true], ['secondReminder' => true], ['isSent' => true]])
            ->andWhere(['or', ['>=', 'dateLastSent', $since], ['and', ['dateLastSent' => null], ['>=', 'dateUpdated', $since]]])
            ->exists($this->db);
    }

    private function _importHistory(Sequence $sequence): void
    {
        $plugin = AbandonedCart::$plugin;
        $settings = $plugin->getSettings();
        $customers = $plugin->getCustomers();
        $emails = [];

        foreach ($plugin->getEmails()->getEmailsBySequenceId($sequence->id) as $email) {
            $emails[$email->position] = $email;
        }

        $versionId = $plugin->getSequences()->getCurrentVersionId($sequence);
        [$firstDelay, $secondDelay] = $this->_delays();
        $hasSecond = isset($emails[2]);
        $recoveryWindow = $this->_legacyInt('restoreExpiryHours') * 60 ?: $settings->recoveryWindowMinutes;
        $attributionWindow = $settings->attributionWindowMinutes;
        $sentTrackedFrom = $this->_sentTrackedFrom();

        // The recovery left active for each customer so far, by customer ID.
        $activeByCustomer = [];

        $rows = (new Query())
            ->select([
                'carts.*',
                'orderEmail' => 'orders.email',
                'orders.isCompleted',
                'orders.dateOrdered',
                'orders.totalPrice',
                'orders.currency',
                'orderSiteId' => 'sites.id',
                'orders.customerId',
                'orders.number',
                'orders.reference',
                'orders.couponCode',
            ])
            ->from(['carts' => Table::CARTS])
            ->innerJoin(['orders' => CommerceTable::ORDERS], '[[orders.id]] = [[carts.orderId]]')
            // Commerce doesn't constrain an order's site, so an order keeps the ID of a site that garbage collection has
            // since removed. Joining the sites table imports that cart with no site, as the recovery's foreign key does
            // when a site is removed after the upgrade.
            ->leftJoin(['sites' => CraftTable::SITES], '[[sites.id]] = [[orders.orderSiteId]]')
            ->where(['or', ['carts.firstReminder' => true], ['carts.secondReminder' => true], ['carts.isRecovered' => true]])
            ->orderBy(['carts.dateCreated' => SORT_ASC, 'carts.id' => SORT_ASC]);

        // Only a retry finds any history. On MySQL, creating the 5.0 tables commits the migration's transaction, so a
        // run that stopped part-way (a deploy timeout, a killed process or a failing row) keeps the carts it imported.
        // Removing the recoveries for the carts read here, with their attempts, activities and visits, imports each cart
        // once. Recoveries the 5.0 scheduler enrolled in the meantime (from a cron job while the upgrade was pending)
        // are kept, as they would be after an upgrade that finished.
        if ((new Query())->from([Table::RECOVERIES])->exists($this->db)) {
            $enrolled = (new Query())->select(['recoveryId'])->from([Table::ACTIVITIES])->where(['type' => Activities::TYPE_ENROLLED]);

            $this->delete(Table::RECOVERIES, [
                'and',
                ['orderId' => (clone $rows)->select(['carts.orderId'])->orderBy([])],
                ['not in', 'id', $enrolled],
            ]);
        }

        foreach ($rows->all($this->db) as $row) {
            $email = trim((string)($row['email'] ?: $row['orderEmail']));

            if (!Customer::isValidEmail($email)) {
                continue;
            }

            $customer = $customers->getOrCreateCustomer($email, $row['customerId'] ? (int)$row['customerId'] : null);
            $abandonedAt = $this->_date($row['dateCreated']);
            $lastSent = $row['dateLastSent'] ? $this->_date($row['dateLastSent']) : null;

            // 4.x marked a reminder before sending it and set `isSent` only once one went out, so a reminder that was
            // cancelled or failed isn't imported as sent. Carts from before 4.x recorded `isSent` keep every marked reminder.
            $wasSent = $row['isSent'] || !$sentTrackedFrom || $abandonedAt < $sentTrackedFrom;
            $claimedUnsent = !$wasSent && ($row['firstReminder'] || $row['secondReminder']);
            $sentFirst = $wasSent && $row['firstReminder'];
            $sentSecond = $wasSent && $row['secondReminder'];

            // 4.x only kept when the latest reminder went, so the first one's time is estimated when both went.
            $firstSentAt = $sentFirst ? (($sentSecond ? null : $lastSent) ?? (clone $abandonedAt)->modify("+$firstDelay minutes")) : null;
            $secondSentAt = $sentSecond ? ($lastSent ?? (clone ($firstSentAt ?? $abandonedAt))->modify("+$secondDelay minutes")) : null;
            $lastSentAt = $secondSentAt ?? $firstSentAt;

            $orderedAt = $row['isCompleted'] && $row['dateOrdered'] ? $this->_date($row['dateOrdered']) : null;
            $expiresAt = (clone $abandonedAt)->modify("+$recoveryWindow minutes");
            $status = Recovery::STATUS_ENDED;
            $endReason = null;
            $endedAt = null;

            if ($orderedAt) {
                $inWindow = $lastSentAt && $orderedAt >= $lastSentAt && $orderedAt <= (clone $lastSentAt)->modify("+$attributionWindow minutes");

                // 4.x marked a cart recovered whenever its order was completed. One whose reminders were marked but never
                // went out wasn't recovered by an email, so it ends as ordered before any email.
                if (($row['isRecovered'] && !$claimedUnsent) || $inWindow) {
                    $status = Recovery::STATUS_RECOVERED;
                } else {
                    $endReason = $lastSentAt ? Recovery::END_COMPLETED_OUTSIDE_WINDOW : Recovery::END_COMPLETED_BEFORE_EMAIL;
                    $endedAt = $orderedAt;
                }
            } elseif ($sentFirst && !$sentSecond && $hasSecond && $expiresAt > $this->_now) {
                // Part-way through 4.x: email 2 follows on, timed from the 4.x reminder.
                $status = Recovery::STATUS_ACTIVE;
            } else {
                // 4.x didn't record why its reminders stopped before the last one, so that outcome stays marked as imported
                // rather than guessed, and the Overview leaves it out of the reasons carts didn't recover.
                $endReason = ($sentSecond || ($sentFirst && !$hasSecond)) ? Recovery::END_FINISHED : Recovery::END_IMPORTED;
                $endedAt = min($this->_now, $expiresAt);
            }

            $this->insert(Table::RECOVERIES, [
                'orderId' => (int)$row['orderId'],
                'customerId' => $customer->id,
                'siteId' => $row['orderSiteId'] ? (int)$row['orderSiteId'] : null,
                'sequenceId' => $sequence->id,
                'sequenceVersionId' => $versionId,
                'status' => $status,
                'endReason' => $endReason,
                'cartTotal' => (float)$row['totalPrice'],
                'currency' => $row['currency'],
                'attributionWindowMinutes' => $attributionWindow,
                'abandonedAt' => Db::prepareDateForDb($abandonedAt),
                'expiresAt' => Db::prepareDateForDb($expiresAt),
                'endedAt' => $endedAt ? Db::prepareDateForDb($endedAt) : null,
                'recoveredAt' => $status === Recovery::STATUS_RECOVERED ? Db::prepareDateForDb($orderedAt) : null,
                'clickedBeforeOrder' => $status === Recovery::STATUS_RECOVERED && $row['clicked'],
                'orderTotal' => $status === Recovery::STATUS_RECOVERED ? (float)$row['totalPrice'] : null,
                'couponCode' => $status === Recovery::STATUS_RECOVERED ? ($row['couponCode'] ?: null) : null,
                'dateCreated' => Db::prepareDateForDb($abandonedAt),
                'dateUpdated' => Db::prepareDateForDb($this->_now),
                'uid' => StringHelper::UUID(),
            ], false);
            $recoveryId = (int)$this->db->getLastInsertID();

            $this->_activity($recoveryId, Activities::TYPE_IMPORTED, $abandonedAt);

            $attemptIds = [];

            foreach ([1 => $firstSentAt, 2 => $secondSentAt] as $position => $sentAt) {
                if (!isset($emails[$position])) {
                    continue;
                }

                if ($sentAt) {
                    $attemptIds[$position] = $this->_attempt($recoveryId, $emails[$position], Attempt::STATUS_SENT, $sentAt, $sentAt);
                    $this->_activity($recoveryId, Activities::TYPE_SENT, $sentAt, $attemptIds[$position], ['position' => $position, 'subject' => $emails[$position]->subject]);
                } elseif ($status === Recovery::STATUS_ACTIVE) {
                    $this->_attempt($recoveryId, $emails[$position], Attempt::STATUS_SCHEDULED, (clone $firstSentAt)->modify("+$secondDelay minutes"), null);
                }
            }

            // 4.x could remind one customer about several carts, but in 5.0 a customer follows one cart at a time. Rows
            // come oldest first, so the newest part-way cart stays active and an earlier one ends as a newer cart would
            // end it. The customer is then sent email 2 once, rather than once for each cart.
            if ($status === Recovery::STATUS_ACTIVE) {
                if (isset($activeByCustomer[$customer->id])) {
                    $this->_endForNewerCart($activeByCustomer[$customer->id]);
                }

                $activeByCustomer[$customer->id] = $recoveryId;
            }

            $creditedId = $attemptIds ? end($attemptIds) : null;

            if ($row['clicked'] && $creditedId) {
                $this->insert(Table::VISITS, [
                    'recoveryId' => $recoveryId,
                    'attemptId' => $creditedId,
                    'result' => 'restored',
                    'dateCreated' => Db::prepareDateForDb($lastSentAt),
                    'dateUpdated' => Db::prepareDateForDb($lastSentAt),
                    'uid' => StringHelper::UUID(),
                ], false);
            }

            if ($status === Recovery::STATUS_RECOVERED) {
                $this->update(Table::RECOVERIES, [
                    'creditedAttemptId' => $creditedId,
                    'isFirstOrder' => !$this->_hasEarlierOrder($email, (int)$row['orderId'], $orderedAt),
                ], ['id' => $recoveryId], [], false);
                $this->_activity($recoveryId, Activities::TYPE_RECOVERED, $orderedAt, $creditedId, ['number' => $row['reference'] ?: substr((string)$row['number'], 0, 7), 'position' => array_key_last($attemptIds)]);
            } elseif ($status === Recovery::STATUS_ENDED) {
                $this->_activity($recoveryId, Activities::TYPE_ENDED, $endedAt, null, ['reason' => Recovery::endReasonLabels()[$endReason] ?? $endReason]);
            }
        }
    }

    /**
     * When 4.x started recording `isSent`, from the migration that added it. Null when that's unknown.
     */
    private function _sentTrackedFrom(): ?DateTime
    {
        $appliedAt = (new Query())
            ->select(['applyTime'])
            ->from([CraftTable::MIGRATIONS])
            ->where(['track' => AbandonedCart::$plugin->getMigrator()->track, 'name' => 'm250516_000000_sent_column'])
            ->scalar($this->db);

        return $appliedAt ? $this->_date($appliedAt) : null;
    }

    /**
     * Ends an imported recovery that was left active, with what `Recoveries::endRecovery()` records for a newer cart.
     */
    private function _endForNewerCart(int $recoveryId): void
    {
        $label = Recovery::endReasonLabels()[Recovery::END_NEWER_CART];

        $this->update(Table::RECOVERIES, [
            'status' => Recovery::STATUS_ENDED,
            'endReason' => Recovery::END_NEWER_CART,
            'endedAt' => Db::prepareDateForDb($this->_now),
        ], ['id' => $recoveryId], [], false);

        $this->update(Table::ATTEMPTS, [
            'status' => Attempt::STATUS_CANCELLED,
            'failureReason' => mb_strtolower($label),
        ], ['recoveryId' => $recoveryId, 'status' => Attempt::STATUS_SCHEDULED], [], false);

        $this->_activity($recoveryId, Activities::TYPE_ENDED, $this->_now, null, ['reason' => $label]);
    }

    private function _attempt(int $recoveryId, Email $email, string $status, DateTime $dueAt, ?DateTime $sentAt): int
    {
        $this->insert(Table::ATTEMPTS, [
            'recoveryId' => $recoveryId,
            'emailId' => $email->id,
            'position' => $email->position,
            'status' => $status,
            'dueAt' => Db::prepareDateForDb($dueAt),
            'sentAt' => $sentAt ? Db::prepareDateForDb($sentAt) : null,
            'subject' => $sentAt ? $email->subject : null,
            'tries' => $sentAt ? 1 : 0,
            'dateCreated' => Db::prepareDateForDb($sentAt ?? $this->_now),
            'dateUpdated' => Db::prepareDateForDb($sentAt ?? $this->_now),
            'uid' => StringHelper::UUID(),
        ], false);

        return (int)$this->db->getLastInsertID();
    }

    private function _activity(int $recoveryId, string $type, DateTime $at, ?int $attemptId = null, array $data = []): void
    {
        $this->insert(Table::ACTIVITIES, [
            'recoveryId' => $recoveryId,
            'attemptId' => $attemptId,
            'type' => $type,
            'data' => $data ? Json::encode($data) : null,
            'dateCreated' => Db::prepareDateForDb($at),
            'dateUpdated' => Db::prepareDateForDb($at),
            'uid' => StringHelper::UUID(),
        ], false);
    }

    private function _hasEarlierOrder(string $email, int $orderId, DateTime $orderedAt): bool
    {
        return (new Query())
            ->from([CommerceTable::ORDERS])
            ->where(['isCompleted' => true, 'email' => $email])
            ->andWhere(['not', ['id' => $orderId]])
            ->andWhere(['<', 'dateOrdered', Db::prepareDateForDb($orderedAt)])
            ->exists($this->db);
    }

    private function _date(string $value): DateTime
    {
        return new DateTime($value, new DateTimeZone('UTC'));
    }
}
