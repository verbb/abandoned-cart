<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;
use craft\helpers\Db;

/**
 * Indexes the foreign key columns that had none. PostgreSQL doesn't index foreign keys itself, so each cart Commerce
 * purged and each attempt the history purge or Delete Customer removed scanned a whole table. MySQL already has an
 * index from the foreign key, so nothing changes there.
 */
class m261203_000000_foreign_key_indexes extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        foreach ([
            [Table::RECOVERIES, 'recoveredOrderId'],
            [Table::VISITS, 'attemptId'],
            [Table::ACTIVITIES, 'attemptId'],
        ] as [$table, $column]) {
            if (!Db::findIndex($table, [$column], false, $this->db)) {
                $this->createIndex(null, $table, [$column]);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261203_000000_foreign_key_indexes cannot be reverted.\n";

        return false;
    }
}
