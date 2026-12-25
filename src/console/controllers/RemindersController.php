<?php
namespace verbb\abandonedcart\console\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\services\Runs;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;

use yii\console\ExitCode;

/**
 * The 4.x console command, kept while compatibility mode is on so existing cron jobs keep working.
 *
 * @deprecated in 5.0.0. Use `abandoned-cart/recoveries/run` instead.
 */
class RemindersController extends Controller
{
    // Properties
    // =========================================================================

    /**
     * Mutes the command's output, as 4.x's `--silent` option did, so cron lines that pass it keep running.
     */
    public bool $silent = false;


    // Public Methods
    // =========================================================================

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        $options[] = 'silent';

        return $options;
    }

    /**
     * Runs the 5.0 scheduler. Replace it in cron with `php craft abandoned-cart/recoveries/run`.
     */
    public function actionScheduleEmails(): int
    {
        if (!AbandonedCart::$plugin->getSettings()->compatibilityMode) {
            $this->stderr('abandoned-cart/reminders/schedule-emails was removed in 5.0. Run abandoned-cart/recoveries/run instead.' . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Yii calls actions in a way that hides the calling file, and Craft can't store a warning without one, so it's given here.
        Craft::$app->getDeprecator()->log('abandoned-cart/reminders/schedule-emails', '`php craft abandoned-cart/reminders/schedule-emails` is deprecated. Run `php craft abandoned-cart/recoveries/run` from cron instead.', __FILE__, __LINE__);

        // `recoveries/run` always prints its summary, so a silent run calls the scheduler directly. The deprecation is
        // still logged above, and the error for compatibility mode being off is still printed.
        if ($this->silent) {
            AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_CONSOLE);

            return ExitCode::OK;
        }

        $this->stdout('abandoned-cart/reminders/schedule-emails is deprecated. Run abandoned-cart/recoveries/run instead.' . PHP_EOL, Console::FG_YELLOW);

        return $this->run('recoveries/run');
    }
}
