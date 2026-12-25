<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\services\Activities;

use craft\helpers\Db;

// Like LegacyRecoveryLinkTest.php, this upgrades a 4.x install with the helpers in UpgradeTest.php. journeyClicks() comes
// from EngineTest.php.
uses(verbb\abandonedcart\tests\Integration\UpgradeTestCase::class);

function historyClicks(Recovery $recovery): int
{
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    return count(array_keys($types, Activities::TYPE_CLICKED, true));
}

it('shows a click imported from 4.x in the cart’s Journey, on the last reminder 4.x sent', function() {
    $orders = [];

    try {
        $orders['clicked'] = $this->createCart('clicked.4x@example.test', idleMinutes: 300);
        $orders['notClicked'] = $this->createCart('not.clicked.4x@example.test', idleMinutes: 300);
        $orders['bought'] = $this->completeOrder($this->createCart('bought.4x@example.test', idleMinutes: 300));

        rebuildLegacyInstall([
            'restoreExpiryHours' => 72,
            'firstReminderDelay' => 2,
            'secondReminderDelay' => 26,
            'recipientCooldownHours' => 48,
            'disableSecondReminder' => false,
            'blacklist' => '',
        ], true);

        $hoursAgo = static fn(int $hours): DateTime => new DateTime("-$hours hours");
        $partWay = ['firstReminder' => true, 'isSent' => true, 'dateCreated' => $hoursAgo(5), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(3))];
        insertLegacyCart($orders['clicked'], ['clicked' => true, 'recipientKey' => 'clicked.4x@example.test'] + $partWay);
        insertLegacyCart($orders['notClicked'], ['recipientKey' => 'not.clicked.4x@example.test'] + $partWay);
        insertLegacyCart($orders['bought'], ['firstReminder' => true, 'secondReminder' => true, 'isSent' => true, 'clicked' => true, 'isRecovered' => true, 'dateCreated' => $hoursAgo(40), 'dateLastSent' => Db::prepareDateForDb($hoursAgo(2)), 'recipientKey' => 'bought.4x@example.test']);

        upgradeToFive();

        $clicked = recoveryForOrder($orders['clicked']);
        $notClicked = recoveryForOrder($orders['notClicked']);
        $bought = recoveryForOrder($orders['bought']);

        expect(journeyClicks($clicked))->toBe([$clicked->getAttempts()[0]->id])
            ->and(journeyClicks($notClicked))->toBe([])
            ->and($bought->clickedBeforeOrder)->toBeTrue()
            ->and(journeyClicks($bought))->toBe([$bought->getAttempts()[1]->id])
            // Full History gives each line a time, and 4.x didn't record when the customer clicked.
            ->and(historyClicks($clicked))->toBe(0)
            ->and(historyClicks($bought))->toBe(0);

        // Following a 4.x link after the upgrade counts for the same reminder, and a link that doesn't restore the cart doesn't.
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $recoveries->recordVisit($clicked, $clicked->getAttempts()[0], 'restored');
        $recoveries->recordVisit($notClicked, $notClicked->getAttempts()[0], 'expired');

        expect(journeyClicks($clicked))->toBe([$clicked->getAttempts()[0]->id])
            ->and(historyClicks($clicked))->toBe(1)
            ->and(journeyClicks($notClicked))->toBe([]);
    } finally {
        restoreFreshInstall($orders);
    }
});
