<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

/**
 * Indexes recoveries and customers by `uid`. A recovery link finds its cart by the recovery's `uid`, and an unsubscribe
 * link finds its customer by the customer's. Without these, every click read the whole table, which for customers
 * grows for as long as the store trades.
 */
class m261221_000000_uid_indexes extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::RECOVERIES, ['uid']);
        $this->createIndexIfMissing(Table::CUSTOMERS, ['uid']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261221_000000_uid_indexes cannot be reverted.\n";

        return false;
    }
}
