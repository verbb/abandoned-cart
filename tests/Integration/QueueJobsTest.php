<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\queue\jobs\ProcessRecoveries;
use verbb\abandonedcart\queue\jobs\SendEmailReminder;

use craft\db\Query;
use craft\db\Table as CraftTable;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs a queued job the way Craft does after the plugin is disabled: the plugin isn't loaded, so `$plugin` is null
 * and its translation category isn't registered.
 */
function executeJobWhilePluginDisabled(string $id): void
{
    $plugin = AbandonedCart::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations['abandoned-cart'] ?? null;

    AbandonedCart::$plugin = null;
    unset($i18n->translations['abandoned-cart']);

    try {
        Craft::$app->getQueue()->executeJob($id);
    } finally {
        AbandonedCart::$plugin = $plugin;

        if ($translations !== null) {
            $i18n->translations['abandoned-cart'] = $translations;
        }
    }
}

it('lets a job left in the queue finish quietly once the plugin is disabled', function(string $class) {
    $id = Craft::$app->getQueue()->push(new $class());
    $runs = (new Query())->from([Table::RUNS])->count();

    executeJobWhilePluginDisabled($id);

    // A finished job is removed; one that errored stays reserved or failed.
    expect((new Query())->from([CraftTable::QUEUE])->where(['id' => $id])->exists())->toBeFalse()
        ->and((new Query())->from([Table::RUNS])->count())->toBe($runs);
})->with([
    'scheduler run' => ProcessRecoveries::class,
    '4.x reminder' => SendEmailReminder::class,
]);
