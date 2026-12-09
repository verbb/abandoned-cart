<?php

use verbb\abandonedcart\AbandonedCart;

use craft\helpers\App;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

it('reads an unset deliveryPaused environment variable from the config file as not paused', function() {
    $plugin = AbandonedCart::$plugin;
    $variable = 'ABANDONED_CART_TEST_UNSET_PAUSED';

    expect(App::env($variable))->toBeNull();

    // Craft passes the config file's values to `setSettings()` as it loads the plugin.
    $plugin->setSettings(['deliveryPaused' => true]);
    $plugin->setSettings(['deliveryPaused' => App::env($variable)]);

    expect($plugin->getSettings()->getDeliveryPaused())->toBeFalse();

    $plugin->setSettings(['deliveryPaused' => true]);
    $plugin->setSettings(['deliveryPaused' => App::parseBooleanEnv('$' . $variable)]);

    expect($plugin->getSettings()->getDeliveryPaused())->toBeFalse();
});
