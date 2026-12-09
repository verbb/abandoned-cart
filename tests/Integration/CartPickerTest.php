<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Calls the search the real-cart pickers send as the user types, as a control panel admin, and returns the carts.
 */
function searchCarts(array $params = []): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'cart-picker-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams($params);
    $request->getHeaders()->set('Accept', 'application/json');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return (new SequencesController('sequences', AbandonedCart::$plugin))->actionSearchCarts()->data['carts'];
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function searchCartIds(array $params = []): array
{
    return array_column(searchCarts($params), 'id');
}

it('finds a cart older than the 25 most recently changed by its email or its order number', function() {
    // A $300 cart left 10 hours ago, then 30 newer carts, so it isn't among the 25 most recently changed.
    $target = $this->createCart('big-spender@example.test', $this->createVariant(300), 1, 600);

    for ($i = 0; $i < 30; $i++) {
        $this->createCart(sprintf('shopper%02d@example.test', $i), $this->createVariant(25), 1, 5 + $i);
    }

    $shortNumber = $target->getShortNumber();

    expect(searchCartIds())->toHaveCount(25)->not->toContain($target->id)
        ->and(searchCartIds(['search' => 'big-spender']))->toBe([$target->id])
        ->and(searchCartIds(['search' => $shortNumber]))->toBe([$target->id])
        ->and(searchCartIds(['search' => strtoupper($shortNumber)]))->toBe([$target->id])
        ->and(searchCartIds(['search' => $target->number]))->toBe([$target->id])
        ->and(searchCartIds(['search' => 'nobody-like-this']))->toBe([])
        // The label shows the short number, so a cart found by its number can be told apart.
        ->and(searchCarts(['search' => 'big-spender'])[0]['label'])->toContain('big-spender@example.test · ' . $shortNumber . ' · ')
        // Only a term long enough to be an order number matches the number. A shorter one is treated as part of an
        // email, so it doesn't fill the results with carts whose number happens to start the same way.
        ->and(searchCartIds(['search' => substr($shortNumber, 0, 3)]))->not->toContain($target->id)
        ->and(searchCartIds(['search' => substr($shortNumber, 0, 4)]))->toContain($target->id);

    // A completed order isn't a cart, so a search doesn't offer it.
    $this->completeOrder($target);

    expect(searchCartIds(['search' => 'big-spender']))->toBe([])
        ->and(searchCartIds(['search' => $shortNumber]))->toBe([]);
});
