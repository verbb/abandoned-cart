<?php

use verbb\abandonedcart\AbandonedCart;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Applies the setting as Craft does when it loads the plugin, which is when an environment variable is read.
 */
function applyMaxEnrollmentsConfig(mixed $value, ?string $variable): void
{
    $name = 'ABANDONED_CART_TEST_MAX';

    if ($variable !== null) {
        $_SERVER[$name] = $variable;
    }

    try {
        AbandonedCart::$plugin->setSettings(['maxEnrollmentsPerRun' => $value]);
    } finally {
        unset($_SERVER[$name]);
    }
}

it('never stops a run because of the maxEnrollmentsPerRun in the config file', function(mixed $value, ?string $variable, int $expected) {
    $plugin = AbandonedCart::$plugin;
    $this->turnOn($plugin->getSequences()->getFallbackSequence());
    $this->createCart('waiting@example.test');

    applyMaxEnrollmentsConfig($value, $variable);

    expect($plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1])
        ->and($plugin->getSettings()->maxEnrollmentsPerRun)->toBe($expected)
        ->and($plugin->getSettings()->validate())->toBeTrue();
})->with([
    'a variable' => ['$ABANDONED_CART_TEST_MAX', '250', 250],
    'a variable that isn’t set' => ['$ABANDONED_CART_TEST_MAX', null, 100],
    'an empty variable' => ['$ABANDONED_CART_TEST_MAX', '', 100],
    'a variable set to zero' => ['$ABANDONED_CART_TEST_MAX', '0', 100],
    'a variable that isn’t a number' => ['$ABANDONED_CART_TEST_MAX', 'lots', 100],
    'null, as App::env() gives for a variable that isn’t set' => [null, null, 100],
    'an empty string' => ['', null, 100],
    'zero' => [0, null, 100],
    'the most a run can take' => [1000, null, 1000],
    'more than the most' => [2500, null, 1000],
    'a variable set to more than the most' => ['$ABANDONED_CART_TEST_MAX', '2500', 1000],
]);

it('picks up no more carts in a run than the environment variable in the config file allows', function() {
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('first@example.test', idleMinutes: 180);
    $this->createCart('second@example.test', idleMinutes: 120);

    applyMaxEnrollmentsConfig('$ABANDONED_CART_TEST_MAX', '1');

    expect($recoveries->run())->toMatchArray(['enrolled' => 1])
        ->and($recoveries->run())->toMatchArray(['enrolled' => 1]);
});
