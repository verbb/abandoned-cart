<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

/**
 * Indexes each sequence's carts by the date they were abandoned, which is how the Carts list pages them. Without this,
 * MySQL can walk every recovery from the newest back until it has a page, which for a sequence that stopped taking
 * carts long ago reads most of the kept history.
 */
class m261222_000000_sequence_date_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::RECOVERIES, ['sequenceId', 'abandonedAt']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261222_000000_sequence_date_index cannot be reverted.\n";

        return false;
    }
}
