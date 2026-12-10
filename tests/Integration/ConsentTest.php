<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\SkippedCart;

use craft\commerce\elements\Order;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Lightswitch;
use craft\helpers\StringHelper;
use craft\models\FieldLayoutTab;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

beforeEach(fn() => $this->forgetFieldLayouts());
afterEach(fn() => $this->forgetFieldLayouts());

/**
 * Saves a Lightswitch field and places it in the field layout for `$type` once for each handle in `$layoutHandles`.
 * A handle that differs from the field's own is the per-layout handle override from Craft's field layout designer.
 */
function consentField(string $type, array $layoutHandles): Lightswitch
{
    $field = new Lightswitch(['name' => 'Marketing Opt-in', 'handle' => 'marketingOptIn' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $layout = Craft::$app->getFields()->getLayoutByType($type);
    $elements = array_map(static fn(?string $handle): CustomField => new CustomField($field, ['uid' => StringHelper::UUID(), 'handle' => $handle]), $layoutHandles);
    $layout->setTabs(array_merge($layout->getTabs(), [new FieldLayoutTab(['name' => 'Consent', 'layout' => $layout, 'elements' => $elements])]));
    expect(Craft::$app->getFields()->saveLayout($layout, false))->toBeTrue();

    return $field;
}

function consentCheck(): array
{
    $checks = (new SystemStatusController('system-status', AbandonedCart::$plugin))->getChecks();

    return array_values(array_filter($checks, static fn(array $check): bool => $check['label'] === 'Consent'))[0];
}

function consentSkips(): array
{
    return (new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->select(['reason'])->column();
}

/**
 * The Overview setup checklist's sending step, which only reaches the consent field once Craft has a valid sender
 * address.
 */
function consentSendingCheck(): array
{
    $projectConfig = Craft::$app->getProjectConfig();
    $fromEmail = $projectConfig->get('email.fromEmail');
    $projectConfig->muteEvents = true;
    $projectConfig->set('email.fromEmail', 'shop@example.test');

    try {
        return (new ReflectionMethod(OverviewController::class, '_sendingCheck'))->invoke(new OverviewController('overview', AbandonedCart::$plugin));
    } finally {
        $projectConfig->set('email.fromEmail', $fromEmail);
        $projectConfig->muteEvents = false;
    }
}

it('reads the consent field from an order whose field layout gives it another handle', function() {
    $override = 'cartReminderConsent' . StringHelper::randomString(6);
    $field = consentField(Order::class, [$override]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    $optedIn = $this->createCart('opted.in@example.test');
    $optedIn->setFieldValue($override, true);
    expect(Craft::$app->getElements()->saveElement($optedIn, false))->toBeTrue();
    $this->backdateCart($optedIn, 120);
    $this->createCart('not.opted.in@example.test');

    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 1, 'skipped' => 1, 'sent' => 1])
        ->and(consentSkips())->toBe([SkippedCart::REASON_NO_CONSENT])
        ->and(consentCheck()['status'])->toBe(SystemStatusController::STATUS_READY);
});

it('reads the consent field from a user account whose field layout gives it another handle', function() {
    $override = 'accountConsent' . StringHelper::randomString(6);
    $field = consentField(User::class, [$override]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;

    $user = Craft::$app->getUsers()->ensureUserByEmail('account.opt.in@example.test');
    $user->setFieldValue($override, true);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('account.opt.in@example.test', $user->id);

    expect(AbandonedCart::$plugin->getRecoveries()->hasConsent($this->createCart('account.opt.in@example.test'), $customer))->toBeTrue();
});

it('needs the layout’s handle when the layout holds the consent field more than once', function() {
    $emailHandle = 'emailConsent' . StringHelper::randomString(6);
    $smsHandle = 'smsConsent' . StringHelper::randomString(6);
    $field = consentField(Order::class, [$smsHandle, $emailHandle]);
    $order = $this->createCart('sms.only@example.test');
    $order->setFieldValue($smsHandle, true);
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $customer = AbandonedCart::$plugin->getCustomers()->getOrCreateCustomer('sms.only@example.test');
    $settings = AbandonedCart::$plugin->getSettings();

    // The field's own handle could mean either switch, so neither is taken as agreement, and the status screens say so.
    $settings->consentFieldHandle = $field->handle;
    $repeated = 'Marketing Opt-in is in a field layout more than once, so it isn’t clear which to read and nobody is emailed.';
    expect(AbandonedCart::$plugin->getRecoveries()->hasConsent($order, $customer))->toBeFalse()
        ->and(consentCheck()['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and(consentCheck()['message'])->toStartWith($repeated)
        ->and(consentSendingCheck()['ok'])->toBeFalse()
        ->and(consentSendingCheck()['text'])->toStartWith($repeated)
        ->and(AbandonedCart::$plugin->getRecoveries()->getConsentField($field->handle))->toBeNull();

    // The handle the layout gives one of them reads that one, and System Status finds it too.
    $settings->consentFieldHandle = $emailHandle;
    expect(AbandonedCart::$plugin->getRecoveries()->hasConsent($order, $customer))->toBeFalse()
        ->and(consentCheck()['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and(consentCheck()['message'])->toBe('Only customers with Marketing Opt-in switched on are emailed.');

    $settings->consentFieldHandle = $smsHandle;
    expect(AbandonedCart::$plugin->getRecoveries()->hasConsent($order, $customer))->toBeTrue();
});

it('agrees with the engine about which consent fields exist on System Status and the Overview', function() {
    $override = 'cartReminderConsent' . StringHelper::randomString(6);
    $field = consentField(Order::class, [$override]);
    $settings = AbandonedCart::$plugin->getSettings();

    // The handle the order layout gives the field is found, as the engine reads it.
    $settings->consentFieldHandle = $override;
    $found = consentSendingCheck();

    expect($found['ok'])->toBeTrue()
        ->and($found['text'])->toContain('only to customers who switch on **Marketing Opt-in**')
        ->and(consentCheck()['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and(AbandonedCart::$plugin->getRecoveries()->getConsentField($override)?->handle)->toBe($override);

    // So is the field's own handle, which resolves to the layout's copy the engine reads.
    expect(AbandonedCart::$plugin->getRecoveries()->getConsentField($field->handle)?->handle)->toBe($override);

    // A handle that no field has, on its own or in a layout, is still reported.
    $settings->consentFieldHandle = 'goneConsent' . StringHelper::randomString(6);
    $missing = consentSendingCheck();

    expect($missing['ok'])->toBeFalse()
        ->and($missing['text'])->toContain('doesn’t exist')
        ->and(consentCheck()['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and(AbandonedCart::$plugin->getRecoveries()->getConsentField($settings->consentFieldHandle))->toBeNull();
});

it('keeps an unsubscribe when the customer completes the cart they unsubscribed from', function() {
    $field = consentField(Order::class, [null]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();

    // A cart is only emailed when its order's field is on, so the field is on before the customer unsubscribes.
    $consentingCart = function(string $email) use ($field): Order {
        $order = $this->createCart($email);
        $order->setFieldValue($field->handle, true);
        expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
        $this->backdateCart($order, 120);

        return $order;
    };

    $order = $consentingCart('same.cart@example.test');
    $blockedOrder = $consentingCart('same.cart.blocked@example.test');

    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 2, 'sent' => 2]);

    $customer = $customers->getCustomerByEmail('same.cart@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $blocked = $customers->getCustomerByEmail('same.cart.blocked@example.test');
    $customers->changeStatus($blocked, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    expect($customers->changeStatus($customers->getCustomerById($blocked->id), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeTrue()
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0]->endReason)->toBe(Recovery::END_UNSUBSCRIBED);

    // Buying the cart they unsubscribed from isn't a fresh opt-in, so the unsubscribe stays, under Do Not Email too.
    $this->completeOrder($order);
    $this->completeOrder($blockedOrder);
    $unsubscribed = $customers->getCustomerById($customer->id);
    $blocked = $customers->getCustomerById($blocked->id);

    expect($unsubscribed->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($unsubscribed->statusSource)->toBe(Customer::SOURCE_UNSUBSCRIBE)
        ->and($blocked->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($blocked->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED);

    // An order from another cart with the field on still undoes it.
    $other = $this->createCart('same.cart@example.test');
    $other->setFieldValue($field->handle, true);
    expect(Craft::$app->getElements()->saveElement($other, false))->toBeTrue();
    $this->completeOrder($other);
    $resubscribed = $customers->getCustomerById($customer->id);

    expect($resubscribed->status)->toBe(Customer::STATUS_ACTIVE)
        ->and($resubscribed->statusSource)->toBe(Customer::SOURCE_CHECKOUT);
});

it('restores another customer who completes the cart under their own address after its first customer unsubscribed', function() {
    $field = consentField(Order::class, [null]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();

    $order = $this->createCart('first.owner@example.test');
    $order->setFieldValue($field->handle, true);
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->backdateCart($order, 120);

    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);

    $first = $customers->getCustomerByEmail('first.owner@example.test');
    $customers->changeStatus($first, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $second = $customers->getOrCreateCustomer('second.owner@example.test');
    $customers->changeStatus($second, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    // The cart moves to another address. That customer never had it in recovery, so their opt-in on it counts.
    $order = Order::find()->id($order->id)->status(null)->one();
    $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail('second.owner@example.test'));
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->completeOrder($order);
    $second = $customers->getCustomerById($second->id);

    expect($second->status)->toBe(Customer::STATUS_ACTIVE)
        ->and($second->statusSource)->toBe(Customer::SOURCE_CHECKOUT)
        ->and($customers->getCustomerById($first->id)->status)->toBe(Customer::STATUS_UNSUBSCRIBED);
});

it('keeps an unsubscribe when the customer completes a cart whose recovery ended before they unsubscribed', function() {
    $field = consentField(Order::class, [null]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $recoveries = AbandonedCart::$plugin->getRecoveries();

    $consentingCart = function(string $email) use ($field): Order {
        $order = $this->createCart($email);
        $order->setFieldValue($field->handle, true);
        expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
        $this->backdateCart($order, 120);

        return $order;
    };

    $order = $consentingCart('finished.first@example.test');
    $blockedOrder = $consentingCart('finished.first.blocked@example.test');

    expect($recoveries->run())->toMatchArray(['enrolled' => 2, 'sent' => 2]);

    // The recovery period runs out, and the customer later uses the unsubscribe link in the email it sent.
    $customer = $customers->getCustomerByEmail('finished.first@example.test');
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];
    preg_match('#unsubscribe/([A-Za-z0-9_-]+)#', urldecode($recoveries->getUrls($recovery)['unsubscribeUrl']), $matches);
    $recoveries->endRecovery($recovery, Recovery::END_FINISHED);
    $customers->changeStatus($recoveries->resolveUnsubscribeToken($matches[1]), Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    // Staff put the other customer on Do Not Email, which ends their recovery, and they then unsubscribe too.
    $blocked = $customers->getCustomerByEmail('finished.first.blocked@example.test');
    expect($customers->changeStatus($blocked, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeTrue();
    $customers->changeStatus($customers->getCustomerById($blocked->id), Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    expect($recoveries->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_FINISHED)
        ->and($recoveries->getRecoveriesByCustomerId($blocked->id)[0]->endReason)->toBe(Recovery::END_DO_NOT_EMAIL);

    $this->completeOrder($order);
    $this->completeOrder($blockedOrder);
    $unsubscribed = $customers->getCustomerById($customer->id);
    $blocked = $customers->getCustomerById($blocked->id);

    expect($unsubscribed->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($unsubscribed->statusSource)->toBe(Customer::SOURCE_UNSUBSCRIBE)
        ->and($blocked->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($blocked->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED);
});

it('keeps an unsubscribe when the recovery of the cart they unsubscribed from was credited to another order', function() {
    $field = consentField(Order::class, [null]);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $recoveries = AbandonedCart::$plugin->getRecoveries();

    $order = $this->createCart('settled.elsewhere@example.test');
    $order->setFieldValue($field->handle, true);
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->backdateCart($order, 120);

    expect($recoveries->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);

    $customer = $customers->getCustomerByEmail('settled.elsewhere@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    // An order from another cart, without the field on, is credited to the recovery, which clears its end reason.
    $this->completeOrder($this->createCart('settled.elsewhere@example.test'));
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->endReason)->toBeNull()
        ->and($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_UNSUBSCRIBED);

    $this->completeOrder($order);
    $unsubscribed = $customers->getCustomerById($customer->id);

    expect($unsubscribed->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($unsubscribed->statusSource)->toBe(Customer::SOURCE_UNSUBSCRIBE);
});
