<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

/**
 * Indexes that let the Carts list page skipped carts by date and the Customers list total each customer's skipped carts
 * from the index alone.
 */
class m261203_010000_skipped_cart_list_indexes extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::SKIPPED_CARTS, ['abandonedAt']);
        $this->createIndexIfMissing(Table::SKIPPED_CARTS, ['customerId', 'abandonedAt']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261203_010000_skipped_cart_list_indexes cannot be reverted.\n";

        return false;
    }
}
