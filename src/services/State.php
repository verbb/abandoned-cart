<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\db\Table;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;

/**
 * Small operational values that aren't settings, such as when the scheduler last ran.
 */
class State extends Component
{
    // Constants
    // =========================================================================

    public const LAST_RUN_AT = 'lastRunAt';
    // When the last run that wasn't Run Now started, which System Status judges the scheduler from.
    public const LAST_SCHEDULED_RUN_AT = 'lastScheduledRunAt';
    public const LAST_RUN_SUMMARY = 'lastRunSummary';
    public const LAST_QUEUED_AT = 'lastQueuedAt';
    // When a run last started, finished or was found still working, so the queue fallback can hold off while one is.
    public const LAST_RUN_ACTIVITY_AT = 'lastRunActivityAt';
    public const TEST_SENT_AT = 'testSentAt';
    public const EMAILS_REVIEWED_AT = 'emailsReviewedAt';
    public const FIRST_SENT_AT = 'firstSentAt';
    public const CLI_PHP_BINARY = 'cliPhpBinary';
    public const ENROLLMENT_CURSOR = 'enrollmentCursor';
    // The latest cutoff the history purge has used. Records of carts last changed before it may have been removed.
    public const HISTORY_PURGED_BEFORE = 'historyPurgedBefore';


    // Public Methods
    // =========================================================================

    public function get(string $name, mixed $default = null): mixed
    {
        $value = (new Query())->select(['value'])->from([Table::STATE])->where(['name' => $name])->scalar();

        return $value === false || $value === null ? $default : Json::decode($value);
    }

    public function set(string $name, mixed $value): void
    {
        Db::upsert(Table::STATE, ['name' => $name, 'value' => Json::encode($value)], ['value' => Json::encode($value)]);
    }
}
