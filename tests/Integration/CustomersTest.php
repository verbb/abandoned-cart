<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\controllers\PreferencesController;
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\events\CustomerStatusEvent;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\SkippedCart;
use verbb\abandonedcart\services\Customers;
use verbb\abandonedcart\variables\AbandonedCartVariable;

use craft\elements\User;
use craft\web\Request;
use craft\web\Response;
use craft\helpers\Db;
use craft\web\View;

use Twig\Extension\CoreExtension;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs `$callback` as `$user` during a front-end JSON POST with `$body`, as the account preference form sends it.
 */
function signedInAs(User $user, callable $callback, array $body = []): mixed
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return $callback();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function saveReminderPreference(User $user, bool $emails): Response
{
    return signedInAs($user, fn() => (new PreferencesController('preferences', AbandonedCart::$plugin))->actionSave(), ['emails' => $emails ? '1' : '0']);
}

it('finds one customer per email, whatever its case', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $first = $customers->getOrCreateCustomer('  Amelia.Hart@Example.test ');
    $again = $customers->getOrCreateCustomer('amelia.hart@example.test');

    expect($first->email)->toBe('amelia.hart@example.test')
        ->and($again->id)->toBe($first->id)
        ->and($first->getIsEmailable())->toBeTrue()
        ->and($first->getDomain())->toBe('example.test');
});

it('accepts the internationalised addresses Craft accepts, in Unicode or punycode form', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer(' Jörg@München.de ');
    $settings = AbandonedCart::$plugin->getSettings();
    $settings->blockedDomains = ['@XN--MNCHEN-3YA.DE', 'BÜCHER.example'];

    expect($customer->email)->toBe('jörg@münchen.de')
        ->and($customer->getDomain())->toBe('münchen.de')
        ->and($customers->getOrCreateCustomer('jörg@xn--mnchen-3ya.de')->id)->toBe($customer->id)
        ->and($settings->getBlockedDomains())->toBe(['münchen.de', 'bücher.example'])
        ->and(Customer::isValidEmail('kunde@bücher.example'))->toBeTrue()
        ->and(Customer::isValidEmail('kunde@'))->toBeFalse();
});

it('never has Craft convert an address with nothing on one side of the @, which versions before 5.8.21 can’t do', function(string $email) {
    // Craft would convert the other side, so an address that comes back in punycode was never passed to it. On older
    // versions passing it gives an error on PHP 8.4 and later.
    expect(Customer::normalizeEmail($email))->toBe($email)
        ->and(Customer::isValidEmail($email))->toBeFalse();
})->with(['@xn--mnchen-3ya.de', 'xn--jrg-sna@', '@', '']);

it('matches a blocked domain in any form it can be entered in', function() {
    $settings = AbandonedCart::$plugin->getSettings();
    $settings->blockedDomains = [' Supplier.TEST ', '@supplier.test', '@ shop.supplier.test', 'xn--mnchen-3ya.de', 'München.de', '@mail.XN--MNCHEN-3YA.de', '', ' @ '];
    $blocked = $settings->getBlockedDomains();
    $isBlocked = static fn(string $email): bool => in_array((new Customer(['email' => $email]))->getDomain(), $blocked, true);

    expect($blocked)->toBe(['supplier.test', 'shop.supplier.test', 'münchen.de', 'mail.münchen.de'])
        ->and($isBlocked('Jo@SUPPLIER.test'))->toBeTrue()
        ->and($isBlocked('kunde@münchen.de'))->toBeTrue()
        ->and($isBlocked('Kunde@XN--mnchen-3ya.de'))->toBeTrue()
        ->and($isBlocked('kunde@mail.xn--mnchen-3ya.de'))->toBeTrue()
        // Only the domain itself is blocked, not its subdomains.
        ->and($isBlocked('jo@old.supplier.test'))->toBeFalse()
        ->and($isBlocked('jo@example.test'))->toBeFalse()
        ->and($isBlocked(''))->toBeFalse();
});

it('keeps finding a customer stored in punycode form, and saves them without a clash', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    // Before internationalised addresses were accepted, staff could only add the punycode form to Do Not Email.
    craft\helpers\Db::insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => 'kunde@xn--mnchen-3ya.de', 'status' => Customer::STATUS_DO_NOT_EMAIL, 'statusSource' => Customer::SOURCE_STAFF]);
    $legacyId = (int)Craft::$app->getDb()->getLastInsertID(verbb\abandonedcart\db\Table::CUSTOMERS);
    craft\helpers\Db::insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => 'xn--jrg-sna@example.de', 'status' => Customer::STATUS_UNSUBSCRIBED]);
    $localId = (int)Craft::$app->getDb()->getLastInsertID(verbb\abandonedcart\db\Table::CUSTOMERS);
    // A different address that MySQL's accent-insensitive collation treats as equal.
    $plain = $customers->getOrCreateCustomer('kunde@munchen.de');
    $customer = $customers->getCustomerByEmail('Kunde@München.de');

    expect($customer?->id)->toBe($legacyId)
        ->and($customer->getDomain())->toBe('münchen.de')
        ->and($customers->getOrCreateCustomer('kunde@münchen.de')->id)->toBe($legacyId)
        ->and($customers->getOrCreateCustomer('Jörg@Example.de')->id)->toBe($localId)
        ->and($customers->removeDoNotEmail($customer))->toBeTrue()
        ->and($customers->changeStatus($customers->getCustomerById($legacyId), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeTrue()
        ->and($customers->getCustomerById($legacyId)->email)->toBe('kunde@xn--mnchen-3ya.de')
        ->and($customers->getCustomerById($plain->id)->email)->toBe('kunde@munchen.de')
        ->and($plain->id)->not->toBe($legacyId);
});

it('records Do Not Email with who, when and why, and lets a handler cancel it', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('buyer@competitor.example');
    $cancel = function(CustomerStatusEvent $event) {
        $event->isValid = $event->note !== 'Blocked by a handler';
    };
    $customers->on(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);

    try {
        expect($customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Blocked by a handler'))->toBeFalse()
            ->and($customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Competitor test orders'))->toBeTrue();
    } finally {
        $customers->off(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);
    }

    $saved = $customers->getCustomerById($customer->id);

    expect($saved->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($saved->statusNote)->toBe('Competitor test orders')
        ->and($saved->statusChangedAt)->not->toBeNull()
        ->and($saved->getIsEmailable())->toBeFalse();
});

it('always applies a customer’s own unsubscribe, even when a handler cancels it', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('leaving@example.test');
    $cancelStatus = fn(CustomerStatusEvent $event) => $event->isValid = false;
    $cancelSave = fn(CustomerEvent $event) => $event->isValid = false;
    $customers->on(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancelStatus);
    $customers->on(Customers::EVENT_BEFORE_SAVE_CUSTOMER, $cancelSave);

    try {
        expect($customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeFalse()
            ->and($customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE))->toBeTrue();
    } finally {
        $customers->off(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancelStatus);
        $customers->off(Customers::EVENT_BEFORE_SAVE_CUSTOMER, $cancelSave);
    }

    expect($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_UNSUBSCRIBED);
});

it('lets a handler cancel an opt-in made on Do Not Email, but not an unsubscribe', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $returning = $customers->getOrCreateCustomer('blocked.opting.in@example.test');
    $customers->changeStatus($returning, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $customers->changeStatus($returning, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);
    $leaving = $customers->getOrCreateCustomer('blocked.leaving@example.test');
    $customers->changeStatus($leaving, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);

    $seen = [];
    $cancel = function(CustomerStatusEvent $event) use (&$seen) {
        $seen[] = $event->source;
        $event->isValid = false;
    };
    $customers->on(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);

    try {
        expect($customers->changeStatus($customers->getCustomerById($returning->id), Customer::STATUS_ACTIVE, Customer::SOURCE_CHECKOUT))->toBeFalse()
            ->and($customers->changeStatus($customers->getCustomerById($leaving->id), Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE))->toBeTrue();
    } finally {
        $customers->off(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);
    }

    $returning = $customers->getCustomerById($returning->id);
    $leaving = $customers->getCustomerById($leaving->id);

    expect($seen)->toContain(Customer::SOURCE_CHECKOUT, Customer::SOURCE_UNSUBSCRIBE)
        ->and($returning->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($returning->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($leaving->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($leaving->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED);
});

it('only lets the customer undo an unsubscribe', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('m.oconnor@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    expect($customers->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_STAFF))->toBeFalse()
        ->and($customers->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_CHECKOUT))->toBeTrue();
});

it('finds a customer from their user account, by user or by email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = new User(['email' => 'account.holder@example.test', 'username' => 'account.holder@example.test']);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    expect($customers->getCustomerByUser($user))->toBeNull();

    $guest = $customers->getOrCreateCustomer('Account.Holder@example.test');

    expect($customers->getCustomerByUser($user)?->id)->toBe($guest->id);
});


it('prefers the current address on an account and keeps its linked record as a fallback', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = Craft::$app->getUsers()->ensureUserByEmail('former.address@example.test');
    $former = $customers->getOrCreateCustomer($user->email, $user->id);
    $user->email = 'current.address@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue()
        ->and($customers->getCustomerByUser($user)?->id)->toBe($former->id);

    $current = $customers->getOrCreateCustomer($user->email, $user->id);
    expect($customers->getCustomerByUser($user)?->id)->toBe($current->id);
});

it('finds or creates a customer for an account with an internationalised address', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = new User(['email' => 'Jörg@Example.de', 'username' => 'jörg@example.de']);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue()
        ->and($customers->getCustomerByUser($user))->toBeNull();

    // As the reminder preferences form does.
    $customer = $customers->getCustomerByUser($user) ?? $customers->getOrCreateCustomer($user->email, $user->id);

    expect($customer->email)->toBe('jörg@example.de')
        ->and($customers->getCustomerByUser($user)?->id)->toBe($customer->id);
});

it('lets customers turn reminders back on from their account, but not staff', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('self.service@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_ACCOUNT);

    expect($customers->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_STAFF))->toBeFalse()
        ->and($customers->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_ACCOUNT))->toBeTrue()
        ->and($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_ACTIVE);
});

it('applies the account reminder preference to the account’s current email after it changes', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $user = new User(['email' => 'moving.house@example.test', 'username' => 'moving.house@example.test']);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    // A cart left before the change files the account under its old address.
    $this->createCart('moving.house@example.test');
    $recoveries->run();
    $old = $customers->getCustomerByEmail('moving.house@example.test');
    $oldRecovery = $recoveries->getRecoveriesByCustomerId($old->id)[0];

    $user->email = 'new.address@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    expect(saveReminderPreference($user, false)->getIsSuccessful())->toBeTrue();
    $current = signedInAs($user, fn() => (new AbandonedCartVariable())->getCurrentCustomer());

    expect($current?->email)->toBe('new.address@example.test')
        ->and($current?->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($recoveries->getRecoveryById($oldRecovery->id)->endReason)->toBe(Recovery::END_UNSUBSCRIBED)
        // The earlier address may now be someone else's, so its own status isn't changed.
        ->and($customers->getCustomerById($old->id)->status)->toBe(Customer::STATUS_ACTIVE);

    // The next cart is under the new address, and isn't emailed.
    $this->createCart('new.address@example.test');
    $before = $this->sentMailCount();

    expect($recoveries->run())->toMatchArray(['enrolled' => 0, 'skipped' => 1])
        ->and($this->sentMailCount())->toBe($before);

    expect(saveReminderPreference($user, true)->getIsSuccessful())->toBeTrue()
        ->and($customers->getCustomerByEmail('new.address@example.test')->status)->toBe(Customer::STATUS_ACTIVE);
});

it('keeps an unsubscribed customer unsubscribed when they come off Do Not Email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('opted.out@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $unsubscribedAt = $customers->getCustomerById($customer->id)->statusChangedAt;

    // Both staff routes onto Do Not Email: the bulk action and Add Address, which reuses the existing record.
    expect($customers->changeStatus($customers->getCustomerById($customer->id), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Bulk'))->toBeTrue();
    $again = $customers->getOrCreateCustomer('opted.out@example.test');
    expect($customers->changeStatus($again, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Added again'))->toBeTrue()
        ->and($customers->getCustomerById($customer->id)->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED);

    expect($customers->removeDoNotEmail($customers->getCustomerById($customer->id)))->toBeTrue();
    $restored = $customers->getCustomerById($customer->id);

    expect($restored->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($restored->statusSource)->toBe(Customer::SOURCE_UNSUBSCRIBE)
        ->and($restored->statusChangedAt)->toEqual($unsubscribedAt)
        ->and($restored->previousStatus)->toBeEmpty()
        ->and($restored->getIsEmailable())->toBeFalse();
});

it('keeps an unsubscribe when its user account was deleted before the customer comes off Do Not Email', function() {
    $app = Craft::$app;
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = new User(['email' => 'closed.account@example.test', 'username' => 'closed.account@example.test']);
    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    // The customer unsubscribes from their account, so the unsubscribe records their own user ID.
    $customer = $customers->getOrCreateCustomer($user->email, $user->id);
    $originalIdentity = $app->getUser()->getIdentity();
    $app->getUser()->setIdentity($user);

    try {
        expect($customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_ACCOUNT))->toBeTrue();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
    }

    $unsubscribedAt = $customers->getCustomerById($customer->id)->statusChangedAt;

    expect($customers->changeStatus($customers->getCustomerById($customer->id), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeTrue()
        ->and($customers->getCustomerById($customer->id)->previousStatus['changedById'] ?? null)->toBe($user->id);

    // Permanently deleting the account clears the record's links to it, but not the copy kept in `previousStatus`.
    expect($app->getElements()->deleteElement($user, true))->toBeTrue()
        ->and($customers->getCustomerById($customer->id)->userId)->toBeNull();

    expect($customers->removeDoNotEmail($customers->getCustomerById($customer->id)))->toBeTrue();
    $restored = $customers->getCustomerById($customer->id);

    expect($restored->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($restored->statusSource)->toBe(Customer::SOURCE_ACCOUNT)
        ->and($restored->statusChangedById)->toBeNull()
        ->and($restored->statusChangedAt)->toEqual($unsubscribedAt)
        ->and($restored->previousStatus)->toBeEmpty();
});

it('makes a customer emailable again when they come off Do Not Email', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('mistake@example.test');
    $customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);

    expect($customers->removeDoNotEmail($customers->getCustomerById($customer->id)))->toBeTrue()
        ->and($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_ACTIVE)
        ->and($customers->removeDoNotEmail($customers->getCustomerById($customer->id)))->toBeFalse();
});

it('says what a customer’s status is now when they’re no longer on Do Not Email, but not when a handler keeps them there', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $staff = new User(['username' => 'status.switch@example.test', 'email' => 'status.switch@example.test', 'admin' => true]);
    expect(Craft::$app->getElements()->saveElement($staff, false))->toBeTrue();

    $remove = function(Customer $customer) use ($staff): array {
        $response = signedInAs($staff, fn() => (new CustomersController('customers', AbandonedCart::$plugin))->actionRemoveDoNotEmail(), ['id' => $customer->id]);

        return [$response->getStatusCode(), $response->data['customerStatus'] ?? null];
    };

    // The pages with the Can be emailed switch use the status to tell a page that's out of date from a save that failed.
    $active = $customers->getOrCreateCustomer('already.removed@example.test');
    $unsubscribed = $customers->getOrCreateCustomer('already.unsubscribed@example.test');
    $customers->changeStatus($unsubscribed, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $kept = $customers->getOrCreateCustomer('kept.on@example.test');
    $customers->changeStatus($kept, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);

    expect($remove($active))->toBe([400, Customer::STATUS_ACTIVE])
        ->and($remove($unsubscribed))->toBe([400, Customer::STATUS_UNSUBSCRIBED]);

    $cancel = fn(CustomerStatusEvent $event) => $event->isValid = false;
    $customers->on(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);

    try {
        expect($remove($kept))->toBe([400, null]);
    } finally {
        $customers->off(Customers::EVENT_BEFORE_CHANGE_STATUS, $cancel);
    }

    expect($remove($kept))->toBe([200, null]);
});

it('deletes a customer with their cart history, and leaves Commerce alone', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $order = $this->createCart('erase.me@example.test', idleMinutes: 300);
    AbandonedCart::$plugin->getRecoveries()->run();
    $customer = $customers->getCustomerByEmail('erase.me@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    AbandonedCart::$plugin->getRecoveries()->recordVisit($recovery, $recovery->getAttempts()[0], 'restored');
    AbandonedCart::$plugin->getRecoveries()->skip($this->createCart('erase.me@example.test'), $customer, new DateTime(), verbb\abandonedcart\models\SkippedCart::REASON_CONTACT_LIMIT);
    $this->createCart('keep.me@example.test', idleMinutes: 300);
    AbandonedCart::$plugin->getRecoveries()->run();

    $count = fn(string $table, array $where) => (int)(new craft\db\Query())->from($table)->where($where)->count();

    expect($customers->deleteCustomer($customer))->toBeTrue()
        ->and($customers->getCustomerById($customer->id))->toBeNull()
        ->and($count(verbb\abandonedcart\db\Table::RECOVERIES, ['customerId' => $customer->id]))->toBe(0)
        ->and($count(verbb\abandonedcart\db\Table::ATTEMPTS, ['recoveryId' => $recovery->id]))->toBe(0)
        ->and($count(verbb\abandonedcart\db\Table::VISITS, ['recoveryId' => $recovery->id]))->toBe(0)
        ->and($count(verbb\abandonedcart\db\Table::ACTIVITIES, ['recoveryId' => $recovery->id]))->toBe(0)
        ->and($count(verbb\abandonedcart\db\Table::SKIPPED_CARTS, ['customerId' => $customer->id]))->toBe(0)
        ->and($customers->getCustomerByEmail('keep.me@example.test'))->not->toBeNull()
        ->and(craft\commerce\elements\Order::find()->id($order->id)->status(null)->exists())->toBeTrue();
});

it('lets a handler stop a customer being deleted', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('protected@example.test');
    $cancel = fn(CustomerEvent $event) => $event->isValid = false;
    $customers->on(Customers::EVENT_BEFORE_DELETE_CUSTOMER, $cancel);

    try {
        expect($customers->deleteCustomer($customer))->toBeFalse();
    } finally {
        $customers->off(Customers::EVENT_BEFORE_DELETE_CUSTOMER, $cancel);
    }

    expect($customers->getCustomerById($customer->id))->not->toBeNull();
});

it('doesn’t say a customer rarely buys when they clicked two emails for a cart they bought', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $engine = AbandonedCart::$plugin->getRecoveries();
    $order = $this->createCart('two.clicks@example.test', idleMinutes: 90);
    $engine->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('two.clicks@example.test');
    $recovery = $engine->getRecoveriesByCustomerId($customer->id)[0];
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id, 'position' => 2]);
    AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());
    [$first, $second] = $recovery->getAttempts();

    // The customer followed email 1 without buying, then followed email 2 and bought.
    $engine->recordVisit($recovery, $first, 'restored');
    $engine->recordVisit($recovery, $second, 'restored');
    $this->completeOrder($order);

    $variables = verbb\abandonedcart\controllers\CustomersController::profileVariables($customer);

    expect($engine->getRecoveryById($recovery->id)->status)->toBe(verbb\abandonedcart\models\Recovery::STATUS_RECOVERED)
        ->and($variables['stats']['clicked'])->toBe(2)
        ->and($variables['stats']['recovered'])->toBe(1)
        ->and(implode("\n", $variables['noticed']))->not->toContain('Clicks but rarely buys');
});

it('says a customer rarely buys once a cart they clicked through ends unbought, but not while it’s in recovery', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $engine = AbandonedCart::$plugin->getRecoveries();
    $this->createCart('just.browsing@example.test', idleMinutes: 90);
    $engine->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('just.browsing@example.test');
    $recovery = $engine->getRecoveriesByCustomerId($customer->id)[0];
    $engine->recordVisit($recovery, $recovery->getAttempts()[0], 'restored');

    // Emails 2 and 3 are still to come, so the cart hasn't gone unbought yet.
    $whileActive = verbb\abandonedcart\controllers\CustomersController::profileVariables($customer);

    expect($engine->getRecoveryById($recovery->id)->status)->toBe(verbb\abandonedcart\models\Recovery::STATUS_ACTIVE)
        ->and(implode("\n", $whileActive['noticed']))->not->toContain('Clicks but rarely buys');

    // The recovery period runs out without an order.
    $engine->sweep(new DateTime('+1 year'));
    $variables = verbb\abandonedcart\controllers\CustomersController::profileVariables($customer);

    expect($engine->getRecoveryById($recovery->id)->status)->toBe(verbb\abandonedcart\models\Recovery::STATUS_ENDED)
        ->and($variables['noticed'])->toContain('**Clicks but rarely buys.** Clicked through 1 of 1 carts and completed 0 of them.');
});

it('counts a linked customer’s lifetime orders after their account email changes, as the cart page does', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = Craft::$app->getUsers()->ensureUserByEmail('lifetime.before@example.test');
    $first = $this->completeOrder($this->createCart('lifetime.before@example.test'));
    $second = $this->completeOrder($this->createCart('lifetime.before@example.test'));
    $customer = $customers->getOrCreateCustomer('lifetime.before@example.test', $user->id);
    $guest = $customers->getOrCreateCustomer('lifetime.guest@example.test');
    $guestOrder = $this->completeOrder($this->createCart('lifetime.guest@example.test'));

    $user->email = 'lifetime.after@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    $stats = CustomersController::profileVariables($customers->getCustomerById($customer->id))['stats'];
    $cart = $this->createCart('lifetime.after@example.test');
    $guestStats = CustomersController::profileVariables($guest)['stats'];

    expect($customers->getCustomerById($customer->id)->email)->toBe('lifetime.before@example.test')
        ->and(AbandonedCart::$plugin->getAudiences()->countPreviousOrders($cart))->toBe(2)
        ->and($stats['lifetimeOrders'])->toBe(2)
        ->and($stats['lifetimeValue'])->toEqualWithDelta($first->getTotalPrice() + $second->getTotalPrice(), 0.001)
        ->and($guestStats['lifetimeOrders'])->toBe(1)
        ->and($guestStats['lifetimeValue'])->toEqualWithDelta($guestOrder->getTotalPrice(), 0.001);
});

it('shows no email progress on a skipped cart whose id matches one of the customer’s recoveries', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $this->createCart('shared.ids@example.test', idleMinutes: 300);
    $recoveries->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('shared.ids@example.test');
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];
    $skipped = $recoveries->skip($this->createCart('shared.ids@example.test'), $customer, new DateTime(), SkippedCart::REASON_CONTACT_LIMIT);

    // Recoveries and skipped carts have separate id sequences, so on a real store they often share ids.
    Db::update(Table::SKIPPED_CARTS, ['id' => $recovery->id], ['id' => $skipped->id], [], false);

    $html = Craft::$app->getView()->renderTemplate('abandoned-cart/customers/_profile', CustomersController::profileVariables($customer), View::TEMPLATE_MODE_CP);
    $pips = [];

    foreach (explode('</tr>', $html) as $row) {
        if (preg_match('#carts/(skipped/)?' . $recovery->id . '"#', $row, $link) && preg_match('#<span class="ac-pips">(.*?)</span>#s', $row, $cell)) {
            $pips[isset($link[1]) && $link[1] !== '' ? 'skipped' : 'recovery'] = trim($cell[1]);
        }
    }

    expect($pips)->toHaveKeys(['recovery', 'skipped'])
        ->and($pips['recovery'])->toContain('ac-pip--sent')
        ->and($pips['skipped'])->toBe('—');
});

it('keeps listing customers once Keep History For removes their carts', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('purged.guest@example.test', idleMinutes: 90);
    $this->createCart('recent.guest@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $customers = AbandonedCart::$plugin->getCustomers();
    $purged = $customers->getCustomerByEmail('purged.guest@example.test');
    $customers->changeStatus($purged, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    // Age the unsubscribed customer's cart and its email past Keep History For, then purge it as garbage collection does.
    $aged = craft\helpers\Db::prepareDateForDb(new DateTime('-400 days'));
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::RECOVERIES, ['abandonedAt' => $aged], ['customerId' => $purged->id], [], false);
    $purgedIds = (new craft\db\Query())->select(['id'])->from(verbb\abandonedcart\db\Table::RECOVERIES)->where(['customerId' => $purged->id]);
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['sentAt' => $aged], ['recoveryId' => $purgedIds, 'status' => 'sent'], [], false);
    AbandonedCart::$plugin->getRecoveries()->purgeHistory();

    // An address blocked before it ever had a cart still only shows under Do Not Email.
    $customers->changeStatus($customers->getOrCreateCustomer('blocked.early@example.test'), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);

    $reports = AbandonedCart::$plugin->getReports();
    $emails = fn(array $filters): array => array_column($reports->getCustomerList($filters)['rows'], 'email');
    $remaining = (int)(new craft\db\Query())->from(verbb\abandonedcart\db\Table::RECOVERIES)->where(['customerId' => $purged->id])->count();

    expect($remaining)->toBe(0)
        ->and($emails(['status' => 'all']))->toEqualCanonicalizing(['purged.guest@example.test', 'recent.guest@example.test'])
        ->and($emails(['status' => 'unsubscribed']))->toBe(['purged.guest@example.test'])
        ->and($emails(['status' => 'active']))->toBe(['recent.guest@example.test'])
        ->and($emails(['status' => 'doNotEmail']))->toBe(['blocked.early@example.test'])
        ->and($emails(['search' => 'purged.guest']))->toBe(['purged.guest@example.test'])
        ->and($reports->getCustomerCounts())->toBe(['all' => 2, 'active' => 1, 'unsubscribed' => 1, 'doNotEmail' => 1]);
});

it('shows each cart’s abandoned time in the site’s time zone on the customer record', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $this->createCart('local.time@example.test', idleMinutes: 300);
    $recoveries->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('local.time@example.test');
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];
    $skipped = $recoveries->skip($this->createCart('local.time@example.test'), $customer, new DateTime(), SkippedCart::REASON_CONTACT_LIMIT);

    // Stored dates are UTC. These fall on the previous evening in Los Angeles.
    Db::update(Table::RECOVERIES, ['abandonedAt' => '2026-12-02 04:30:00'], ['id' => $recovery->id], [], false);
    Db::update(Table::SKIPPED_CARTS, ['abandonedAt' => '2026-12-02 07:45:00'], ['id' => $skipped->id], [], false);

    // Switch the app, its formatter and the CP Twig environment to a non-UTC zone, as a site set to one would have.
    $view = Craft::$app->getView();
    $formatter = Craft::$app->getFormatter();
    $templateMode = $view->getTemplateMode();
    $view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $core = $view->getTwig()->getExtension(CoreExtension::class);
    $view->setTemplateMode($templateMode);
    $timeZone = Craft::$app->getTimeZone();
    $twigTimeZone = $core->getTimezone();
    $formatterTimeZone = $formatter->timeZone;
    Craft::$app->setTimeZone('America/Los_Angeles');
    $formatter->timeZone = 'America/Los_Angeles';
    $core->setTimezone('America/Los_Angeles');

    try {
        $html = $view->renderTemplate('abandoned-cart/customers/_profile', CustomersController::profileVariables($customer), View::TEMPLATE_MODE_CP);
        $local = fn(string $utc): string => $formatter->asDatetime(new DateTime($utc, new DateTimeZone('UTC')), 'short');
        $utcAsLocal = fn(string $utc): string => $formatter->asDatetime(new DateTime($utc, new DateTimeZone('America/Los_Angeles')), 'short');
        // Newest first: the skipped cart, then the recovery.
        $expected = [$local('2026-12-02 07:45:00'), $local('2026-12-02 04:30:00')];
        $wrong = [$utcAsLocal('2026-12-02 07:45:00'), $utcAsLocal('2026-12-02 04:30:00')];
    } finally {
        Craft::$app->setTimeZone($timeZone);
        $formatter->timeZone = $formatterTimeZone;
        $core->setTimezone($twigTimeZone);
    }

    preg_match_all('#carts/(?:skipped/)?\\d+">([^<]*)</a>#', $html, $matches);

    expect($matches[1])->toBe($expected)
        ->and($matches[1])->not->toContain($wrong[0])
        ->and($matches[1])->not->toContain($wrong[1]);
});
