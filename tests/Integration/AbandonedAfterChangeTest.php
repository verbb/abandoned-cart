<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Presets;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs the scheduler `$minutes` from now, and returns how many carts entered recovery and how many emails went out.
 */
function runAfterMinutes(int $minutes = 0): array
{
    $summary = AbandonedCart::$plugin->getRecoveries()->run((new DateTime())->modify("+{$minutes} minutes"));

    return [$summary['enrolled'], $summary['sent']];
}

function sequenceIdForCart(Order $order): ?int
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($order->getEmail());
    $recoveries = $customer ? AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id) : [];

    return $recoveries ? $recoveries[0]->sequenceId : null;
}

/**
 * Changes Abandoned After for every sequence, as the next request reads it from General Settings, the configuration file
 * or a deployed project config, or for this sequence alone.
 */
function changeAbandonedAfter(Sequence $sequence, int $minutes, bool $override = false): void
{
    if (!$override) {
        AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = $minutes;

        return;
    }

    $sequence->abandonedAfterMinutes = $minutes;
    expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();
}

it('doesn’t bring in carts from before a sequence was switched on when Abandoned After is made longer', function(bool $override) {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 60;
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-108 hours');
    $variant = $this->createVariant();

    // Left five hours before the sequence was switched on, so it had already been abandoned.
    $old = $this->createCart('before.switch.on@example.test', $variant, idleMinutes: 113 * 60);

    expect(runAfterMinutes())->toBe([0, 0]);

    // Left since, and not looked at until the change.
    $new = $this->createCart('after.switch.on@example.test', $variant, idleMinutes: 25 * 60);
    changeAbandonedAfter($sequence, 1440, $override);

    expect(runAfterMinutes()[0])->toBe(1)
        ->and(sequenceIdForCart($new))->toBe($sequence->id)
        ->and(sequenceIdForCart($old))->toBeNull();
})->with([
    'for every sequence' => [false],
    'for the sequence' => [true],
]);

it('takes a cart that was still active at the switch-on, even once Abandoned After is made shorter', function() {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 1440;
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-1 hour');

    // Left five hours before the sequence was switched on, when a cart had a day before it counted as abandoned.
    $cart = $this->createCart('active.at.switch.on@example.test', idleMinutes: 360);

    expect(runAfterMinutes())->toBe([0, 0]);

    changeAbandonedAfter($sequence, 60);

    expect(runAfterMinutes())->toBe([1, 1])
        ->and(sequenceIdForCart($cart))->toBe($sequence->id);

    // Going back to a day doesn't pick the cart up a second time.
    changeAbandonedAfter($sequence, 1440);

    expect(runAfterMinutes(5))->toBe([0, 0]);
});

it('takes carts left since the switch-on as soon as a shorter Abandoned After reaches them', function() {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 4320;
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $cart = $this->createCart('left.since@example.test', idleMinutes: 120);

    expect(runAfterMinutes())->toBe([0, 0]);

    changeAbandonedAfter($sequence, 60);

    expect(runAfterMinutes())->toBe([1, 1])
        ->and(sequenceIdForCart($cart))->toBe($sequence->id);
});

it('goes by the Abandoned After each sequence was switched on with', function() {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 1440;
    $sequences = AbandonedCart::$plugin->getSequences();
    $presets = AbandonedCart::$plugin->getPresets();
    $quick = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_THREE_REMINDERS), ['name' => 'Quick', 'abandonedAfterMinutes' => 60]);
    $quick = $this->turnOn($quick, '-22 hours');
    $fallback = $this->turnOn($sequences->getFallbackSequence(), '-22 hours');

    // Left five hours before both were switched on. That's too old for Quick, but not for the default sequence.
    $cart = $this->createCart('between@example.test', idleMinutes: 27 * 60);
    changeAbandonedAfter($quick, 1440, true);

    expect(runAfterMinutes()[0])->toBe(1)
        ->and(sequenceIdForCart($cart))->toBe($fallback->id);
});

it('goes by the current Abandoned After when a sequence is switched back on', function() {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 60;
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence(), '-2 hours');

    $sequence->enabled = false;
    $sequences->saveSequence($sequence);
    changeAbandonedAfter($sequence, 1440);
    $sequence = $this->turnOn($sequence, 'now');

    // Left five hours before, so it still has most of its day to go.
    $cart = $this->createCart('switched.back.on@example.test', idleMinutes: 300);

    expect(runAfterMinutes())->toBe([0, 0])
        ->and(runAfterMinutes(20 * 60))->toBe([1, 1])
        ->and(sequenceIdForCart($cart))->toBe($sequence->id);
});
