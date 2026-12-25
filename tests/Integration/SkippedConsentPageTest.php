<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\SkippedCart;

use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Lightswitch;
use craft\helpers\StringHelper;
use craft\models\FieldLayoutTab;
use craft\web\View;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

beforeEach(fn() => $this->forgetFieldLayouts());
afterEach(fn() => $this->forgetFieldLayouts());

it('explains a cart skipped for consent in words that hold wherever the consent field is', function(string $type) {
    $fields = Craft::$app->getFields();
    $field = new Lightswitch(['name' => 'Cart Reminders', 'handle' => 'cartReminders' . StringHelper::randomString(6)]);
    expect($fields->saveField($field))->toBeTrue();

    $layout = $fields->getLayoutByType($type);
    $layout->setTabs(array_merge($layout->getTabs(), [new FieldLayoutTab(['name' => 'Consent', 'layout' => $layout, 'elements' => [new CustomField($field, ['uid' => StringHelper::UUID()])]])]));
    expect($fields->saveLayout($layout, false))->toBeTrue();

    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('not.asked@example.test');
    AbandonedCart::$plugin->getRecoveries()->run();

    $id = (int)(new Query())->select(['id'])->from([Table::SKIPPED_CARTS])->where(['orderId' => $order->id])->scalar();
    $skipped = AbandonedCart::$plugin->getRecoveries()->getSkippedCartById($id);
    expect($skipped->reason)->toBe(SkippedCart::REASON_NO_CONSENT);

    // Craft's control panel layout needs a web request, so only the page's explanations are rendered, from its own source.
    $view = Craft::$app->getView();
    $source = file_get_contents($view->resolveTemplate('abandoned-cart/carts/_skipped', View::TEMPLATE_MODE_CP));
    expect(preg_match('/{% set explanations = {.*?\n} %}/s', $source, $explanations))->toBe(1);

    $html = $view->renderString($explanations[0] . '{{ explanations[skipped.reason] }}', [
        'skipped' => $skipped,
        'order' => $order,
        'cart' => CartSummary::fromOrder($order),
    ], View::TEMPLATE_MODE_CP);

    // The order has no such field when the store asks on the customer's account.
    expect($html)->toContain('The consent field wasn’t switched on for this customer, so no email will be sent.')
        ->not->toContain('for this order');
})->with([
    'on the customer’s account' => [User::class],
    'on the order' => [Order::class],
]);
