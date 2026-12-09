<?php
namespace verbb\abandonedcart\migrations;

use verbb\abandonedcart\db\Table;

use craft\db\Migration;

/**
 * Indexes attempts by sent date. The Overview's Emails Sent count and each email's Sent figure, shown per sequence on the
 * Overview and on the sequence page, count a window of sent dates. Without these, every load read every email sent in
 * the kept history, whichever range was picked.
 */
class m261204_000000_attempt_sent_indexes extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::ATTEMPTS, ['status', 'sentAt']);
        $this->createIndexIfMissing(Table::ATTEMPTS, ['emailId', 'status', 'sentAt']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261204_000000_attempt_sent_indexes cannot be reverted.\n";

        return false;
    }
}
