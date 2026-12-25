<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;

use craft\db\Migration;

use yii\db\Expression;

/**
 * Records each sequence's Abandoned After at the moment it was switched on, which decides the carts that are too old
 * for it. It used to be worked out from the current time, so making that longer brought in old carts.
 */
class m261224_000000_sequence_start_abandoned_after extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes')) {
            $this->addColumn(Table::SEQUENCES, 'enrollmentAbandonedAfterMinutes', $this->integer()->after('enrollmentStartedAt'));
        }

        // The time in place at the switch-on wasn't kept, so sequences that are on get their current one, which they've
        // been using until now. Those that are off get theirs when they're switched on. MySQL keeps the column when an
        // update stops here, so running this again still fills the ones left empty.
        $this->update(Table::SEQUENCES, [
            'enrollmentAbandonedAfterMinutes' => new Expression('COALESCE([[abandonedAfterMinutes]], ' . AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes . ')'),
        ], ['enabled' => true, 'enrollmentAbandonedAfterMinutes' => null], [], false);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261224_000000_sequence_start_abandoned_after cannot be reverted.\n";

        return false;
    }
}
