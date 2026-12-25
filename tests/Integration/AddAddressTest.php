<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\events\CustomerStatusEvent;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\services\Customers;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function addAddressStaff(): User
{
    $user = new User(['username' => 'add-address-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    return $user;
}

/**
 * Runs `$callback` with `$user` logged in, so status changes record them as the person who made them.
 */
function asAddAddressStaff(User $user, callable $callback): mixed
{
    $userComponent = Craft::$app->getUser();
    $originalIdentity = $userComponent->getIdentity();
    $userComponent->setIdentity($user);

    try {
        return $callback();
    } finally {
        $userComponent->setIdentity($originalIdentity);
    }
}

/**
 * Posts the Do not email view's Add Address prompt as `$user`, the way the Customers screen does. Returns the
 * response's status code and data.
 */
function postAddAddress(User $user, string $email): array
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams(['email' => $email]);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->getHeaders()->set('Accept', 'application/json');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        $response = asAddAddressStaff($user, fn() => (new CustomersController('customers', AbandonedCart::$plugin))->actionAddAddress());

        return [$response->getStatusCode(), $response->data];
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('keeps the note and who added it when Add Address is given an address already on Do Not Email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $first = addAddressStaff();
    $second = addAddressStaff();
    $customer = $customers->getOrCreateCustomer('dne-target@example.test');

    expect(asAddAddressStaff($first, fn() => $customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Asked by phone, ticket 4411')))->toBeTrue();

    // Added a few days ago, so a fresh date would show.
    $addedAt = (new DateTime('-3 days'))->setTime(9, 30);
    Db::update('{{%abandonedcart_customers}}', ['statusChangedAt' => Db::prepareDateForDb($addedAt)], ['id' => $customer->id], [], false);

    $changes = 0;
    $countChanges = function(CustomerStatusEvent $event) use (&$changes) {
        $changes++;
    };
    $customers->on(Customers::EVENT_AFTER_CHANGE_STATUS, $countChanges);

    try {
        [$status, $data] = postAddAddress($second, 'DNE-Target@Example.TEST');
    } finally {
        $customers->off(Customers::EVENT_AFTER_CHANGE_STATUS, $countChanges);
    }

    $saved = $customers->getCustomerById($customer->id);

    expect($saved->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($saved->statusNote)->toBe('Asked by phone, ticket 4411')
        ->and($saved->statusChangedById)->toBe($first->id)
        ->and($saved->statusChangedAt->getTimestamp())->toBe($addedAt->getTimestamp())
        ->and($changes)->toBe(0)
        ->and($status)->toBe(200)
        ->and($data['message'])->toBe('dne-target@example.test is already on Do Not Email.');
});

it('adds a new address, or one that can be emailed, to Do Not Email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $staff = addAddressStaff();
    $existing = $customers->getOrCreateCustomer('still.active@example.test');

    [$newStatus, $newData] = postAddAddress($staff, 'Never.Abandoned@Example.test');
    [$existingStatus, $existingData] = postAddAddress($staff, 'still.active@example.test');

    $added = $customers->getCustomerByEmail('never.abandoned@example.test');
    $saved = $customers->getCustomerById($existing->id);

    expect($newStatus)->toBe(200)
        ->and($newData['message'])->toBe('never.abandoned@example.test won’t be emailed.')
        ->and($added->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($added->statusChangedById)->toBe($staff->id)
        ->and($existingStatus)->toBe(200)
        ->and($existingData['message'])->toBe('still.active@example.test won’t be emailed.')
        ->and($saved->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($saved->statusChangedById)->toBe($staff->id)
        ->and($saved->previousStatus['status'])->toBe(Customer::STATUS_ACTIVE);
});

it('returns the new sidebar counts when an address is added to Do Not Email', function() {
    $before = AbandonedCart::$plugin->getReports()->getCustomerCounts()['doNotEmail'];

    [, $data] = postAddAddress(addAddressStaff(), 'sidebar.count@example.test');

    expect($data['sourceCounts']['doNotEmail'] ?? null)->toBe((string)($before + 1));
});

it('says Add Address failed when a plugin stops the change to Do Not Email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $staff = addAddressStaff();
    $existing = $customers->getOrCreateCustomer('kept.active@example.test');
    $refuse = function(CustomerStatusEvent $event) {
        $event->isValid = $event->status !== Customer::STATUS_DO_NOT_EMAIL;
    };
    $customers->on(Customers::EVENT_BEFORE_CHANGE_STATUS, $refuse);

    try {
        [$newStatus, $newData] = postAddAddress($staff, 'refused.new@example.test');
        [$existingStatus, $existingData] = postAddAddress($staff, 'kept.active@example.test');
    } finally {
        $customers->off(Customers::EVENT_BEFORE_CHANGE_STATUS, $refuse);
    }

    expect($newStatus)->toBe(400)
        ->and($newData['message'])->toBe('Couldn’t add refused.new@example.test to Do Not Email.')
        ->and($customers->getCustomerByEmail('refused.new@example.test')->status)->toBe(Customer::STATUS_ACTIVE)
        ->and($existingStatus)->toBe(400)
        ->and($existingData['message'])->toBe('Couldn’t add kept.active@example.test to Do Not Email.')
        ->and($customers->getCustomerById($existing->id)->status)->toBe(Customer::STATUS_ACTIVE);
});

it('says Add Address failed when a plugin stops the customer being saved', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $staff = addAddressStaff();
    $existing = $customers->getOrCreateCustomer('save.refused@example.test');
    $refuse = function(CustomerEvent $event) {
        $event->isValid = false;
    };
    $customers->on(Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);

    try {
        [$newStatus, $newData] = postAddAddress($staff, 'never.saved@example.test');
        [$existingStatus, $existingData] = postAddAddress($staff, 'save.refused@example.test');
    } finally {
        $customers->off(Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);
    }

    expect($newStatus)->toBe(400)
        ->and($newData['message'])->toBe('Couldn’t add never.saved@example.test to Do Not Email.')
        ->and($customers->getCustomerByEmail('never.saved@example.test'))->toBeNull()
        ->and($existingStatus)->toBe(400)
        ->and($existingData['message'])->toBe('Couldn’t add save.refused@example.test to Do Not Email.')
        ->and($customers->getCustomerById($existing->id)->status)->toBe(Customer::STATUS_ACTIVE);
});
