<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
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
