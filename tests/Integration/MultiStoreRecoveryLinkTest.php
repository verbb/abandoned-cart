<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\db\Query;
use craft\enums\PropagationMethod;
use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\models\SiteStore;
use craft\commerce\models\Store;
use craft\commerce\Plugin as Commerce;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Adds a second Commerce store with a site of its own at `$baseUrl`, and a product sold on that site.
 */
function multiStoreSecondStore(string $baseUrl): array
{
    $sites = Craft::$app->getSites();
    $stores = Commerce::getInstance()->getStores();
    $suffix = bin2hex(random_bytes(4));

    $site = new Site([
        'groupId' => $sites->getPrimarySite()->groupId,
        'name' => 'Store B ' . $suffix,
        'handle' => 'storeB' . $suffix,
        'language' => 'en-US',
        'hasUrls' => true,
        'baseUrl' => $baseUrl,
        'primary' => false,
    ]);
    expect($sites->saveSite($site))->toBeTrue();

    $store = Craft::createObject(['class' => Store::class, 'name' => 'Store B ' . $suffix, 'handle' => 'storeB' . $suffix, 'currency' => 'USD']);
    expect($stores->saveStore($store))->toBeTrue()
        ->and($stores->saveSiteStore(new SiteStore(['siteId' => $site->id, 'storeId' => $store->id])))->toBeTrue();
    $stores->refreshStores();

    $type = new ProductType([
        'name' => 'Store B ' . $suffix,
        'handle' => 'storeB' . $suffix,
        'maxVariants' => 1,
        'hasProductTitleField' => true,
        'hasVariantTitleField' => true,
        'skuFormat' => null,
        'propagationMethod' => PropagationMethod::None,
    ]);
    $type->setSiteSettings([
        $site->id => new ProductTypeSite(['siteId' => $site->id, 'hasUrls' => false, 'enabledByDefault' => true]),
    ]);
    $type->getBehavior('productFieldLayout')->setFieldLayout(new FieldLayout(['type' => Product::class]));
    $type->getBehavior('variantFieldLayout')->setFieldLayout(new FieldLayout(['type' => Variant::class]));
    expect(Commerce::getInstance()->getProductTypes()->saveProductType($type))->toBeTrue();

    $product = new Product(['typeId' => $type->id, 'siteId' => $site->id, 'title' => 'Linen Tote ' . $suffix, 'slug' => 'tote-' . $suffix, 'postDate' => new DateTime(), 'enabled' => true]);
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    $variant = new Variant(['title' => 'Sand', 'siteId' => $site->id, 'enabled' => true, 'isDefault' => true, 'inventoryTracked' => false, 'availableForPurchase' => true]);
    $variant->setSku('ACB-' . strtoupper($suffix));
    $variant->setBasePrice(40);
    $variant->setOwnerId($product->id);
    $variant->setPrimaryOwnerId($product->id);
    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();

    return [$site, $store, Variant::find()->id($variant->id)->siteId($site->id)->status(null)->one()];
}

function multiStoreCart(string $email, Site $site, Store $store, Variant $variant, int $idleMinutes): Order
{
    $commerce = Commerce::getInstance();
    $order = new Order([
        'number' => $commerce->getCarts()->generateCartNumber(),
        'orderSiteId' => $site->id,
        'storeId' => $store->id,
    ]);
    $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail($email));
    $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $variant->id, 'qty' => 1]));

    if (!Craft::$app->getElements()->saveElement($order, false)) {
        throw new RuntimeException('Unable to save the test cart: ' . Json::encode($order->getErrors()));
    }

    $date = Db::prepareDateForDb((new DateTime())->modify('-' . $idleMinutes . ' minutes'));
    Db::update('{{%elements}}', ['dateUpdated' => $date], ['id' => $order->id], [], false);
    Db::update('{{%commerce_orders}}', ['dateUpdated' => $date], ['id' => $order->id], [], false);

    return Order::find()->id($order->id)->status(null)->one();
}

/**
 * After `$email`'s cart in store A has been sent email 1, the guest's newer cart in store B takes over the recovery.
 * Returns the recovery, the newer cart and email 1's link token, whose link is on store A's site.
 */
function multiStoreTakeover(string $email, Order $cartA, Site $siteB, Store $storeB, Variant $variantB): array
{
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $recoveries->run();
    $recovery = $recoveries->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
    $url = $recoveries->getUrls($recovery, $recovery->getAttempts()[0])['recoverUrl'];
    preg_match('#recover/([A-Za-z0-9_-]+)#', urldecode($url), $matches);

    $cartB = multiStoreCart($email, $siteB, $storeB, $variantB, 90);
    $recoveries->run();
    $recovery = $recoveries->getRecoveryById($recovery->id);

    expect($recovery->orderId)->toBe($cartB->id)
        ->and($recovery->siteId)->toBe($siteB->id)
        ->and($recovery->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and($cartA->storeId)->not->toBe($cartB->storeId);

    return [$recovery, $cartB, $matches[1]];
}

/**
 * Follows a recovery link on `$site` as a signed-out visitor. The tests run in a console app, which has no session,
 * so a link that restores the cart stops at the "welcome back" notice, and the response is returned as it stood.
 * Returns the response and whether the link got as far as the notice.
 */
function multiStoreFollowLink(Site $site, string $token): array
{
    $app = Craft::$app;
    $sites = $app->getSites();
    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'site' => $sites->getCurrentSite()];
    $path = 'abandoned-cart/recover/' . $token;
    $response = new Response();
    $reachedNotice = false;

    $sites->setCurrentSite($site);
    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => rtrim($site->getBaseUrl(), '/'),
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/' . $path,
        'queryParams' => [],
        // Commerce only writes the cart cookie for web requests.
        'isConsoleRequest' => false,
    ]));
    $app->set('response', $response);

    try {
        $response = (new RecoveryController('recovery', AbandonedCart::$plugin))->actionRestore($token);
    } catch (MissingComponentException $e) {
        if (!str_contains($e->getMessage(), 'Session')) {
            throw $e;
        }

        $reachedNotice = true;
    } finally {
        $app->set('request', $original['request']);
        $app->set('response', $original['response']);
        $sites->setCurrentSite($original['site']);
        Commerce::getInstance()->getCarts()->forgetCart();
    }

    return [$response, $reachedNotice];
}

function multiStoreCartCookieValues(Response $response): array
{
    return array_values(array_map(fn($cookie) => $cookie->value, array_filter(iterator_to_array($response->getCookies()), fn($cookie) => str_ends_with($cookie->name, '_commerce_cart'))));
}

function multiStoreVisits(Recovery $recovery): array
{
    return (new Query())->select(['result'])->from([Table::VISITS])->where(['recoveryId' => $recovery->id])->column();
}

/**
 * Rolls back the test's fixtures now, then reloads the sites and stores, so later tests don't see the second store.
 */
function multiStoreCleanUp(): void
{
    Craft::$app->getDb()->getTransaction()?->rollBack();
    Craft::$app->getSites()->refreshSites();
    Commerce::getInstance()->getStores()->refreshStores();
}

it('follows a link from an email sent before a newer cart in another store took over on that store’s site', function() {
    try {
        [$siteB, $storeB, $variantB] = multiStoreSecondStore('https://store-b.test/');
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $email = 'amelia.' . bin2hex(random_bytes(3)) . '@example.test';
        [$recovery, $cartB, $token] = multiStoreTakeover($email, $this->createCart($email, idleMinutes: 120), $siteB, $storeB, $variantB);
        $siteA = Craft::$app->getSites()->getPrimarySite();

        // Email 1's link is on store A's site, which can't find store B's cart.
        [$response, $reachedNotice] = multiStoreFollowLink($siteA, $token);

        expect($reachedNotice)->toBeFalse()
            ->and($response->getStatusCode())->toBe(302)
            ->and($response->getHeaders()->get('Location'))->toStartWith('https://store-b.test/')
            ->and(urldecode((string)$response->getHeaders()->get('Location')))->toContain('abandoned-cart/recover/' . $token)
            ->and(multiStoreCartCookieValues($response))->not->toContain($cartB->number)
            ->and(multiStoreVisits($recovery))->toBe([]);

        // On store B's site, the same link restores the newer cart.
        [$response, $reachedNotice] = multiStoreFollowLink($siteB, $token);

        expect($reachedNotice)->toBeTrue()
            ->and(multiStoreCartCookieValues($response))->toContain($cartB->number)
            ->and(multiStoreVisits($recovery))->toBe(['restored']);
    } finally {
        multiStoreCleanUp();
    }
});

it('doesn’t restore a cart into another store when its store has no site URL the link can move to', function() {
    try {
        // With the script name in URLs, Craft can't build a URL under a site's base path, so the link can't move there.
        $siteA = Craft::$app->getSites()->getPrimarySite();
        [$siteB, $storeB, $variantB] = multiStoreSecondStore(rtrim($siteA->getBaseUrl(), '/') . '/b/');
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $email = 'amelia.' . bin2hex(random_bytes(3)) . '@example.test';
        [$recovery, $cartB, $token] = multiStoreTakeover($email, $this->createCart($email, idleMinutes: 120), $siteB, $storeB, $variantB);

        expect(Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls)->toBeFalse();

        [$response, $reachedNotice] = multiStoreFollowLink($siteA, $token);

        expect($reachedNotice)->toBeFalse()
            ->and($response->getStatusCode())->toBe(404)
            ->and($response->getHeaders()->get('Location'))->toBeNull()
            ->and((string)$response->data)->toContain('data-page="notFound"')
            ->and(multiStoreCartCookieValues($response))->not->toContain($cartB->number)
            ->and(multiStoreVisits($recovery))->toBe(['orderUnavailable']);
    } finally {
        multiStoreCleanUp();
    }
});
