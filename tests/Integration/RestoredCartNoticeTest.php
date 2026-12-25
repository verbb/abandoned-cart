<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\models\Recovery;

use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\i18n\I18N;
use craft\web\Request;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\events\LineItemEvent;
use craft\commerce\models\OrderNotice;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\LineItems;

// guestRecovery(), recoverTokenFor(), stopSelling(), visitResults() and clickCount() come from RecoveryLinksTest.php.
uses(verbb\abandonedcart\tests\Integration\TestCase::class);

const CART_UNCHANGED = 'Welcome back. Your cart is just as you left it.';
const CART_CHANGED = 'Welcome back. Some items or prices in your cart have changed since you left.';

/**
 * Follows a recovery link as a signed-out visitor, or the 4.x link to the same cart, and returns the notice for the
 * Return Page. The console test app has no session to keep the notice in, so it's read as the controller translates it.
 */
function noticeAfterFollowingLink(Recovery $recovery, bool $legacy = false): ?string
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'i18n' => $app->get('i18n')];
    $token = recoverTokenFor($recovery);
    $query = $legacy ? ['number' => $recovery->getOrder()->number, 'couponCode' => 'COMEBACK10'] : [];
    $path = $legacy ? 'abandoned-cart-restore' : 'abandoned-cart/recover/' . $token;

    $i18n = new class (['translations' => $original['i18n']->translations, 'messageFormatter' => $original['i18n']->getMessageFormatter()]) extends I18N {
        public ?string $notice = null;

        public function translate($category, $message, $params, $language): ?string
        {
            if ($category === 'abandoned-cart' && str_starts_with($message, 'Welcome back.')) {
                $this->notice = $message;
            }

            return parent::translate($category, $message, $params, $language);
        }
    };

    $app->set('request', new Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/' . $path . ($query ? '?' . http_build_query($query) : ''),
        'queryParams' => $query,
        'isConsoleRequest' => false,
    ]));
    $app->set('response', new Response());
    $app->set('i18n', $i18n);

    try {
        $controller = new RecoveryController('recovery', AbandonedCart::$plugin);
        $legacy ? $controller->actionRestoreLegacy() : $controller->actionRestore($token);
    } catch (MissingComponentException $e) {
        if (!str_contains($e->getMessage(), 'Session')) {
            throw $e;
        }
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }

        Commerce::getInstance()->getCarts()->forgetCart();
    }

    return $i18n->notice;
}

/**
 * Turns on the default sequence with a real discount code on its first email, so its link saves the cart.
 */
function turnOnWithCode(callable $turnOn, callable $saveDiscount): void
{
    $saveDiscount('Win Back 10%', ['COMEBACK10']);
    $first = $turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence())->getEmails()[0];
    $first->discountCode = 'COMEBACK10';

    expect(AbandonedCart::$plugin->getEmails()->saveEmail($first))->toBeTrue();
}

/**
 * Saves a change to a variant. Commerce keeps each purchasable it has loaded for the rest of the request, so it's
 * forgotten, as a recovery link opens in a request of its own.
 */
function changeVariant(Variant $variant, callable $change): Variant
{
    $change($variant);

    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();

    $purchasables = Commerce::getInstance()->getPurchasables();
    (new ReflectionProperty($purchasables, '_purchasableById'))->setValue($purchasables, null);

    return Variant::find()->id($variant->id)->status(null)->one();
}

/**
 * Adds a line item to a cart, which gives it a new `dateUpdated`.
 */
function addToCart(Order $order, Variant $variant, int $qty = 1, array $options = []): void
{
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $variant->id, 'qty' => $qty, 'options' => $options]));

    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
}

function savedCart(Recovery $recovery): Order
{
    return Order::find()->id($recovery->orderId)->status(null)->one();
}

it('says the cart is just as the customer left it when a recovery link only adds the discount code', function() {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = changeVariant($this->createVariant(), fn(Variant $variant) => $variant->promotable = true);
    $recovery = guestRecovery($this->createCart('same.cart@example.test', $variant, idleMinutes: 90));

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_UNCHANGED);

    // The code did change what the customer pays.
    $order = savedCart($recovery);
    expect($order->couponCode)->toBe('COMEBACK10')
        ->and($order->getTotalDiscount())->toBeLessThan(0);
});

it('says the cart has changed when a recovery link removes an item that can no longer be bought', function(bool $hasCode) {
    if ($hasCode) {
        turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    } else {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    }

    $withdrawn = $this->createVariant();
    $order = $this->createCart('one.withdrawn@example.test', $withdrawn, idleMinutes: 90);
    addToCart($order, $this->createVariant());
    $this->backdateCart($order, 90);

    if (!$hasCode) {
        // The customer last used the cart on another network, so following the link saves it with the new address.
        Db::update('{{%commerce_orders}}', ['lastIp' => '198.51.100.7'], ['id' => $order->id], [], false);
    }

    $recovery = guestRecovery($order);
    stopSelling($withdrawn);

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_CHANGED)
        ->and(savedCart($recovery)->getLineItems())->toHaveCount(1)
        // It's still a restored cart and a click.
        ->and(visitResults($recovery))->toBe(['restored'])
        ->and(clickCount($recovery))->toBe(1);
})->with([
    'with a discount code' => [true],
    'from another network' => [false],
]);

it('says the cart has changed when a recovery link lowers a quantity to what’s in stock', function() {
    $inventory = Commerce::getInstance()->getInventory();

    if (!method_exists($inventory, 'updatePurchasableInventoryLevel')) {
        $this->markTestSkipped('Setting a variant’s stock this way needs Commerce 5.3.');
    }

    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = changeVariant($this->createVariant(), fn(Variant $variant) => $variant->inventoryTracked = true);
    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $recovery = guestRecovery($this->createCart('low.stock@example.test', $variant, 2, 90));
    $inventory->updatePurchasableInventoryLevel($variant, 1);
    changeVariant($variant, fn() => null);

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_CHANGED)
        ->and(array_column(savedCart($recovery)->getLineItems(), 'qty'))->toBe([1]);
});

it('says the cart has changed when a recovery link updates an item’s price', function(float $price) {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = $this->createVariant(25);
    $recovery = guestRecovery($this->createCart('new.price@example.test', $variant, idleMinutes: 90));
    changeVariant($variant, fn(Variant $variant) => $variant->setBasePrice($price));

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_CHANGED)
        ->and(array_values(savedCart($recovery)->getLineItems())[0]->getSalePrice())->toBe($price);
})->with([
    'dearer' => [40.0],
    'cheaper' => [15.0],
]);

it('says the cart has changed when the discount code puts a sale item back to its full price', function() {
    // A Commerce discount ignores promotional prices unless the store turns that off.
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = changeVariant($this->createVariant(45), function(Variant $variant) {
        $variant->promotable = true;
        $variant->setBasePromotionalPrice(30);
    });
    $order = $this->createCart('sale.item@example.test', $variant, idleMinutes: 90);
    expect(array_values($order->getLineItems())[0]->getSalePrice())->toBe(30.0);
    $recovery = guestRecovery($order);

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_CHANGED)
        ->and(array_values(savedCart($recovery)->getLineItems())[0]->getSalePrice())->toBe(45.0);
});

it('says the cart has changed from a 4.x recovery link too', function() {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = $this->createVariant(25);
    $recovery = guestRecovery($this->createCart('legacy.price@example.test', $variant, idleMinutes: 90));
    changeVariant($variant, fn(Variant $variant) => $variant->setBasePrice(40));

    expect(noticeAfterFollowingLink($recovery, legacy: true))->toBe(CART_CHANGED);
});

it('doesn’t count an old Commerce notice on the cart as a change', function() {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $order = $this->createCart('old.notice@example.test', idleMinutes: 90);
    $order->addNotice(new OrderNotice(['type' => 'lineItemRemoved', 'attribute' => 'lineItems', 'message' => 'Silk Scarf is no longer available.']));
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->backdateCart($order, 90);
    $recovery = guestRecovery($order);

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_UNCHANGED)
        ->and(savedCart($recovery)->hasNotices())->toBeTrue();
});

it('doesn’t count Commerce merging two lines of the same item as a change', function() {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $variant = $this->createVariant();
    $order = $this->createCart('two.lines@example.test', $variant, idleMinutes: 90);
    addToCart($order, $variant, 2, ['gift' => '1']);
    $this->backdateCart($order, 90);
    $recovery = guestRecovery($order);

    expect(savedCart($recovery)->getLineItems())->toHaveCount(2);

    // Commerce merges lines whose options become the same as it saves the cart, which only a plugin can do.
    $removeOptions = fn(LineItemEvent $event) => $event->lineItem->setOptions([]);
    $lineItems = Commerce::getInstance()->getLineItems();
    $lineItems->on(LineItems::EVENT_POPULATE_LINE_ITEM, $removeOptions);

    try {
        $notice = noticeAfterFollowingLink($recovery);
    } finally {
        $lineItems->off(LineItems::EVENT_POPULATE_LINE_ITEM, $removeOptions);
    }

    expect($notice)->toBe(CART_UNCHANGED)
        ->and(array_column(savedCart($recovery)->getLineItems(), 'qty'))->toBe([3]);
});

it('says a cart with a Commerce custom line item is just as the customer left it', function() {
    turnOnWithCode(fn($sequence) => $this->turnOn($sequence), fn(...$args) => $this->saveCouponDiscount(...$args));
    $recovery = guestRecovery($this->createCustomItemCart('custom.item@example.test', $this->createVariant(), 90));

    expect(noticeAfterFollowingLink($recovery))->toBe(CART_UNCHANGED)
        ->and(savedCart($recovery)->getLineItems())->toHaveCount(2);
});
