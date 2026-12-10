<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use verbb\abandonedcart\services\Activities;

use craft\db\Query;
use craft\elements\User;
use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Gives the cart's customer an active account, then enrols the cart and sends email 1.
 */
function accountHolderRecovery(Order $order): Recovery
{
    giveAccount($order->getCustomer());
    AbandonedCart::$plugin->getRecoveries()->run();

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($order->getEmail())->id)[0];
}

function recoverTokenFor(Recovery $recovery): string
{
    $url = AbandonedCart::$plugin->getRecoveries()->getUrls($recovery, $recovery->getAttempts()[0])['recoverUrl'];

    return preg_match('#/recover/([A-Za-z0-9_-]+)#', urldecode($url), $matches) ? $matches[1] : '';
}

/**
 * Turns a customer's inactive user into an account they can sign in to.
 */
function giveAccount(User $user): User
{
    Db::update('{{%users}}', ['active' => true, 'pending' => false], ['id' => $user->id], [], false);

    return User::find()->id($user->id)->status(null)->one();
}

function signedInUser(string $email): User
{
    return giveAccount(Craft::$app->getUsers()->ensureUserByEmail($email));
}

/**
 * Runs a recovery link's action as a web request from a visitor who is signed in as `$identity`, or signed out.
 * Returns the response and the return URL the visitor's session would keep.
 */
function followRecoveryLink(string $path, array $query, ?User $identity, callable $action): array
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'user' => $app->get('user')];
    $user = new class() extends craft\console\User {
        public ?string $returnUrl = null;

        public function setReturnUrl($url): void
        {
            $this->returnUrl = $url;
        }
    };
    $user->setIdentity($identity);

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/' . $path . ($query ? '?' . http_build_query($query) : ''),
        'queryParams' => $query,
    ]));
    $app->set('response', new craft\web\Response());
    $app->set('user', $user);

    try {
        $response = $action(new RecoveryController('recovery', AbandonedCart::$plugin));
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }

    return [$response, $user->returnUrl];
}

function visitResults(Recovery $recovery): array
{
    return (new Query())->select(['result'])->from([Table::VISITS])->where(['recoveryId' => $recovery->id])->column();
}

/**
 * Enrols a guest's cart and sends email 1.
 */
function guestRecovery(Order $order): Recovery
{
    AbandonedCart::$plugin->getRecoveries()->run();

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($order->getEmail())->id)[0];
}

/**
 * Follows a recovery link as a signed-out visitor in a web request, so Commerce writes its cart cookie. The tests run
 * in a console app, which has no session, so a link that restores the cart stops at the "welcome back" notice. Returns
 * the response and whether the link got as far as the notice.
 */
function followGuestRecoveryLink(string $token): array
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];
    $response = new Response();
    $reachedNotice = false;

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/abandoned-cart/recover/' . $token,
        'queryParams' => [],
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
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }

        Commerce::getInstance()->getCarts()->forgetCart();
    }

    return [$response, $reachedNotice];
}

function sessionCartNumbers(Response $response): array
{
    $name = Commerce::getInstance()->getCarts()->cartCookie['name'];

    return array_values(array_map(fn($cookie) => $cookie->value, array_filter(iterator_to_array($response->getCookies()), fn($cookie) => $cookie->name === $name && $cookie->value !== '')));
}

function clickCount(Recovery $recovery): int
{
    return count(array_filter(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), fn(array $activity) => $activity['type'] === Activities::TYPE_CLICKED));
}

/**
 * Stops the store selling a variant after its cart was emailed, as switching off Available for Purchase does. Commerce
 * keeps each purchasable it has loaded for the rest of the request, so it's forgotten, as a recovery link opens in a
 * request of its own.
 */
function stopSelling(craft\commerce\elements\Variant $variant): void
{
    $variant->availableForPurchase = false;

    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();

    $purchasables = Commerce::getInstance()->getPurchasables();
    (new ReflectionProperty($purchasables, '_purchasableById'))->setValue($purchasables, null);
}

it('tells a visitor signed in to another account whose cart a recovery link is for, instead of looping through the login page', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('cart.owner@example.test', idleMinutes: 90));
    $other = signedInUser('someone.else@example.test');
    $token = recoverTokenFor($recovery);

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart/recover/' . $token, [], $other, fn(RecoveryController $controller) => $controller->actionRestore($token));

    // Craft's login page sends a signed-in visitor straight back to the stored return URL, so a redirect there loops.
    expect($response->getHeaders()->get('Location'))->toBeNull()
        ->and($response->getStatusCode())->toBe(403)
        ->and((string)$response->data)->toContain('data-page="otherAccount"')
        ->and($returnUrl)->toBeNull()
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});

it('tells a visitor signed in to another account about the cart from a 4.x recovery link too', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('legacy.owner@example.test', idleMinutes: 90));
    $other = signedInUser('legacy.other@example.test');
    $query = ['number' => $recovery->getOrder()->number];

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart-restore', $query, $other, fn(RecoveryController $controller) => $controller->actionRestoreLegacy());

    expect($response->getHeaders()->get('Location'))->toBeNull()
        ->and($response->getStatusCode())->toBe(403)
        ->and((string)$response->data)->toContain('data-page="otherAccount"')
        ->and($returnUrl)->toBeNull()
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});

it('still sends a signed-out visitor to the login page and back to an account holder’s recovery link', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('signed.out.owner@example.test', idleMinutes: 90));
    $token = recoverTokenFor($recovery);

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart/recover/' . $token, [], null, fn(RecoveryController $controller) => $controller->actionRestore($token));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaders()->get('Location'))->toContain('login')
        ->and($returnUrl)->toBe('https://shop.test/abandoned-cart/recover/' . $token)
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});

it('shows the cart-empty page when applying a recovery link’s discount code removes items that can no longer be bought', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'COMEBACK10';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);
    $variant = $this->createVariant();
    $recovery = guestRecovery($this->createCart('sold.out@example.test', $variant, idleMinutes: 90));
    stopSelling($variant);

    // Applying the code saves the cart, and Commerce removes the item it can no longer sell.
    [$response, $reachedNotice] = followGuestRecoveryLink(recoverTokenFor($recovery));

    expect(Order::find()->id($recovery->orderId)->status(null)->one()->getLineItems())->toBe([])
        ->and($reachedNotice)->toBeFalse()
        ->and($response->getStatusCode())->toBe(200)
        ->and((string)$response->data)->toContain('data-page="cartEmpty"')
        ->and(sessionCartNumbers($response))->toBe([])
        ->and(visitResults($recovery))->toBe(['cartEmpty'])
        ->and(clickCount($recovery))->toBe(0);
});

it('shows the cart-empty page when a recovery link without a discount code saves a cart whose items can no longer be bought', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $variant = $this->createVariant();
    $order = $this->createCart('other.network@example.test', $variant, idleMinutes: 90);

    // The customer last used the cart on another network, so following the link saves the cart with the new address.
    Db::update('{{%commerce_orders}}', ['lastIp' => '198.51.100.7'], ['id' => $order->id], [], false);
    $recovery = guestRecovery($order);
    stopSelling($variant);

    [$response, $reachedNotice] = followGuestRecoveryLink(recoverTokenFor($recovery));

    expect(Order::find()->id($recovery->orderId)->status(null)->one()->getLineItems())->toBe([])
        ->and($reachedNotice)->toBeFalse()
        ->and((string)$response->data)->toContain('data-page="cartEmpty"')
        ->and(sessionCartNumbers($response))->toBe([])
        ->and(visitResults($recovery))->toBe(['cartEmpty'])
        ->and(clickCount($recovery))->toBe(0);
});

it('still restores a cart through a recovery link with a discount code when its items can still be bought', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'COMEBACK10';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);
    $recovery = guestRecovery($this->createCart('still.for.sale@example.test', idleMinutes: 90));

    [$response, $reachedNotice] = followGuestRecoveryLink(recoverTokenFor($recovery));

    expect($reachedNotice)->toBeTrue()
        ->and(sessionCartNumbers($response))->toBe([$recovery->getOrder()->number])
        ->and(visitResults($recovery))->toBe(['restored'])
        ->and(clickCount($recovery))->toBe(1);
});
