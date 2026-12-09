<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

use yii\db\Expression;

/**
 * Records the discount code each email showed when it was sent, so its link applies that code even after the email is
 * changed or deleted.
 */
class m261202_000000_attempt_discount_code extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::ATTEMPTS, 'discountCode')) {
            $this->addColumn(Table::ATTEMPTS, 'discountCode', $this->string()->after('subject'));

            // Emails already sent keep their email's current code, which is what their links have applied until now.
            // Those whose email was deleted already applied no code, so they stay empty.
            $this->update(Table::ATTEMPTS, [
                'discountCode' => new Expression('(SELECT [[e.discountCode]] FROM ' . Table::EMAILS . ' [[e]] WHERE [[e.id]] = ' . Table::ATTEMPTS . '.[[emailId]])'),
            ], ['and', ['status' => 'sent'], ['not', ['emailId' => null]]], [], false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261202_000000_attempt_discount_code cannot be reverted.\n";

        return false;
    }
}
