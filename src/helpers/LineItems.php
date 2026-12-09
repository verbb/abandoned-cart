<?php
namespace verbb\abandonedcart\helpers;

use BackedEnum;

use craft\commerce\base\PurchasableInterface;
use craft\commerce\models\LineItem;

class LineItems
{
    // Static Methods
    // =========================================================================

    /**
     * A line item's purchasable, or null when it has none. Commerce 5.1+ custom line items have no purchasable, and
     * their `getPurchasable()` throws, so callers use this instead. Their `type` property and `LineItemType` enum
     * don't exist in Commerce 5.0, so the type is checked by its value.
     */
    public static function getPurchasable(LineItem $lineItem): ?PurchasableInterface
    {
        $type = property_exists($lineItem, 'type') ? $lineItem->type : null;

        if ($type instanceof BackedEnum && $type->value === 'custom') {
            return null;
        }

        return $lineItem->getPurchasable();
    }
}
