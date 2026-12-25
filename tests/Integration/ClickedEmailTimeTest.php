<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

use craft\helpers\Db;

// followFirstEmailLink() comes from EngineTest.php, and retriedCartPage() from RetriedEmailWindowTest.php.
uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The label of email 1's step in the Journey on the cart's page, and the text below it.
 */
function firstEmailStep(Recovery $recovery): array
{
    preg_match_all('#<li class="ac-journey--\w+">\s*<strong>(.*?)</strong>\s*<span>(.*?)</span>#s', retriedCartPage($recovery), $steps, PREG_SET_ORDER);

    return array_map('html_entity_decode', array_slice($steps[1] ?? [], 1));
}

it('says that the time below a clicked email in a cart’s Journey is when it was sent', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('clicked.time@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('clicked.time@example.test');
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
    $attemptId = $recovery->getAttempts()[0]->id;

    // The email went out three days before the customer follows its link.
    $sentAt = new DateTime('-3 days');
    $sentTime = Craft::$app->getFormatter()->asDatetime($sentAt, 'short');
    Db::update(Table::ATTEMPTS, ['sentAt' => Db::prepareDateForDb($sentAt)], ['id' => $attemptId], [], false);

    expect(firstEmailStep($recovery))->toBe(['Email 1 sent', $sentTime])
        ->and(followFirstEmailLink($recovery)[0])->toBe(['restored'])
        ->and(firstEmailStep($recovery))->toBe(['Clicked email 1', 'Sent ' . $sentTime]);

    // An email whose sending was interrupted can still arrive and be clicked, but it has no sent time to show.
    Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED, 'sentAt' => null, 'failureReason' => 'Sending was interrupted'], ['id' => $attemptId], [], false);

    expect(firstEmailStep($recovery))->toBe(['Clicked email 1', 'Sending was interrupted']);
});
