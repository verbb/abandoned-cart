<?php

use verbb\abandonedcart\helpers\Duration;

use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders the `durationField` macro and returns what the browser would show and post: the value, its placeholder, the
 * offered units and the selected unit, or the first unit when none is selected.
 */
function durationFieldState(array $config): array
{
    $html = Craft::$app->getView()->renderString("{% import 'abandoned-cart/_macros' as acMacros %}{{ acMacros.durationField(config) }}", ['config' => $config], View::TEMPLATE_MODE_CP);

    preg_match('/<input[^>]*name="' . preg_quote($config['name'], '/') . '\[value\]"[^>]*>/', $html, $input);
    preg_match('/\svalue="([^"]*)"/', $input[0] ?? '', $value);
    preg_match('/\splaceholder="([^"]*)"/', $input[0] ?? '', $placeholder);
    expect(preg_match('/<select[^>]*name="' . preg_quote($config['name'], '/') . '\[unit\]"[^>]*>(.*?)<\/select>/s', $html, $select))->toBe(1);
    preg_match_all('/<option value="([^"]*)"([^>]*)>/', $select[1], $options, PREG_SET_ORDER);

    $unit = $options[0][1];

    foreach ($options as $option) {
        if (str_contains($option[2], 'selected')) {
            $unit = $option[1];
        }
    }

    return [
        'value' => $value[1] ?? '',
        'placeholder' => $placeholder[1] ?? null,
        'units' => array_column($options, 1),
        'unit' => $unit,
    ];
}

it('keeps a duration that isn’t whole hours when a field offering only hours and days is saved again', function(int $minutes, ?int $defaultMinutes) {
    $config = ['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => $minutes, 'units' => ['hours', 'days']];

    if ($defaultMinutes !== null) {
        $config['defaultMinutes'] = $defaultMinutes;
    }

    $state = durationFieldState($config);

    expect(Duration::toMinutes(['value' => $state['value'], 'unit' => $state['unit']]))->toBe($minutes);
})->with([
    [90, null],
    [30, null],
    [150, null],
    [1, null],
    [120, null],
    [1440, null],
    [0, null],
    // A sequence override with a default, as the sequence page passes it.
    [150, 10080],
]);

it('only adds minutes to a field offering hours and days when the value needs it', function() {
    $ninety = durationFieldState(['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => 90, 'units' => ['hours', 'days']]);
    $zero = durationFieldState(['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => 0, 'units' => ['hours', 'days']]);
    $twoHours = durationFieldState(['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => 120, 'units' => ['hours', 'days']]);

    expect($ninety['units'])->toBe(['minutes', 'hours', 'days'])
        ->and($ninety['unit'])->toBe('minutes')
        ->and($zero['units'])->toBe(['hours', 'days'])
        ->and($zero['unit'])->toBe('hours')
        ->and($twoHours['units'])->toBe(['hours', 'days'])
        ->and($twoHours['unit'])->toBe('hours');
});

it('shows a blank override’s default in its own unit, and saves a typed value in that unit', function() {
    $ninety = durationFieldState(['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => null, 'defaultMinutes' => 90, 'units' => ['hours', 'days']]);
    $zero = durationFieldState(['label' => 'Contact Limit', 'name' => 'contactLimitMinutes', 'minutes' => null, 'defaultMinutes' => 0, 'units' => ['hours', 'days']]);

    expect($ninety['value'])->toBe('')
        ->and($ninety['placeholder'])->toBe('90')
        ->and($ninety['unit'])->toBe('minutes')
        ->and(Duration::toMinutes(['value' => $ninety['value'], 'unit' => $ninety['unit']]))->toBeNull()
        ->and($zero['units'])->toBe(['hours', 'days'])
        ->and(Duration::toMinutes(['value' => '24', 'unit' => $zero['unit']]))->toBe(1440);
});
