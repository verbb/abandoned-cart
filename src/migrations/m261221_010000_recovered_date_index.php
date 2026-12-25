<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

/**
 * Indexes recovered carts by the date they were recovered. The Overview's revenue chart totals a range of recovered
 * dates, and its Recent Recoveries shows the latest ones. Without this, both read every recovered cart in the kept
 * history, whichever range was picked.
 */
class m261221_010000_recovered_date_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::RECOVERIES, ['status', 'recoveredAt']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261221_010000_recovered_date_index cannot be reverted.\n";

        return false;
    }
}
