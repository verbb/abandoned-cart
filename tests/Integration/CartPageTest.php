<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The variables the cart page renders with, without rendering the control panel template.
 */
function cartPageVariables(Recovery $recovery): array
{
    $app = Craft::$app;
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());

    try {
        $response = (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id);

        return $response->getBehavior(TemplateResponseBehavior::NAME)->variables;
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function recoveryFor(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

function backdateOrdered(Order $order, string $when): void
{
    Db::update('{{%commerce_orders}}', ['dateOrdered' => Db::prepareDateForDb(new DateTime($when))], ['id' => $order->id], [], false);
}

/**
 * What the page's Cart Contents card says when it has no items to list, rendered from the real template as a signed-in
 * admin. Craft's `_layouts/cp` chrome needs a web session, so it's swapped for a bare shell through the plugin layout's
 * `parentLayout` variable. `$action` runs the controller action for a cart that entered a sequence or a skipped one.
 */
function cartPageContentsMessage(callable $action): string
{
    $app = Craft::$app;
    $admin = new User(['username' => 'cart-page-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);
    $app->getElements()->saveElement($admin, false);
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);

    try {
        $response = $action(new CartsController('carts', AbandonedCart::$plugin));
        $view = $app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% block content %}{% endblock %}{% endblock %}');
        $html = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);

        preg_match('#<h2>Cart Contents</h2>.*?<p class="light">(.*?)</p>#s', $html, $matches);

        return html_entity_decode($matches[1] ?? '');
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('doesn’t count the order that recovered a cart as an earlier order', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('first.timer@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();

    // The customer checks out with a different cart, which recovers the first one.
    $this->completeOrder($this->createCart('first.timer@example.test'));
    $recovery = recoveryFor('first.timer@example.test');

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->recoveredOrderId)->not->toBe($cart->id)
        ->and($recovery->isFirstOrder)->toBeTrue()
        ->and(cartPageVariables($recovery)['previousOrders'])->toBe(0);
});

it('counts only orders completed before the cart was abandoned', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    backdateOrdered($this->completeOrder($this->createCart('regular@example.test')), '-10 days');

    $cart = $this->createCart('regular@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($cart);

    // Orders placed after this cart was recovered aren't earlier orders.
    $this->completeOrder($this->createCart('regular@example.test'));
    $this->completeOrder($this->createCart('regular@example.test'));
    $recovery = recoveryFor('regular@example.test');

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->recoveredOrderId)->toBe($cart->id)
        ->and($recovery->isFirstOrder)->toBeFalse()
        ->and(cartPageVariables($recovery)['previousOrders'])->toBe(1);
});

it('says an emptied cart is empty, and only a deleted one is gone from Commerce', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['blocked.example'];

    $emptied = $this->createCart('emptied@example.test');
    $deleted = $this->createCart('deleted@example.test');
    $skipped = $this->createCart('someone@blocked.example');
    AbandonedCart::$plugin->getRecoveries()->run();

    foreach ([$emptied, $skipped] as $cart) {
        $cart->setLineItems([]);
        expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();
    }

    expect(Craft::$app->getElements()->deleteElement($deleted, true))->toBeTrue();

    $emptiedId = recoveryFor('emptied@example.test')->id;
    $deletedId = recoveryFor('deleted@example.test')->id;
    $skippedId = (int)(new Query())->select(['id'])->from(Table::SKIPPED_CARTS)->where(['orderId' => $skipped->id])->scalar();
    $worth = Craft::$app->getFormatter()->asCurrency(25, 'USD');

    expect(cartPageContentsMessage(fn(CartsController $controller) => $controller->actionView($emptiedId)))->toBe('This cart is empty.')
        ->and(cartPageContentsMessage(fn(CartsController $controller) => $controller->actionViewSkipped($skippedId)))->toBe('This cart is empty.')
        ->and(cartPageContentsMessage(fn(CartsController $controller) => $controller->actionView($deletedId)))->toBe("Commerce no longer has this cart, so its contents can’t be shown. It was worth {$worth} when abandoned.");
});
