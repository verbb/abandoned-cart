<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * A control panel user with only `$permissions`, or an admin.
 */
function commerceLinksStaff(array $permissions, bool $admin = false): User
{
    $user = new User(['username' => 'commerce-links-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => $admin]);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    commerceLinksGrant($user, $permissions);

    return $user;
}

/**
 * Granted directly, because `saveUserPermissions()` lists a permission twice once other tests have reloaded the plugin.
 */
function commerceLinksGrant(User $user, array $permissions): void
{
    foreach ($permissions as $permission) {
        $name = strtolower($permission);
        $permissionId = fn() => (new Query())->select(['id'])->from(CraftTable::USERPERMISSIONS)->where(['name' => $name])->scalar();

        if (!$permissionId()) {
            Db::insert(CraftTable::USERPERMISSIONS, ['name' => $name]);
        }

        Db::insert(CraftTable::USERPERMISSIONS_USERS, ['permissionId' => $permissionId(), 'userId' => $user->id]);
    }
}

/**
 * Renders a control panel page from its real template as `$user`, with its header button, main content and details
 * sidebar. Craft's `_layouts/cp` chrome needs a web session, so it's swapped for a bare shell through the plugin
 * layout's `parentLayout` variable.
 */
function commerceLinksPage(User $user, callable $action): string
{
    $app = Craft::$app;
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $response = $action();
        $view = $app->getView();
        $variables = $response->variables + ['currentUser' => $user];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block actionButton %}{% endblock %}{% block main %}{% block content %}{% endblock %}{% endblock %}{% block details %}{% endblock %}');

        return $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * How many links on the page point at `$path` in the control panel.
 */
function commerceLinksTo(string $html, string $path): int
{
    return preg_match_all('#href="[^"]*' . preg_quote($path, '#') . '"#', $html);
}

it('shows the Commerce customer and order links only to staff who can open them', function(array $permissions, bool $admin, bool $ownAccount, bool $customerLinks, bool $orderLinks) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['blocked.example'];

    // A registered customer whose cart is recovered by completing it, so the cart page has View Order and the
    // sidebar's Commerce Order link, plus a cart from a blocked domain, which is skipped but still has its order.
    $cart = $this->createCart('commerce.links@example.test');
    $skippedCart = $this->createCart('someone@blocked.example');
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($cart);

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('commerce.links@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    $skippedId = (int)(new Query())->select(['id'])->from(Table::SKIPPED_CARTS)->where(['orderId' => $skippedCart->id])->scalar();

    expect($customer->userId)->not->toBeNull()
        ->and($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($skippedId)->toBeGreaterThan(0);

    // The customer's own account is a member of staff here, viewing their own customer page.
    if ($ownAccount) {
        $staff = $customer->getUser();
        commerceLinksGrant($staff, $permissions);
    } else {
        $staff = commerceLinksStaff($permissions, $admin);
    }

    $customerPage = commerceLinksPage($staff, fn() => (new CustomersController('customers', AbandonedCart::$plugin))->actionView($customer->id));
    $cartPage = commerceLinksPage($staff, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id));
    $skippedPage = commerceLinksPage($staff, fn() => (new CartsController('carts', AbandonedCart::$plugin))->actionViewSkipped($skippedId));

    // View in Commerce and the sidebar's Customer page.
    expect(commerceLinksTo($customerPage, 'users/' . $customer->userId . '/commerce'))->toBe($customerLinks ? 2 : 0)
        // View Order and the sidebar's Commerce Order link.
        ->and(commerceLinksTo($cartPage, 'commerce/orders/' . $cart->id))->toBe($orderLinks ? 2 : 0)
        ->and(commerceLinksTo($skippedPage, 'commerce/orders/' . $skippedCart->id))->toBe($orderLinks ? 1 : 0)
        // Staff who can't open the order still see which one it is.
        ->and($cartPage)->toContain('Commerce Order')
        ->and($skippedPage)->toContain('Commerce Order');
})->with([
    'the documented customer service role' => [['accessPlugin-abandoned-cart', 'abandonedCart-manageDoNotEmail', 'abandonedCart-deleteCustomers'], false, false, false, false],
    'every Abandoned Cart permission and Manage orders, without access to Commerce' => [['accessPlugin-abandoned-cart', 'abandonedCart-manageSequences', 'abandonedCart-manageDoNotEmail', 'abandonedCart-deleteCustomers', 'abandonedCart-viewSystemStatus', 'commerce-manageOrders', 'viewUsers'], false, false, false, false],
    'access to Commerce without View users or Manage orders' => [['accessPlugin-abandoned-cart', 'accessPlugin-commerce'], false, false, false, false],
    'access to Commerce and View users' => [['accessPlugin-abandoned-cart', 'accessPlugin-commerce', 'viewUsers'], false, false, true, false],
    'access to Commerce and Manage orders' => [['accessPlugin-abandoned-cart', 'accessPlugin-commerce', 'commerce-manageOrders'], false, false, false, true],
    'access to Commerce, on their own customer page' => [['accessPlugin-abandoned-cart', 'accessPlugin-commerce'], false, true, true, false],
    'access to Commerce, View users and Manage orders' => [['accessPlugin-abandoned-cart', 'accessPlugin-commerce', 'viewUsers', 'commerce-manageOrders'], false, false, true, true],
    'an admin' => [[], true, false, true, true],
]);

it('says a customer who shopped as a guest first has an account, without giving a date', function() {
    $email = 'guest.first@example.test';
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart($email);
    AbandonedCart::$plugin->getRecoveries()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);
    $staff = commerceLinksStaff([], true);
    $account = function() use ($staff, $customer): ?string {
        $html = commerceLinksPage($staff, fn() => (new CustomersController('customers', AbandonedCart::$plugin))->actionView($customer->id));

        return preg_match('#>Account</h5><div class="value">(.*?)</div>#', $html, $matches) ? $matches[1] : null;
    };

    // Commerce made this user for the guest's cart, 60 days ago.
    Db::update(CraftTable::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-60 days'))], ['id' => $customer->userId], [], false);
    expect($account())->toBe('Guest');

    // Registering turns the same user into an account, and keeps its creation date.
    $user = $customer->getUser();
    $user->username = $email;
    Craft::$app->getUsers()->activateUser($user);
    expect($account())->toBe('Yes');
});
