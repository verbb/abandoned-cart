<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function sendNowRecovery(string $email): Recovery
{
    $recoveries = AbandonedCart::$plugin->getRecoveries();

    return $recoveries->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
}

function sendNowStatuses(Recovery $recovery): array
{
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    return array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts());
}

/**
 * Posts the cart page's Send Now form as a control panel user. It asks for JSON, which reports the notice in the
 * response body instead of the session the console test app doesn't have; the browser's plain form post gets the same
 * notice as a flash. Returns the status code and the notice.
 */
function postSendNowForm(array $body): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'send-now-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->getHeaders()->set('Accept', 'application/json');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $response = (new CartsController('carts', AbandonedCart::$plugin))->actionSendNow();

        return [$response->getStatusCode(), $response->data['message'] ?? null];
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('sends only the email the cart page offered when Send Now is posted twice', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('double.click@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $recovery = sendNowRecovery('double.click@example.test');
    $offered = AbandonedCart::$plugin->getAttempts()->getNextScheduledAttempt($recovery);
    $gap = $recovery->getAttempts()[2]->dueAt->getTimestamp() - $offered->dueAt->getTimestamp();
    $body = ['recoveryId' => $recovery->id, 'attemptId' => $offered->id];
    $before = $this->sentMailCount();

    // A double-click, or a second tab still showing email 2, posts the same form again.
    expect($offered->position)->toBe(2)
        ->and(postSendNowForm($body))->toBe([200, 'The next email was sent.'])
        ->and(postSendNowForm($body))->toBe([400, 'Email 2 has already been sent, or is being sent.'])
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(sendNowStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED]);

    // Email 3 moved earlier once, so it keeps its gap from email 2.
    [, $sent, $third] = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->getAttempts();

    expect(abs($third->dueAt->getTimestamp() - $sent->sentAt->getTimestamp() - $gap))->toBeLessThanOrEqual(2);
});

it('doesn’t send the email after the one a run is already sending', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('run.overlap@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $attempts = AbandonedCart::$plugin->getAttempts();
    $recovery = sendNowRecovery('run.overlap@example.test');
    $offered = $attempts->getNextScheduledAttempt($recovery);
    $before = $this->sentMailCount();

    // A run holds email 2 while staff click Send Now on a page that still offers it.
    expect($attempts->claim($offered->id, new DateTime()))->not->toBeNull()
        ->and($attempts->sendNow($recovery, $offered))->toBeNull()
        ->and(postSendNowForm(['recoveryId' => $recovery->id, 'attemptId' => $offered->id]))->toBe([400, 'Email 2 has already been sent, or is being sent.'])
        ->and($this->sentMailCount())->toBe($before)
        ->and(sendNowStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENDING, Attempt::STATUS_SCHEDULED]);
});

it('keeps the general notice when sending is paused or the offered email was cancelled', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('paused.offer@example.test', idleMinutes: 90);
    $this->createCart('stopped.offer@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $attempts = AbandonedCart::$plugin->getAttempts();
    $paused = sendNowRecovery('paused.offer@example.test');
    $pausedOffer = $attempts->getNextScheduledAttempt($paused);
    $stopped = sendNowRecovery('stopped.offer@example.test');
    $stoppedOffer = $attempts->getNextScheduledAttempt($stopped);
    $notice = 'There’s no email waiting to send, or sending is paused.';
    $before = $this->sentMailCount();

    // A colleague stopped this cart's emails while the page still offered email 2.
    AbandonedCart::$plugin->getRecoveries()->endRecovery($stopped, Recovery::END_STOPPED);

    expect(postSendNowForm(['recoveryId' => $stopped->id, 'attemptId' => $stoppedOffer->id]))->toBe([400, $notice]);

    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;

    expect(postSendNowForm(['recoveryId' => $paused->id, 'attemptId' => $pausedOffer->id]))->toBe([400, $notice])
        ->and(postSendNowForm(['recoveryId' => $paused->id]))->toBe([400, $notice])
        ->and($this->sentMailCount())->toBe($before);
});

it('still sends the next scheduled email when no email is named', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('no.attempt@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $recovery = sendNowRecovery('no.attempt@example.test');
    $before = $this->sentMailCount();

    expect(AbandonedCart::$plugin->getAttempts()->sendNow($recovery))->toBe('sent')
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(sendNowStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED]);
});

it('refuses an email from another cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('first.cart@example.test', idleMinutes: 90);
    $this->createCart('second.cart@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $recovery = sendNowRecovery('first.cart@example.test');
    $other = sendNowRecovery('second.cart@example.test');
    $otherAttempt = AbandonedCart::$plugin->getAttempts()->getNextScheduledAttempt($other);
    $before = $this->sentMailCount();

    expect(AbandonedCart::$plugin->getAttempts()->sendNow($recovery, $otherAttempt))->toBeNull()
        ->and(fn() => postSendNowForm(['recoveryId' => $recovery->id, 'attemptId' => $otherAttempt->id]))->toThrow(yii\web\NotFoundHttpException::class)
        ->and($this->sentMailCount())->toBe($before)
        ->and(sendNowStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and(sendNowStatuses($other))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED]);
});
