<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\models\Recovery;

use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;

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
