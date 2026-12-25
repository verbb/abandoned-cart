<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

use verbb\abandonedcart\services\Activities;

use craft\db\Query;
use craft\elements\Address;
use craft\elements\User;
use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\web\Response;

use yii\base\Event;
use yii\web\UserEvent;

use craft\commerce\elements\Order;
use craft\commerce\models\PaymentSource;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\ShippingRule;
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

/**
 * Signs a customer in as a web request would, with `$returnUrl` as the page they go to next. Commerce saves the
 * customer's cart when they sign in, but it doesn't listen for that in a console app, and which save it makes depends
 * on its version. A handler on the class Commerce uses stands in for it, and saves the cart with `$commerceChanges`.
 * `$meanwhile` runs just before that save, for what happens elsewhere during the sign-in.
 */
function signInWithCommerceSave(User $user, Order $order, array $commerceChanges, string $returnUrl, bool $isRemembered = false, ?callable $meanwhile = null): void
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'user' => $app->get('user')];
    $component = new class() extends craft\console\User {
        public string $returnUrl = '';

        public function getReturnUrl(?string $defaultUrl = null): string
        {
            return $this->returnUrl ?: (string)$defaultUrl;
        }
    };
    $component->setIdentity($user);
    $url = $isRemembered ? $returnUrl : 'https://shop.test/login';

    // Someone signed in by their remember me cookie never sees the login page, so they have no return URL.
    $component->returnUrl = $isRemembered ? '' : $returnUrl;
    $commerce = function() use ($order, $commerceChanges, $meanwhile): void {
        if ($meanwhile) {
            $meanwhile();
        }

        saveCartWith($order, $commerceChanges);
    };

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => substr($url, strlen('https://shop.test')),
        'queryParams' => [],
    ]));
    $app->set('user', $component);
    Event::on(yii\web\User::class, yii\web\User::EVENT_AFTER_LOGIN, $commerce);

    try {
        Event::trigger(craft\web\User::class, craft\web\User::EVENT_AFTER_LOGIN, new UserEvent(['identity' => $user, 'cookieBased' => $isRemembered]));
    } finally {
        Event::off(yii\web\User::class, yii\web\User::EVENT_AFTER_LOGIN, $commerce);

        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }
}

function saveCartWith(Order $order, array $values): void
{
    $cart = Order::find()->id($order->id)->status(null)->one();
    Craft::configure($cart, $values);

    expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();
}

/**
 * What a run goes by when it decides whether a cart changed, and what it would move.
 */
function cartSchedule(Recovery $recovery): array
{
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);
    $dates = (new Query())
        ->select(['element' => 'e.dateUpdated', 'order' => 'o.dateUpdated'])
        ->from(['e' => '{{%elements}}'])
        ->innerJoin(['o' => '{{%commerce_orders}}'], '[[o.id]] = [[e.id]]')
        ->where(['e.id' => $recovery->orderId])
        ->one();

    return $dates + [
        'abandonedAt' => $recovery->abandonedAt->format(DATE_ATOM),
        'dueAt' => array_map(fn(Attempt $attempt) => $attempt->dueAt->format(DATE_ATOM), $recovery->getAttempts()),
        'rescheduled' => count(array_filter(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), fn(array $activity) => $activity['type'] === Activities::TYPE_RESCHEDULED)),
    ];
}

/**
 * Turns on one of the store's settings that fill in a new cart's details, for as long as `$callback` runs.
 */
function withStoreSetting(string $setting, callable $callback): void
{
    $store = Commerce::getInstance()->getStores()->getPrimaryStore();
    $original = $store->{'get' . $setting}(false);
    $store->{'set' . $setting}(true);

    try {
        $callback();
    } finally {
        $store->{'set' . $setting}($original);
    }
}

/**
 * Restores a cart for a visitor who is signed in as `$identity`, or signed out, then fills in and saves what Commerce's
 * `Carts::getCart()` would as the Return Page loads it. That method needs a session, which a console app doesn't have.
 * Returns whether the Return Page had anything to save.
 */
function restoreThenLoadReturnPage(Order $order, ?User $identity): bool
{
    $app = Craft::$app;
    $original = $app->get('user');
    $user = new craft\console\User();
    $user->setIdentity($identity);
    $app->set('user', $user);
    $load = fn() => Order::find()->id($order->id)->status(null)->one();

    try {
        AbandonedCart::$plugin->getRecoveries()->reopenCart($load());
        $cart = $load();
        $changes = [
            $identity && $identity->id === $cart->getCustomerId() && $cart->autoSetAddresses(),
            $cart->autoSetShippingMethod(),
            $cart->autoSetPaymentSource(),
        ];

        if ($hasChanged = in_array(true, $changes, true)) {
            $app->getElements()->saveElement($cart, false);
        }
    } finally {
        $app->set('user', $original);
        Commerce::getInstance()->getCarts()->forgetCart();
    }

    return $hasChanged;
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

it('doesn’t move the remaining emails later when Commerce saves the cart as its owner signs in to follow a recovery link', function(array $commerceChanges, bool $isRemembered) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('signs.in.owner@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);
    $token = recoverTokenFor($recovery);
    $link = 'https://shop.test/abandoned-cart/recover/' . $token;

    if (!$isRemembered) {
        [, $link] = followRecoveryLink('abandoned-cart/recover/' . $token, [], null, fn(RecoveryController $controller) => $controller->actionRestore($token));
    }

    signInWithCommerceSave($order->getCustomer(), $order, $commerceChanges, $link, $isRemembered);
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
    $cart = Order::find()->id($order->id)->status(null)->one();

    // What Commerce saved is still there. Only the dates went back.
    foreach ($commerceChanges as $attribute => $value) {
        expect($cart->$attribute)->toBe($value);
    }

    expect(cartSchedule($recovery))->toBe($before);

    // A change the customer makes once they're back still moves the remaining emails later.
    saveCartWith($order, ['message' => 'Please leave it at the door']);
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
    $after = cartSchedule($recovery);

    expect($after['rescheduled'])->toBe(1)
        ->and($after['abandonedAt'] > $before['abandonedAt'])->toBeTrue()
        ->and($after['dueAt'][1] > $before['dueAt'][1])->toBeTrue();
})->with([
    'a new cart number, from Commerce 5.7.10' => [['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], false],
    'a new IP address, in a browser that kept the cart' => [['lastIp' => '203.0.113.5'], false],
    'a customer Craft remembers, who doesn’t see the login page' => [['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], true],
]);

it('doesn’t move the remaining emails later when the owner signs in to follow a 4.x recovery link', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('signs.in.legacy@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);

    [, $returnUrl] = followRecoveryLink('abandoned-cart-restore', ['number' => $order->number], null, fn(RecoveryController $controller) => $controller->actionRestoreLegacy());
    signInWithCommerceSave($order->getCustomer(), $order, ['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], $returnUrl);
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();

    expect(cartSchedule($recovery))->toBe($before);
});

it('counts a change the customer makes between opening a recovery link and signing in, from when they made it', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('changes.elsewhere@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);
    $token = recoverTokenFor($recovery);
    [, $returnUrl] = followRecoveryLink('abandoned-cart/recover/' . $token, [], null, fn(RecoveryController $controller) => $controller->actionRestore($token));

    // They change the cart on a device that's already signed in, then sign in on this one 30 minutes later.
    saveCartWith($order, ['message' => 'Please leave it at the door']);
    $this->backdateCart($order, 30);
    $changed = cartSchedule($recovery);
    signInWithCommerceSave($order->getCustomer(), $order, ['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], $returnUrl);
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
    $after = cartSchedule($recovery);

    expect($changed['element'] > $before['element'])->toBeTrue()
        ->and($after['element'])->toBe($changed['element'])
        ->and($after['order'])->toBe($changed['order'])
        ->and($after['rescheduled'])->toBe(1)
        ->and(strtotime($after['abandonedAt']))->toBe(strtotime($changed['order'] . ' UTC'))
        ->and($after['dueAt'][1] > $before['dueAt'][1])->toBeTrue();
});

it('counts a change to another of the customer’s carts while Commerce saves the one it restores', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $older = $this->createCart('two.carts@example.test', idleMinutes: 2880);
    $order = $this->createCart('two.carts@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);
    $link = 'https://shop.test/abandoned-cart/recover/' . recoverTokenFor($recovery);

    // Another device's change is another request's save, so only its dates are written here.
    signInWithCommerceSave($order->getCustomer(), $older, ['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], $link, meanwhile: fn() => $this->backdateCart($order, 0));
    $olderUpdated = Order::find()->id($older->id)->status(null)->one()->dateUpdated;
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
    $after = cartSchedule($recovery);

    expect($olderUpdated->getTimestamp())->toBe($older->dateUpdated->getTimestamp())
        ->and($after['element'] > $before['element'])->toBeTrue()
        ->and($after['order'] > $before['order'])->toBeTrue()
        ->and($after['rescheduled'])->toBe(1);
});

it('leaves the cart Commerce saves alone when the customer signs in without following a recovery link', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('signs.in.only@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);

    signInWithCommerceSave($order->getCustomer(), $order, ['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], 'https://shop.test/account');
    AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
    $after = cartSchedule($recovery);

    expect($after['element'] > $before['element'])->toBeTrue()
        ->and($after['rescheduled'])->toBe(1);
});

it('doesn’t send a stopped cart’s emails again when its owner signs in to follow a recovery link', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('stopped.owner@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $recoveries->endRecovery($recovery, Recovery::END_STOPPED);

    $link = 'https://shop.test/abandoned-cart/recover/' . recoverTokenFor($recovery);
    signInWithCommerceSave($order->getCustomer(), $order, ['number' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90'], $link);
    $summary = $recoveries->run(new DateTime('+61 minutes'));

    expect($summary)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and($recoveries->getRecoveriesByCustomerId($recovery->customerId))->toHaveCount(1);
});

it('leaves the Return Page no address to copy when an account holder restores a cart they started as a guest', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('started.as.guest@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);
    $owner = User::find()->id($order->getCustomerId())->status(null)->one();
    $address = new Address(['title' => 'Home', 'fullName' => 'Test Customer', 'countryCode' => 'AU', 'administrativeArea' => 'VIC', 'locality' => 'Melbourne', 'postalCode' => '3000', 'addressLine1' => '1 Test St']);
    $address->setOwner($owner);
    $address->setPrimaryOwner($owner);

    expect(Craft::$app->getElements()->saveElement($address, false))->toBeTrue();

    Commerce::getInstance()->getCustomers()->savePrimaryShippingAddressId($owner, $address->id);
    Commerce::getInstance()->getCustomers()->savePrimaryBillingAddressId($owner, $address->id);
    $owner = User::find()->id($owner->id)->status(null)->one();

    withStoreSetting('AutoSetNewCartAddresses', function() use ($order, $owner, $recovery, $before) {
        // Commerce only copies the addresses for the cart's own customer.
        expect(restoreThenLoadReturnPage($order, null))->toBeFalse()
            ->and(Order::find()->id($order->id)->status(null)->one()->shippingAddressId)->toBeNull();

        expect(restoreThenLoadReturnPage($order, $owner))->toBeFalse();
        AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();
        $cart = Order::find()->id($order->id)->status(null)->one();

        expect($cart->getShippingAddress()?->addressLine1)->toBe('1 Test St')
            ->and($cart->getBillingAddress()?->addressLine1)->toBe('1 Test St')
            ->and(cartSchedule($recovery))->toBe($before);
    });
});

it('leaves the Return Page no shipping method to choose when a recovery link restores a cart without one', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('no.shipping.method@example.test', idleMinutes: 90);
    $recovery = guestRecovery($order);
    $before = cartSchedule($recovery);
    $commerce = Commerce::getInstance();
    $method = new ShippingMethod(['storeId' => $order->storeId, 'name' => 'Post', 'handle' => 'abandonedCartPost', 'enabled' => true]);

    expect($commerce->getShippingMethods()->saveShippingMethod($method))->toBeTrue()
        ->and($commerce->getShippingRules()->saveShippingRule(new ShippingRule(['storeId' => $order->storeId, 'methodId' => $method->id, 'name' => 'Everywhere'])))->toBeTrue();

    try {
        withStoreSetting('AutoSetCartShippingMethodOption', function() use ($order, $recovery, $before) {
            expect(restoreThenLoadReturnPage($order, null))->toBeFalse();
            AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();

            expect(Order::find()->id($order->id)->status(null)->one()->shippingMethodHandle)->toBe('abandonedCartPost')
                ->and(cartSchedule($recovery))->toBe($before);
        });
    } finally {
        // The test's transaction is rolled back, but Commerce would keep the method in memory unless it's deleted.
        $commerce->getShippingMethods()->deleteShippingMethodById($method->id);
    }
});

it('leaves the Return Page no payment source to choose when an account holder restores a cart without one', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('saved.card@example.test', idleMinutes: 90);
    $recovery = accountHolderRecovery($order);
    $before = cartSchedule($recovery);
    $commerce = Commerce::getInstance();
    $owner = User::find()->id($order->getCustomerId())->status(null)->one();
    $source = new PaymentSource([
        'customerId' => $owner->id,
        'gatewayId' => $commerce->getGateways()->getAllGateways()->first()->id,
        'token' => 'abandoned-cart-test',
        'description' => 'Test card',
        'response' => '',
    ]);

    expect($commerce->getPaymentSources()->savePaymentSource($source))->toBeTrue();

    withStoreSetting('AutoSetPaymentSource', function() use ($order, $owner, $recovery, $before, $source) {
        expect(restoreThenLoadReturnPage($order, $owner))->toBeFalse();
        AbandonedCart::$plugin->getRecoveries()->rescheduleChangedCarts();

        expect(Order::find()->id($order->id)->status(null)->one()->paymentSourceId)->toBe($source->id)
            ->and(cartSchedule($recovery))->toBe($before);
    });
});
