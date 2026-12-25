<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\CartSummary;

use craft\elements\Asset;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Site;
use craft\models\Volume;

use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Purchasables;

use Illuminate\Support\Collection;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

it('shows the product thumbnail for a cart item, and none when the product has no thumbnail field', function() {
    $variant = $this->createVariant();
    $cart = CartSummary::fromOrder($this->createCart('thumbless@example.test', $variant));

    expect($cart->items[0]['purchasableId'])->toBe($variant->id)
        ->and($cart->getItemThumbHtml($cart->items[0]))->toBeNull();

    // A local volume with one image, and an Assets field used for product thumbnails.
    $suffix = StringHelper::randomString(6);
    $path = sys_get_temp_dir() . '/ac-thumb-test-' . $suffix;
    FileHelper::createDirectory($path);
    $fs = new Local(['name' => 'Thumbs ' . $suffix, 'handle' => 'thumbs' . $suffix, 'path' => $path, 'hasUrls' => true, 'url' => '/thumbs']);
    expect(Craft::$app->getFs()->saveFilesystem($fs))->toBeTrue(json_encode($fs->getErrors()));
    $volume = new Volume(['name' => 'Thumbs ' . $suffix, 'handle' => 'thumbs' . $suffix, 'fsHandle' => $fs->handle]);
    expect(Craft::$app->getVolumes()->saveVolume($volume))->toBeTrue();

    $field = new AssetsField(['name' => 'Product Image', 'handle' => 'productImage' . $suffix, 'sources' => ['volume:' . $volume->uid]]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $product = $variant->getOwner();
    $type = $product->getType();
    $layout = $type->getFieldLayout();
    $element = new CustomField($field, ['uid' => StringHelper::UUID()]);
    $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [$element]])]);
    $layout->thumbFieldKey = $element->key();
    expect(Commerce::getInstance()->getProductTypes()->saveProductType($type))->toBeTrue();

    $image = $path . '/source.png';
    file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    $asset = new Asset(['tempFilePath' => $image, 'filename' => 'lamp.png', 'newFolderId' => Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id, 'volumeId' => $volume->id, 'avoidFilenameConflicts' => true]);
    $asset->setScenario(Asset::SCENARIO_CREATE);
    expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();

    $product = Craft::$app->getElements()->getElementById($product->id, null, $product->siteId);
    $product->setFieldValue($field->handle, [$asset->id]);
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    // The variant has no thumbnail field of its own, so the product's is used.
    $html = $cart->getItemThumbHtml($cart->items[0]);

    expect($html)->toContain('class="thumb')
        ->and($html)->toContain('data-srcset');

    FileHelper::removeDirectory($path);
});

it('gives sample cart items the same keys as real ones', function() {
    $real = CartSummary::fromOrder($this->createCart('keys@example.test'))->items[0];
    $sample = CartSummary::sample()->items[0];

    expect(array_keys($sample))->toEqualCanonicalizing(array_keys($real))
        ->and($sample['purchasableId'])->toBeNull();
});

it('shows a custom line item by its own description and price', function() {
    $variant = $this->createVariant();
    $cart = CartSummary::fromOrder($this->createCustomItemCart('custom.item@example.test', $variant));
    $custom = array_values(array_filter($cart->items, fn(array $item) => $item['purchasableId'] === null))[0] ?? null;

    expect($cart->items)->toHaveCount(2)
        ->and($custom)->toMatchArray(['title' => 'Engraving', 'description' => null, 'qty' => 1, 'price' => 10.0, 'subtotal' => 10.0, 'url' => null])
        ->and($cart->getItemThumbHtml($custom))->toBeNull();
});

it('prices the sample cart in the store’s currency', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $store = Commerce::getInstance()->getStores()->getPrimaryStore();
    $original = $store->getCurrency()->getCode();

    // The stores service keeps one instance of each store, so this stands in for an Australian store.
    $store->setCurrency('AUD');

    try {
        expect(CartSummary::sample($site->id)->currency)->toBe('AUD')
            ->and(CartSummary::sample()->currency)->toBe('AUD')
            ->and(CartSummary::sample($site->id)->formatMoney(238))->toBe(Craft::$app->getFormatter()->asCurrency(238, 'AUD'))
            ->and(CartSummary::sample($site->id)->formatMoney(238))->not->toBe(Craft::$app->getFormatter()->asCurrency(238, 'USD'));
    } finally {
        $store->setCurrency($original);
    }
});

it('gives the sample cart the store whose currency it uses, so its store name matches real emails', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $store = Commerce::getInstance()->getStores()->getPrimaryStore();
    $original = $store->getName(false);
    $renderer = AbandonedCart::$plugin->getEmailRenderer();

    // The stores service keeps one instance of each store, so this stands in for a store named unlike the site.
    $store->setName('Sample Store ' . $site->id);

    try {
        $real = CartSummary::fromOrder($this->createCart('store-name@example.test'));

        expect($renderer->getStoreName($real))->toBe('Sample Store ' . $site->id)
            ->and($renderer->getStoreName(CartSummary::sample($site->id)))->toBe('Sample Store ' . $site->id)
            ->and($renderer->getStoreName(CartSummary::sample()))->toBe('Sample Store ' . $site->id)
            ->and(CartSummary::sample($site->id)->storeId)->toBe($store->id)
            ->and(CartSummary::sample()->storeId)->toBe($store->id);
    } finally {
        $store->setName($original);
    }
});

it('names and links each cart’s items in the cart’s own site when one run handles carts from several sites', function() {
    $sites = Craft::$app->getSites();
    $en = $sites->getPrimarySite();
    $suffix = strtolower(StringHelper::randomString(6));
    $fr = new Site(['groupId' => $en->groupId, 'name' => 'Boutique ' . $suffix, 'handle' => 'fr' . $suffix, 'language' => 'fr-FR', 'hasUrls' => true, 'baseUrl' => 'https://example.test/fr/', 'enabled' => true]);

    // Craft remembers whether it's a multi-site install, counting soft-deleted sites, and element queries only filter by
    // site when it is. It's worked out again once the site is added, and put back once the site is gone, since the
    // soft-deleted row only goes when the test's transaction rolls back. The memo is private, so a rename fails here
    // rather than leaving the fixture's queries unfiltered.
    expect(property_exists(Craft::$app, '_isMultiSiteWithTrashed'))->toBeTrue('Craft no longer has the _isMultiSiteWithTrashed memo this test resets.');
    $wasMultiSite = Craft::$app->getIsMultiSite(true, true);
    $setMultiSite = static function(bool $value): void {
        Closure::bind(function() use ($value) {
            $this->_isMultiSiteWithTrashed = $value;
        }, Craft::$app, Craft::$app::class)();
    };

    expect($sites->saveSite($fr))->toBeTrue(json_encode($fr->getErrors()));
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);

    // Commerce memoizes purchasables by ID for the rest of the request. Each customer builds their cart in their
    // own request, and a run starts in a fresh process, so the memo is cleared at those points, or seeded to stand in
    // for an earlier cart. It's private, so a rename fails here rather than silently leaving the memo in place.
    expect(property_exists(Purchasables::class, '_purchasableById'))->toBeTrue('Commerce no longer has the _purchasableById memo this test resets.');
    $freshRequest = static function(?Collection $memo = null): void {
        Closure::bind(function() use ($memo) {
            $this->_purchasableById = $memo;
        }, Commerce::getInstance()->getPurchasables(), Purchasables::class)();
    };

    try {
        // Titles translate per site, and each site has its own product URIs.
        $type = new ProductType(['name' => 'Bags ' . $suffix, 'handle' => 'bags' . $suffix, 'maxVariants' => 1, 'hasProductTitleField' => true, 'hasVariantTitleField' => true, 'skuFormat' => null, 'propagationMethod' => PropagationMethod::All]);
        $type->setSiteSettings([
            $en->id => new ProductTypeSite(['siteId' => $en->id, 'hasUrls' => true, 'uriFormat' => 'products/{slug}', 'template' => 'shop/_product', 'enabledByDefault' => true]),
            $fr->id => new ProductTypeSite(['siteId' => $fr->id, 'hasUrls' => true, 'uriFormat' => 'produits/{slug}', 'template' => 'shop/_product', 'enabledByDefault' => true]),
        ]);
        $type->getBehavior('productFieldLayout')->setFieldLayout(new FieldLayout(['type' => Product::class]));
        $type->getBehavior('variantFieldLayout')->setFieldLayout(new FieldLayout(['type' => Variant::class]));
        expect(Commerce::getInstance()->getProductTypes()->saveProductType($type))->toBeTrue();

        $product = new Product(['typeId' => $type->id, 'siteId' => $en->id, 'title' => 'Canvas Weekender', 'slug' => 'canvas-weekender-' . $suffix, 'postDate' => new DateTime('-1 day'), 'enabled' => true]);
        expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

        $variant = new Variant(['title' => 'Slate', 'siteId' => $en->id, 'enabled' => true, 'isDefault' => true, 'inventoryTracked' => false, 'availableForPurchase' => true]);
        $variant->setSku('AC-' . strtoupper($suffix));
        $variant->setBasePrice(100);
        $variant->setOwnerId($product->id);
        $variant->setPrimaryOwnerId($product->id);
        expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();

        $frProduct = Product::find()->id($product->id)->siteId($fr->id)->status(null)->one();
        $frProduct->title = 'Sac week-end en toile';
        $frProduct->slug = 'sac-week-end-en-toile-' . $suffix;
        expect(Craft::$app->getElements()->saveElement($frProduct))->toBeTrue(json_encode($frProduct->getErrors()));

        $frVariant = Variant::find()->id($variant->id)->siteId($fr->id)->status(null)->one();
        $frVariant->title = 'Ardoise';
        expect(Craft::$app->getElements()->saveElement($frVariant))->toBeTrue();

        // A variant's URL is its product's page in that site, with the variant selected.
        $urls = [
            $en->id => Variant::find()->id($variant->id)->siteId($en->id)->status(null)->one()->getUrl(),
            $fr->id => Variant::find()->id($variant->id)->siteId($fr->id)->status(null)->one()->getUrl(),
        ];

        expect($urls[$en->id])->toContain('products/canvas-weekender-')
            ->and($urls[$fr->id])->toContain('produits/sac-week-end-en-toile-');

        // The same variant in a cart on each site.
        $orderIds = [];

        foreach ([$en, $fr] as $site) {
            $freshRequest();
            $commerce = Commerce::getInstance();
            $order = new Order(['number' => $commerce->getCarts()->generateCartNumber(), 'orderSiteId' => $site->id, 'orderLanguage' => $site->language, 'storeId' => $commerce->getStores()->getStoreBySiteId($site->id)->id]);
            $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail($site->handle . '-guest@example.test'));
            $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $variant->id, 'qty' => 1]));
            expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
            $orderIds[$site->id] = $order->id;
        }

        // One run, either cart first: each cart keeps its own site's titles and URLs.
        foreach ([[$en, $fr], [$fr, $en]] as $runOrder) {
            $freshRequest();
            $items = [];

            foreach ($runOrder as $site) {
                $items[$site->id] = CartSummary::fromOrder(Order::find()->id($orderIds[$site->id])->status(null)->one())->items[0];
            }

            expect($items[$en->id])->toMatchArray(['title' => 'Canvas Weekender', 'description' => 'Slate', 'url' => $urls[$en->id]])
                ->and($items[$fr->id])->toMatchArray(['title' => 'Sac week-end en toile', 'description' => 'Ardoise', 'url' => $urls[$fr->id]]);
        }

        // An earlier cart in the run was on a site without the purchasable, so Commerce remembers it as missing.
        $freshRequest(collect([$variant->id => null]));
        $item = CartSummary::fromOrder(Order::find()->id($orderIds[$fr->id])->status(null)->one())->items[0];

        expect($item)->toMatchArray(['title' => 'Sac week-end en toile', 'description' => 'Ardoise', 'url' => $urls[$fr->id]]);
    } finally {
        $sites->deleteSite($sites->getSiteById($fr->id));
        Craft::$app->getIsMultiSite(true);
        $setMultiSite($wasMultiSite);
    }
});

it('gives an email the customer’s whole name, from either their address or their account', function(array $address, array $account, array $expected) {
    $elements = Craft::$app->getElements();
    $cart = $this->createCart('whole.name@example.test');

    $user = $cart->getCustomer();
    $user->setAttributes($account, false);
    expect($elements->saveElement($user, false))->toBeTrue();

    $cart->setBillingAddress($address + ['countryCode' => 'US', 'addressLine1' => '1 Main St']);
    expect($elements->saveElement($cart, false))->toBeTrue();

    $summary = CartSummary::fromOrder(Order::find()->id($cart->id)->status(null)->one());
    $email = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails()[0];

    expect([$summary->firstName, $summary->lastName, $summary->getFullName()])->toBe($expected)
        ->and(AbandonedCart::$plugin->getEmailRenderer()->getTokens($email, $summary)['fullName'])->toBe($expected[2])
        ->and(Craft::$app->getView()->renderString('{{ cart.fullName }}', ['cart' => $summary]))->toBe($expected[2]);
})->with([
    'a Full Name on the address' => [['fullName' => 'Juan Carlos García López'], ['fullName' => 'Anna Smith'], ['Juan', 'López', 'Juan Carlos García López']],
    'a first and last name on the address' => [['firstName' => 'Juan Carlos', 'lastName' => 'García López'], ['fullName' => 'Anna Smith'], ['Juan Carlos', 'García López', 'Juan Carlos García López']],
    'one name on the address' => [['fullName' => 'Cher'], ['fullName' => 'Anna Smith'], ['Cher', 'Smith', 'Cher']],
    'a Full Name on the account only' => [[], ['fullName' => 'Mary Jane Watson'], ['Mary', 'Watson', 'Mary Jane Watson']],
    'no name' => [[], [], [null, null, '']],
]);

it('joins the first and last names of a cart without a full name', function() {
    $sample = CartSummary::sample();
    $sample->firstName = 'Ada';

    expect($sample->getFullName())->toBe('Ada Hart')
        ->and(Craft::$app->getView()->renderString('{{ cart.fullName }}', ['cart' => $sample]))->toBe('Ada Hart')
        ->and((new CartSummary(['lastName' => 'Hart']))->getFullName())->toBe('Hart')
        ->and((new CartSummary())->getFullName())->toBe('');
});
