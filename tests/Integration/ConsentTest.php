<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SystemStatusController;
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
