<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

class m261211_000000_reminder_subjects extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Imported and newly sent reminders also keep the subject in the recovery activity data.
        $columns = [
            [Table::EMAILS, 'subject', true],
            [Table::ATTEMPTS, 'subject', false],
            [Table::ACTIVITIES, 'data', false],
        ];
        $type = $this->db->getIsPgsql() ? 'text' : 'longtext';

        foreach ($columns as [$table, $column, $required]) {
            if ($this->db->getTableSchema($table, true)->getColumn($column)->dbType !== $type) {
                $definition = $this->longText();
                $this->alterColumn($table, $column, $required ? $definition->notNull() : $definition);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261211_000000_reminder_subjects cannot be reverted.\n";

        return false;
    }
}
