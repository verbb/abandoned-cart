<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;

use craft\helpers\UrlHelper;

// guestRecovery() comes from RecoveryLinksTest.php.
uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The console test app has no session, so a followed link stops before its redirect. This reads where it would go.
 */
function returnPageUrl(string $returnPage, array $addedParams): string
{
    $test = test();
    $test->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->returnUrl = $returnPage;
    $recovery = guestRecovery($test->createCart('params@example.test', idleMinutes: 90));
    $controller = new RecoveryController('recovery', AbandonedCart::$plugin);

    return (new ReflectionMethod($controller, '_getReturnPageUrl'))->invoke($controller, $recovery, $addedParams);
}

it('leaves the Return Page as it is when the recovery link has no added params', function(string $returnPage) {
    expect(returnPageUrl($returnPage, []))->toBe($returnPage);
})->with([
    'a plain address' => ['https://shop.test/cart'],
    'an address with a query and a fragment' => ['https://shop.test/cart?a=1&b[]=2&c=x%20y#items'],
]);

it('resolves a relative Return Page as before', function() {
    expect(returnPageUrl('shop/cart', []))->toBe(UrlHelper::siteUrl('shop/cart'));
});

it('passes the params added to a recovery link on to the Return Page', function() {
    $added = ['utm_source' => 'abandoned-cart', 'utm_campaign' => 'email 1 & more'];
    $url = returnPageUrl('https://shop.test/cart', $added);
    parse_str(parse_url($url, PHP_URL_QUERY), $params);

    expect($url)->toStartWith('https://shop.test/cart?')
        ->and($params)->toBe($added);
});

it('keeps the Return Page’s own params and fragment, and its value when the link has a param of the same name', function() {
    $url = returnPageUrl('https://shop.test/cart?step=2&utm_source=shop#items', ['utm_source' => 'email', 'utm_medium' => 'email', 'step' => '9']);
    parse_str(parse_url($url, PHP_URL_QUERY), $params);

    expect($params)->toBe(['step' => '2', 'utm_source' => 'shop', 'utm_medium' => 'email'])
        ->and(parse_url($url, PHP_URL_FRAGMENT))->toBe('items')
        ->and($url)->toStartWith('https://shop.test/cart?');
});
