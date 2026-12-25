<?php

use verbb\abandonedcart\AbandonedCart;

use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\LightswitchFieldConditionRule;
use craft\fields\Lightswitch;
use craft\helpers\StringHelper;
use craft\models\FieldLayoutTab;

use craft\commerce\elements\conditions\orders\OrderCondition;
use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Commerce's order condition as it was before 5.1.1, when the class didn't set its own element type.
 */
class OrderConditionWithoutElementType extends OrderCondition
{
    public ?string $elementType = null;
}

/**
 * Adds a lightswitch field to the order field layout, then runs `$test` with it while Craft creates Commerce's order
 * condition as the older class.
 */
function withOlderOrderCondition(Closure $test): void
{
    $fields = Craft::$app->getFields();
    $field = new Lightswitch(['name' => 'Trade Account', 'handle' => 'orderCondition' . StringHelper::randomString(6)]);
    expect($fields->saveField($field))->toBeTrue();

    $layout = $fields->getLayoutByType(Order::class);
    $element = new CustomField($field, ['uid' => StringHelper::UUID()]);
    $layout->setTabs(array_merge($layout->getTabs(), [new FieldLayoutTab(['name' => 'Order Condition', 'layout' => $layout, 'elements' => [$element]])]));
    expect($fields->saveLayout($layout, false))->toBeTrue();

    Craft::$container->set(OrderCondition::class, OrderConditionWithoutElementType::class);

    try {
        $test($field, $element);
    } finally {
        Craft::$container->clear(OrderCondition::class);
    }
}

it('offers the order’s custom fields in Custom Rules when Commerce’s order condition doesn’t set its own element type', function() {
    $this->forgetFieldLayouts();

    try {
        withOlderOrderCondition(function() {
            $condition = AbandonedCart::$plugin->getAudiences()->createOrderCondition();
            $fieldRules = array_filter($condition->getSelectableConditionRules(), static fn($rule): bool => $rule instanceof LightswitchFieldConditionRule);

            expect($condition)->toBeInstanceOf(OrderConditionWithoutElementType::class)
                ->and(array_map(static fn($rule): string => $rule->getLabel(), array_values($fieldRules)))->toContain('Trade Account');
        });
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('loads a saved order field rule, and saves it with the element type, whichever element type it was saved with', function(array $saved) {
    $this->forgetFieldLayouts();

    try {
        withOlderOrderCondition(function(Lightswitch $field, CustomField $element) use ($saved) {
            $rule = ['class' => LightswitchFieldConditionRule::class, 'uid' => StringHelper::UUID(), 'value' => true, 'fieldUid' => $field->uid, 'layoutElementUid' => $element->uid];
            $config = AbandonedCart::$plugin->getAudiences()->createOrderCondition($saved + ['conditionRules' => [$rule]])->getConfig();

            expect(array_column($config['conditionRules'], 'uid'))->toBe([$rule['uid']])
                ->and($config['elementType'])->toBe(Order::class);
        });
    } finally {
        $this->forgetFieldLayouts();
    }
})->with([
    'the order type' => [['elementType' => Order::class]],
    'a null type' => [['elementType' => null]],
    'no type' => [[]],
    // The rule builder posts the rest of the condition as JSON under `config`.
    'a null type posted by the rule builder' => [['config' => '{"elementType":null,"fieldContext":"global"}']],
]);
