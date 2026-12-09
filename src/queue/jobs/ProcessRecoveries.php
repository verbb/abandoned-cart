<?php
namespace verbb\abandonedcart\queue\jobs;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\services\Runs;

use Craft;
use craft\queue\BaseJob;

class ProcessRecoveries extends BaseJob
{
    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        // A run queued shortly before the plugin was disabled or uninstalled can still be in the queue. There's
        // nothing to send while the plugin is off, so finish quietly rather than leave a failing job behind.
        if (!AbandonedCart::$plugin) {
            Craft::info('Skipped a queued Abandoned Cart run because the plugin isn’t enabled.', __METHOD__);

            return;
        }

        AbandonedCart::$plugin->getRecoveries()->run(null, Runs::TRIGGER_QUEUE);
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads the description before and after running the job, and a disabled plugin's translations aren't
        // registered, so translating then would throw and leave the job stuck as reserved.
        if (!AbandonedCart::$plugin) {
            return 'Sending abandoned cart emails';
        }

        return Craft::t('abandoned-cart', 'Sending abandoned cart emails');
    }
}
