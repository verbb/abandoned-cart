<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Email;

use craft\elements\Address;

use craft\commerce\Plugin as Commerce;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders the bundled design with the primary store's location swapped (in memory) for `$address`.
 */
function renderWithStoreLocation(Address $address): array
{
    $commerce = Commerce::getInstance();
    $settings = $commerce->getStoreSettings()->getStoreSettingsById($commerce->getStores()->getPrimaryStore()->id);
    $original = $settings->getLocationAddress();
    $settings->setLocationAddress($address);

    try {
        $renderer = AbandonedCart::$plugin->getEmailRenderer();
        $cart = CartSummary::sample();
        $email = new Email([
            'sequenceId' => AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id,
            'subject' => 'Your cart is saved',
            'heading' => 'You left something behind',
            'message' => 'Your cart is still waiting.',
        ]);
        $rendered = $renderer->render($email, $cart, null, ['recoverUrl' => 'https://shop.test/recover/abc', 'unsubscribeUrl' => 'https://shop.test/unsubscribe/xyz']);

        return [$renderer->getStoreAddress($cart), $renderer->getStoreName($cart), $rendered];
    } finally {
        $settings->setLocationAddress($original);
    }
}

it('leaves the address out of the footer for a store location that was never filled in', function() {
    // What Commerce saves for every store until its location is filled in: a country and nothing else.
    [$storeAddress, $storeName, $rendered] = renderWithStoreLocation(new Address(['title' => 'Store', 'countryCode' => 'US']));

    expect($storeAddress)->toBeNull()
        ->and($rendered->html)->not->toContain($storeName . ' · ')
        ->and($rendered->text)->toContain("--\n" . $storeName . "\n");
});

it('shows a filled-in store location in the footer', function() {
    [$storeAddress, $storeName, $rendered] = renderWithStoreLocation(new Address([
        'organization' => 'Acme Goods Ltd',
        'addressLine1' => '1 High Street',
        'locality' => 'London',
        'postalCode' => 'SW1A 1AA',
        'countryCode' => 'GB',
    ]));

    expect($storeAddress)->toBe('Acme Goods Ltd, 1 High Street, London SW1A 1AA, GB')
        ->and($rendered->html)->toContain($storeName . ' · Acme Goods Ltd, 1 High Street, London SW1A 1AA, GB<br>')
        ->and($rendered->text)->toContain("--\n" . $storeName . ', Acme Goods Ltd, 1 High Street, London SW1A 1AA, GB' . "\n");
});
