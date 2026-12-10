<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\SkippedCart;
use verbb\abandonedcart\services\Activities;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function emailChangeRecovery(string $email): ?Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return $customer ? (AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0] ?? null) : null;
}

function emailChangeStatuses(Recovery $recovery): array
{
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    return array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts());
}

/**
 * How many emails the test mailer has sent to `$address` so far.
 */
function emailsSentTo(string $address): int
{
    $count = 0;

    foreach (glob(Craft::$app->getPath()->getRuntimePath() . '/mail/*.eml') ?: [] as $file) {
        if (preg_match('/^To: (.+)$/mi', (string)file_get_contents($file), $matches) && trim($matches[1]) === $address) {
            $count++;
        }
    }

    return $count;
}

/**
 * Changes the cart's email address the way the customer does at checkout, in a normal save that marks it changed.
 */
function changeCartEmail(Order $order, string $email): Order
{
    $order = Order::find()->id($order->id)->status(null)->one();
    $order->setEmail($email);

    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();

    return Order::find()->id($order->id)->status(null)->one();
}

/**
 * A guest cart for `alice@` that's in recovery with email 1 sent, abandoned five hours ago.
 */
function aliceInRecovery(object $test, string $email = 'alice@example.test'): array
{
    // The test case's helpers are protected, so they're called in its scope.
    $order = (function() use ($email): Order {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

        return $this->createCart($email, idleMinutes: 300);
    })->call($test);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = emailChangeRecovery($email);

    expect(emailChangeStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED]);

    return [$order, $recovery];
}

it('doesn’t email a new address on Do Not Email that the cart in recovery changed to, or unsubscribe the old one', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $bob = $customers->getOrCreateCustomer('bob@example.test');
    $customers->changeStatus($bob, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);
    [$order, $recovery] = aliceInRecovery($this);
    $before = $this->sentMailCount();

    changeCartEmail($order, 'bob@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();
    $ended = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($ended->status)->toBe(Recovery::STATUS_ENDED)
        ->and($ended->endReason)->toBe(Recovery::END_EMAIL_CHANGED)
        ->and(emailChangeStatuses($ended))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        ->and($ended->getAttempts()[1]->failureReason)->toBe('email address changed');

    // Once the cart has been left for Abandoned After since the change, it's checked again for the new address.
    $this->backdateCart($order, 90);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();
    $skipped = (new Query())->select(['reason', 'customerId'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $order->id])->all();

    expect($summary)->toMatchArray(['enrolled' => 0, 'skipped' => 1, 'sent' => 0])
        ->and($skipped)->toHaveCount(1)
        ->and($skipped[0]['reason'])->toBe(SkippedCart::REASON_DO_NOT_EMAIL)
        ->and((int)$skipped[0]['customerId'])->toBe($bob->id)
        ->and($this->sentMailCount())->toBe($before)
        ->and($customers->getCustomerByEmail('alice@example.test')->status)->toBe(Customer::STATUS_ACTIVE)
        ->and($customers->getCustomerByEmail('bob@example.test')->status)->toBe(Customer::STATUS_DO_NOT_EMAIL);

    // Nothing else picks the cart up again until it changes.
    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 0, 'skipped' => 0, 'sent' => 0]);
});

it('starts a new recovery for the new address from email 1, timed from the change', function() {
    [$order, $recovery] = aliceInRecovery($this);
    $before = $this->sentMailCount();
    $toBob = emailsSentTo('bob@example.test');

    changeCartEmail($order, 'bob@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();

    // The cart has only just changed, so nothing is sent until it's been left for Abandoned After again.
    expect($this->sentMailCount())->toBe($before)
        ->and(emailChangeRecovery('bob@example.test'))->toBeNull();

    $this->backdateCart($order, 90);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();
    $bob = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('bob@example.test');
    $new = emailChangeRecovery('bob@example.test');

    expect($summary)->toMatchArray(['enrolled' => 1, 'sent' => 1])
        ->and($new->id)->not->toBe($recovery->id)
        ->and($new->orderId)->toBe($order->id)
        ->and($new->customerId)->toBe($bob->id)
        ->and($new->abandonedAt->getTimestamp())->toBeGreaterThan($recovery->abandonedAt->getTimestamp())
        ->and(emailChangeStatuses($new))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(emailsSentTo('bob@example.test'))->toBe($toBob + 1)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED);
});

it('applies the contact limit to the new address', function() {
    // Bob was emailed about another cart a moment ago, and that recovery has since ended.
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('bob@example.test', idleMinutes: 300);
    AbandonedCart::$plugin->getRecoveries()->run();
    AbandonedCart::$plugin->getRecoveries()->endRecovery(emailChangeRecovery('bob@example.test'), Recovery::END_STOPPED);

    [$order] = aliceInRecovery($this);
    changeCartEmail($order, 'bob@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->backdateCart($order, 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $reasons = (new Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $order->id])->column();

    expect($reasons)->toBe([SkippedCart::REASON_CONTACT_LIMIT]);
});

it('ends the recovery when a guest signs in to an account with another email address', function() {
    [$order, $recovery] = aliceInRecovery($this);
    $user = new User(['username' => 'carol-' . StringHelper::randomString(6), 'email' => 'carol@example.test', 'active' => true]);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    $before = $this->sentMailCount();
    $toCarol = emailsSentTo('carol@example.test');

    // What Commerce's `Carts::getCart()` does when the visitor holding a guest cart signs in: the cart takes the
    // account as its customer, which also sets the account's email address, and is saved.
    $cart = Order::find()->id($order->id)->status(null)->one();
    $cart->setCustomer($user);
    expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();
    $cart = Order::find()->id($order->id)->status(null)->one();

    AbandonedCart::$plugin->getRecoveries()->run();
    $ended = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($cart->getEmail())->toBe('carol@example.test')
        ->and($ended->endReason)->toBe(Recovery::END_EMAIL_CHANGED)
        ->and($this->sentMailCount())->toBe($before);

    $this->backdateCart($order, 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $new = emailChangeRecovery('carol@example.test');

    expect($new->orderId)->toBe($order->id)
        ->and($new->getCustomer()->userId)->toBe($user->id)
        ->and(emailChangeStatuses($new))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and(emailsSentTo('carol@example.test'))->toBe($toCarol + 1);
});

it('keeps the recovery when a guest signs in to an account with the same email address', function() {
    [$order, $recovery] = aliceInRecovery($this, 'Dana@Example.test');
    $user = new User(['username' => 'dana-' . StringHelper::randomString(6), 'email' => 'dana@example.test', 'active' => true]);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    $cart = Order::find()->id($order->id)->status(null)->one();
    $cart->setCustomer($user);
    expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();

    AbandonedCart::$plugin->getRecoveries()->run();
    $kept = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($kept->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and($types)->toContain(Activities::TYPE_RESCHEDULED);
});

it('doesn’t send to a changed address from Send Now or Retry, and picks the cart up again for it', function() {
    [$order, $recovery] = aliceInRecovery($this);
    $attempts = AbandonedCart::$plugin->getAttempts();
    $before = $this->sentMailCount();

    // No run has noticed the change yet, so the recovery is still active when staff use Send Now.
    changeCartEmail($order, 'bob@example.test');

    expect($attempts->sendNow(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)))->toBe('cancelled')
        ->and($this->sentMailCount())->toBe($before)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED);

    $this->backdateCart($order, 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(emailChangeRecovery('bob@example.test')?->orderId)->toBe($order->id);
});

it('doesn’t retry a failed email to a changed address', function() {
    [$order, $recovery] = aliceInRecovery($this);
    $attempts = AbandonedCart::$plugin->getAttempts();
    $first = $recovery->getAttempts()[0];
    Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED, 'tries' => Attempt::MAX_TRIES, 'sentAt' => null], ['id' => $first->id]);
    $before = $this->sentMailCount();

    changeCartEmail($order, 'bob@example.test');

    expect($attempts->retry(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id), $attempts->getAttemptById($first->id)))->toBe('cancelled')
        ->and($this->sentMailCount())->toBe($before)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED);
});

it('doesn’t send to a customer’s new account email address, which doesn’t change the cart', function() {
    $user = new User(['username' => 'erin-' . StringHelper::randomString(6), 'email' => 'erin@example.test', 'active' => true]);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    [$order, $recovery] = aliceInRecovery($this, 'erin@example.test');
    $before = $this->sentMailCount();
    $cartChanged = Order::find()->id($order->id)->status(null)->one()->dateUpdated;

    // Commerce reads the cart's email address from the account, so the cart has the new address without being saved.
    $user->email = 'erin.new@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id, 'position' => 2]);
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(Order::find()->id($order->id)->status(null)->one()->getEmail())->toBe('erin.new@example.test')
        ->and(Order::find()->id($order->id)->status(null)->one()->dateUpdated)->toEqual($cartChanged)
        ->and($this->sentMailCount())->toBe($before)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED);
});

it('credits the ended recovery when the customer orders after correcting their email address', function() {
    [$order, $recovery] = aliceInRecovery($this);

    changeCartEmail($order, 'bob@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED);

    $this->completeOrder($order);
    $credited = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($credited->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($credited->recoveredOrderId)->toBe($order->id)
        ->and($credited->creditedAttemptId)->toBe($recovery->getAttempts()[0]->id);
});

it('applies the old address’s contact limit when the cart changes back to it', function() {
    [$order, $recovery] = aliceInRecovery($this);
    $toAlice = emailsSentTo('alice@example.test');

    changeCartEmail($order, 'bob@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->backdateCart($order, 200);
    AbandonedCart::$plugin->getRecoveries()->run();
    $bobs = emailChangeRecovery('bob@example.test');

    changeCartEmail($order, 'alice@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->backdateCart($order, 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $reasons = (new Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $order->id])->column();

    expect(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($bobs->id)->endReason)->toBe(Recovery::END_EMAIL_CHANGED)
        ->and($reasons)->toBe([SkippedCart::REASON_CONTACT_LIMIT])
        ->and(emailsSentTo('alice@example.test'))->toBe($toAlice);
});

it('keeps the recovery for an address the customer lookup treats as the same one', function() {
    // Before internationalised addresses were accepted, this one could only be stored in punycode form.
    Db::insert(verbb\abandonedcart\db\Table::CUSTOMERS, ['email' => 'kunde@xn--mnchen-3ya.de', 'status' => Customer::STATUS_ACTIVE]);
    $customerId = (int)Craft::$app->getDb()->getLastInsertID(verbb\abandonedcart\db\Table::CUSTOMERS);
    [$order, $recovery] = aliceInRecovery($this, 'Kunde@münchen.de');

    expect($recovery->customerId)->toBe($customerId);

    // A change to the cart that leaves its address alone only moves the remaining emails later, and they still go out.
    $cart = Order::find()->id($order->id)->status(null)->one();
    $cart->getLineItems()[0]->qty = 2;
    expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();
    AbandonedCart::$plugin->getRecoveries()->run();
    $before = $this->sentMailCount();

    expect(AbandonedCart::$plugin->getAttempts()->sendNow(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)))->toBe('sent')
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->status)->toBe(Recovery::STATUS_ACTIVE);
});

it('keeps emailing a cart enrolled under the customer record MySQL’s collation matched', function() {
    if (!Craft::$app->getDb()->getIsMysql()) {
        $this->markTestSkipped('Only MySQL’s default collation treats these addresses as the same.');
    }

    $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('jorg@example.de');
    $before = $this->sentMailCount();
    [$order, $recovery] = aliceInRecovery($this, 'jörg@example.de');

    expect($recovery->customerId)->toBe($customer->id)
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->status)->toBe(Recovery::STATUS_ACTIVE);
});

it('counts an email address change in the Overview’s reasons', function() {
    $method = new ReflectionMethod(OverviewController::class, '_reasonData');
    $rows = $method->invoke(new OverviewController('overview', AbandonedCart::$plugin), ['ended' => [Recovery::END_EMAIL_CHANGED => 2], 'failed' => 0]);

    expect(array_column($rows, 'count', 'key'))->toBe(['emailChanged' => 2]);
});
