<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\services\EmailTemplates;

use craft\db\Query;
use craft\models\ProjectConfigData;
use craft\models\ReadOnlyProjectConfigData;

use yii\db\IntegrityException;

// Deploys that move a handle from one email template to another. Craft applies the items in the order of their UIDs, so
// these are fixed, and `LOW` is always applied first. As in `EmailTemplatesTest`, the clean-up goes through project config.
const LOW_TEMPLATE = '11111111-1111-4111-8111-111111111111';
const MID_TEMPLATE = '55555555-1111-4111-8111-555555555555';
const HIGH_TEMPLATE = 'eeeeeeee-1111-4111-8111-eeeeeeeeeeee';

/**
 * Replaces the templates above with ones that have these handles, as UID => handle.
 */
function seedHandleTemplates(array $handles): void
{
    $projectConfig = Craft::$app->getProjectConfig();

    foreach ([LOW_TEMPLATE, MID_TEMPLATE, HIGH_TEMPLATE] as $uid) {
        $projectConfig->remove(EmailTemplates::CONFIG_KEY . '.' . $uid);
    }

    foreach ($handles as $uid => $handle) {
        $projectConfig->set(EmailTemplates::CONFIG_KEY . '.' . $uid, (new EmailTemplate(['name' => 'Before', 'handle' => $handle, 'sortOrder' => 2]))->getConfig());
    }
}

/**
 * Applies incoming project config with these handles, and a new name for each template, as a deploy does.
 */
function deployHandles(array $handles): void
{
    $projectConfig = Craft::$app->getProjectConfig();
    $stored = $projectConfig->get();
    $incoming = $stored;

    foreach ($handles as $uid => $handle) {
        $incoming['abandoned-cart']['emailTemplates'][$uid]['handle'] = $handle;
        $incoming['abandoned-cart']['emailTemplates'][$uid]['name'] = 'After';
    }

    // Stands in for the project config files. Craft starts a deploy with nothing marked as applied, so the working config
    // is a fresh copy too.
    (function() use ($stored, $incoming): void {
        $internalConfig = $this->_internalConfig;
        $this->_internalConfig = new ReadOnlyProjectConfigData($stored, $this);
        $this->_currentWorkingConfig = new ProjectConfigData($stored, $this);
        $this->_externalConfig = new ReadOnlyProjectConfigData($incoming, $this);

        try {
            $this->applyConfigChanges($incoming);
        } finally {
            $this->_internalConfig = $internalConfig;
            $this->_externalConfig = null;
            $this->_applyingExternalChanges = false;
        }
    })->call($projectConfig);
}

/**
 * The seeded templates' names and handles, as UID => "name handle", in the table or in the project config Craft has stored.
 */
function handleTemplateRows(): array
{
    $rows = (new Query())->select(['uid', 'name', 'handle'])->from([Table::EMAIL_TEMPLATES])->where(['uid' => [LOW_TEMPLATE, MID_TEMPLATE, HIGH_TEMPLATE]])->indexBy('uid')->all();
    ksort($rows);

    return array_map(static fn(array $row): string => $row['name'] . ' ' . $row['handle'], $rows);
}

function handleTemplateConfig(): array
{
    $config = array_intersect_key(Craft::$app->getProjectConfig()->get(EmailTemplates::CONFIG_KEY), [LOW_TEMPLATE => 1, MID_TEMPLATE => 1, HIGH_TEMPLATE => 1]);
    ksort($config);

    return array_map(static fn(array $template): string => $template['name'] . ' ' . $template['handle'], $config);
}

it('applies a deploy that moves a handle between email templates', function(array $before, array $after) {
    $saved = [];
    $listener = function(EmailTemplateEvent $event) use (&$saved) {
        $saved[$event->template->uid][] = $event->template->handle;
    };
    $templates = AbandonedCart::$plugin->getEmailTemplates();

    try {
        seedHandleTemplates($before);
        $templates->on(EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, $listener);
        deployHandles($after);

        $expected = array_map(static fn(string $handle): string => "After {$handle}", $after);
        ksort($saved);

        // Each template is announced once, with the handle it ends up with.
        expect(handleTemplateRows())->toBe($expected)
            ->and(handleTemplateConfig())->toBe($expected)
            ->and($saved)->toBe(array_map(static fn(string $handle): array => [$handle], $after))
            ->and($templates->getTemplateByUid(LOW_TEMPLATE)?->handle)->toBe($after[LOW_TEMPLATE]);
    } finally {
        $templates->off(EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, $listener);
        seedHandleTemplates([]);
    }
})->with([
    'the template taking it is applied first' => [
        [LOW_TEMPLATE => 'plain', HIGH_TEMPLATE => 'editorial'],
        [LOW_TEMPLATE => 'editorial', HIGH_TEMPLATE => 'editorialOld'],
    ],
    'the template giving it up is applied first' => [
        [LOW_TEMPLATE => 'editorial', HIGH_TEMPLATE => 'plain'],
        [LOW_TEMPLATE => 'editorialOld', HIGH_TEMPLATE => 'editorial'],
    ],
    'a straight swap' => [
        [LOW_TEMPLATE => 'editorial', HIGH_TEMPLATE => 'plain'],
        [LOW_TEMPLATE => 'plain', HIGH_TEMPLATE => 'editorial'],
    ],
    'swapped, with new letter case' => [
        [LOW_TEMPLATE => 'editorial', HIGH_TEMPLATE => 'plain'],
        [LOW_TEMPLATE => 'Plain', HIGH_TEMPLATE => 'Editorial'],
    ],
    'three in a row' => [
        [LOW_TEMPLATE => 'one', MID_TEMPLATE => 'two', HIGH_TEMPLATE => 'three'],
        [LOW_TEMPLATE => 'two', MID_TEMPLATE => 'three', HIGH_TEMPLATE => 'four'],
    ],
    'three in a circle' => [
        [LOW_TEMPLATE => 'one', MID_TEMPLATE => 'two', HIGH_TEMPLATE => 'three'],
        [LOW_TEMPLATE => 'two', MID_TEMPLATE => 'three', HIGH_TEMPLATE => 'one'],
    ],
]);

it('changes no email template when a deploy gives two of them the same handle', function() {
    $before = [LOW_TEMPLATE => 'one', MID_TEMPLATE => 'two', HIGH_TEMPLATE => 'three'];
    $unchanged = array_map(static fn(string $handle): string => "Before {$handle}", $before);

    try {
        seedHandleTemplates($before);

        // `LOW` takes the handle `MID` gives up, but `MID` and `HIGH` both want `three`.
        expect(fn() => deployHandles([LOW_TEMPLATE => 'two', MID_TEMPLATE => 'three', HIGH_TEMPLATE => 'three']))->toThrow(IntegrityException::class)
            ->and(handleTemplateRows())->toBe($unchanged)
            ->and(handleTemplateConfig())->toBe($unchanged);

        // The next deploy, with the duplicate put right, starts from there.
        deployHandles([LOW_TEMPLATE => 'two', MID_TEMPLATE => 'three', HIGH_TEMPLATE => 'four']);

        expect(handleTemplateRows())->toBe([LOW_TEMPLATE => 'After two', MID_TEMPLATE => 'After three', HIGH_TEMPLATE => 'After four'])
            ->and(handleTemplateConfig())->toBe(handleTemplateRows());
    } finally {
        seedHandleTemplates([]);
    }
});

it('keeps the handles right when a module stops a deploy that moves them', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $after = [LOW_TEMPLATE => 'two', MID_TEMPLATE => 'three', HIGH_TEMPLATE => 'four'];
    $handles = [];
    $listener = function(EmailTemplateEvent $event) use (&$handles) {
        $handles[] = $event->template->handle;

        throw new RuntimeException('Stopped by a module.');
    };

    try {
        seedHandleTemplates([LOW_TEMPLATE => 'one', MID_TEMPLATE => 'two', HIGH_TEMPLATE => 'three']);
        $templates->on(EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, $listener);

        expect(fn() => deployHandles($after))->toThrow(RuntimeException::class, 'Stopped by a module.');

        $templates->off(EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, $listener);
        $rows = handleTemplateRows();

        // Craft never applies a change again once it's stored, so every stored one has to be in the table.
        expect(array_filter($handles, static fn(string $handle): bool => !in_array($handle, $after, true)))->toBe([])
            ->and(array_filter(handleTemplateConfig(), static fn(string $template, string $uid): bool => str_starts_with($template, 'After') && $rows[$uid] !== $template, ARRAY_FILTER_USE_BOTH))->toBe([]);

        deployHandles($after);

        expect(handleTemplateRows())->toBe([LOW_TEMPLATE => 'After two', MID_TEMPLATE => 'After three', HIGH_TEMPLATE => 'After four'])
            ->and(handleTemplateConfig())->toBe(handleTemplateRows());
    } finally {
        $templates->off(EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, $listener);
        seedHandleTemplates([]);
    }
});
