<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function recoveredCurrencyAdmin(): User
{
    $user = new User(['username' => 'recovered-currency-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);
    Craft::$app->getElements()->saveElement($user, false);

    return $user;
}

/**
 * Renders a control panel page from its real template as a signed-in admin, and returns its text. Craft's
 * `_layouts/cp` chrome needs a web session, so it's swapped for a bare shell through the plugin layout's
 * `parentLayout` variable. `$action` builds the controller, so it picks up the swapped request and response.
 */
function recoveredCurrencyPage(User $admin, callable $action): string
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);

    try {
        $response = $action();
        $view = $app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% block content %}{% endblock %}{% endblock %}');
        $html = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('shows a recovered amount in the currency of the order that recovered the cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('pat.currency@example.test', $this->createVariant(158), idleMinutes: 120);
    AbandonedCart::$plugin->getRecoveries()->run();

    // The customer then buys from a store that sells in euros. The stores service keeps one instance of each store,
    // so switching the primary store's currency while the order is placed stands in for a second, EUR store.
    $store = Commerce::getInstance()->getStores()->getPrimaryStore();
    $original = $store->getCurrency()->getCode();
    $store->setCurrency('EUR');

    try {
        $euroOrder = $this->createCart('pat.currency@example.test', $this->createVariant(90), idleMinutes: 5);
        $euroOrder = $this->completeOrder($euroOrder);
    } finally {
        $store->setCurrency($original);
    }

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('pat.currency@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    $formatter = Craft::$app->getFormatter();
    $euros = $formatter->asCurrency(90, 'EUR');
    $dollars = $formatter->asCurrency(90, 'USD');

    expect($euroOrder->currency)->toBe('EUR')
        ->and($recovery->orderId)->toBe($cart->id)
        ->and($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->recoveredOrderId)->toBe($euroOrder->id)
        ->and($recovery->currency)->toBe('USD');

    $admin = recoveredCurrencyAdmin();
    $cartPage = recoveredCurrencyPage($admin, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id));
    $overview = recoveredCurrencyPage($admin, fn() => (new OverviewController('overview', AbandonedCart::$plugin))->actionIndex());
    preg_match('#Recent Recoveries.*?(?=Why Carts Didn’t Recover)#su', $overview, $recent);

    expect($cartPage)->toContain('Recovered ' . $euros)
        ->and($cartPage)->not->toContain('Recovered ' . $dollars)
        // The cart itself is still worth its own amount in its own currency.
        ->and($cartPage)->toContain($formatter->asCurrency(158, 'USD'))
        ->and($recent[0] ?? '')->toContain($euros)
        ->and($recent[0] ?? '')->not->toContain($dollars);

    expect(Craft::$app->getElements()->deleteElement($euroOrder))->toBeTrue();
    $cartPage = recoveredCurrencyPage($admin, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id));
    expect($cartPage)->toContain('Recovered ' . $euros)
        ->and($cartPage)->not->toContain('View Order');
});

it('names the order that recovered a cart, and says it was a different cart, once that order is deleted', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('sam.deleted@example.test', $this->createVariant(158), idleMinutes: 120);
    AbandonedCart::$plugin->getRecoveries()->run();

    // The customer completes a different cart.
    $other = $this->completeOrder($this->createCart('sam.deleted@example.test', $this->createVariant(90), idleMinutes: 5));
    $number = $other->reference ?: $other->getShortNumber();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('sam.deleted@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    $admin = recoveredCurrencyAdmin();
    $page = fn(): string => recoveredCurrencyPage($admin, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id));

    expect($recovery->orderId)->toBe($cart->id)
        ->and($recovery->recoveredOrderId)->toBe($other->id)
        ->and($page())->toContain("Order {$number} on")
        ->and($page())->toContain('The customer completed a different cart from this one.');

    // Commerce's Orders screen moves the order to the trash, where Commerce still has its number.
    expect(Craft::$app->getElements()->deleteElement($other))->toBeTrue();
    $trashed = $page();

    expect($trashed)->toContain("Order {$number} on")
        ->and($trashed)->toContain('The customer completed a different cart from this one.')
        ->and($trashed)->not->toContain('View Order');

    // Once the order is deleted for good, Commerce no longer has its number, but the cart's history does. Commerce
    // clears the recovery's link to the order and leaves the cart's, which still shows it was a different cart.
    expect(Craft::$app->getElements()->deleteElement(Order::find()->id($other->id)->trashed(true)->status(null)->one(), true))->toBeTrue();
    $purged = $page();
    $stored = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($stored->recoveredOrderId)->toBeNull()
        ->and($stored->orderId)->toBe($cart->id)
        ->and($purged)->toContain("Order {$number} on")
        ->and($purged)->toContain('The customer completed a different cart from this one.');

    // A recovery with no record of the number, such as one whose history line was removed, still reads as a sentence.
    Db::delete(Table::ACTIVITIES, ['recoveryId' => $recovery->id, 'type' => 'recovered']);
    $unnamed = $page();

    expect($unnamed)->toContain('Ordered on')
        ->and($unnamed)->not->toContain('Order on ');
});

it('names a recovered cart’s own order once that order is deleted', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('kim.deleted@example.test', $this->createVariant(70), idleMinutes: 120);
    AbandonedCart::$plugin->getRecoveries()->run();
    $cart = $this->completeOrder($cart);
    $number = $cart->reference ?: $cart->getShortNumber();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('kim.deleted@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];

    expect($recovery->recoveredOrderId)->toBe($cart->id)
        ->and(Craft::$app->getElements()->deleteElement($cart))->toBeTrue();

    $admin = recoveredCurrencyAdmin();
    $page = fn(): string => recoveredCurrencyPage($admin, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id));
    $trashed = $page();

    expect($trashed)->toContain("Order {$number} on")
        ->and($trashed)->not->toContain('The customer completed a different cart from this one.');

    // Deleting it for good clears both of the recovery's links, as the cart and the order were one element, so the
    // number comes from the history and the page still doesn't say it was a different cart.
    expect(Craft::$app->getElements()->deleteElement(Order::find()->id($cart->id)->trashed(true)->status(null)->one(), true))->toBeTrue();
    $purged = $page();
    $stored = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($stored->orderId)->toBeNull()
        ->and($stored->recoveredOrderId)->toBeNull()
        ->and($purged)->toContain("Order {$number} on")
        ->and($purged)->not->toContain('The customer completed a different cart from this one.');
});
