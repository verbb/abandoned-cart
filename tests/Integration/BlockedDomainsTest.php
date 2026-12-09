<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function blockedDomainRecovery(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

function blockedDomainStatuses(Recovery $recovery): array
{
    return array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts());
}

function blockedDomainReasons(Recovery $recovery): array
{
    return array_map(fn(Attempt $attempt) => $attempt->failureReason, $recovery->getAttempts());
}

it('stops emailing a recovery under way once its domain is blocked', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('scheduled@staff.example', idleMinutes: 90);
    $this->createCart('send.now@staff.example', idleMinutes: 90);
    $this->createCart('still.welcome@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(blockedDomainStatuses(blockedDomainRecovery('scheduled@staff.example')))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED]);

    AbandonedCart::$plugin->getSettings()->blockedDomains = ['staff.example'];
    $before = $this->sentMailCount();

    // Send Now on a cart at the blocked domain.
    $sendNow = AbandonedCart::$plugin->getAttempts()->sendNow(blockedDomainRecovery('send.now@staff.example'));

    // Email 2 falls due for every cart.
    $summary = AbandonedCart::$plugin->getRecoveries()->run(new DateTime('+25 hours'));

    $scheduled = blockedDomainRecovery('scheduled@staff.example');
    $manual = blockedDomainRecovery('send.now@staff.example');
    $welcome = blockedDomainRecovery('still.welcome@example.test');

    // The Overview's "Why Carts Didn't Recover" groups, from the private builder the Overview uses.
    $reasons = AbandonedCart::$plugin->getReports()->getOutcomeReasons(new DateTime('-30 days'), new DateTime('+1 day'));
    $groups = (new ReflectionMethod(OverviewController::class, '_reasonData'))->invoke(new OverviewController('overview', AbandonedCart::$plugin), $reasons);

    expect($sendNow)->toBe('cancelled')
        ->and($scheduled->status)->toBe(Recovery::STATUS_ENDED)
        ->and($scheduled->endReason)->toBe(Recovery::END_BLOCKED_DOMAIN)
        ->and(blockedDomainStatuses($scheduled))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        // The email that fell due and the one after it both say why they weren't sent.
        ->and(blockedDomainReasons($scheduled))->toBe([null, 'blocked domain', 'blocked domain'])
        ->and($manual->status)->toBe(Recovery::STATUS_ENDED)
        ->and($manual->endReason)->toBe(Recovery::END_BLOCKED_DOMAIN)
        ->and(blockedDomainStatuses($manual))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        ->and($manual->getEndReasonLabel())->toBe('Blocked domain')
        ->and(blockedDomainReasons($manual))->toBe([null, 'blocked domain', 'blocked domain'])
        // Both blocked-domain ends are counted under Stopped by staff.
        ->and(array_column($groups, 'count', 'key'))->toBe(['stopped' => 2])
        // A cart at another domain carries on, so its email 2 is the only one sent.
        ->and($welcome->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and(blockedDomainStatuses($welcome))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED])
        ->and($summary['sent'])->toBe(1)
        ->and($this->sentMailCount())->toBe($before + 1);
});
