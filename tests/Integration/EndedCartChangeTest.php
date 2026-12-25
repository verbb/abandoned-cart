<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\commerce\elements\Order;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

// A cart the customer changes between two runs, whose recovery ends before the second one. The cart was left 6.5 hours ago
// and entered recovery about an hour later. The change is a real Commerce save, so its dates are Commerce's own.

/**
 * What a customer changing a quantity does.
 */
function changeEndingCart(Order $order): Order
{
    $order = Order::find()->id($order->id)->status(null)->one();
    $item = $order->getLineItems()[0];
    $item->qty++;
    $order->setLineItems([$item]);

    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();

    return Order::find()->id($order->id)->status(null)->one();
}

function endingCartRecoveries(Order $order): array
{
    $ids = (new Query())->select(['id'])->from([Table::RECOVERIES])->where(['orderId' => $order->id])->orderBy(['id' => SORT_ASC])->column();

    return array_map(static fn($id): Recovery => AbandonedCart::$plugin->getRecoveries()->getRecoveryById((int)$id), $ids);
}

/**
 * Posts Stop Emails as the cart's page does.
 */
function postStopEmails(Recovery $recovery): void
{
    $app = Craft::$app;
    $user = new User(['username' => 'stop-' . StringHelper::randomString(8), 'email' => strtolower(StringHelper::randomString(8)) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false, 'enableCsrfValidation' => false]);
    $request->setBodyParams(['recoveryId' => $recovery->id]);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->getHeaders()->set('Accept', 'application/json');
    [$originalRequest, $originalResponse, $originalUser] = [$app->get('request'), $app->get('response'), $app->getUser()->getIdentity()];
    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        expect((new CartsController('carts', AbandonedCart::$plugin))->actionStop()->getStatusCode())->toBe(200);
    } finally {
        $app->getUser()->setIdentity($originalUser);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Runs the scheduler over the two days after the end, and returns how many carts entered recovery and emails were sent.
 */
function runAfterEnding(): array
{
    $totals = ['enrolled' => 0, 'sent' => 0];

    foreach (['+2 minutes', '+63 minutes', '+68 minutes', '+26 hours', '+50 hours'] as $when) {
        $summary = AbandonedCart::$plugin->getRecoveries()->run(new DateTime($when));
        $totals['enrolled'] += $summary['enrolled'];
        $totals['sent'] += $summary['sent'];
    }

    return $totals;
}

it('keeps a cart out of recovery when it changed just before its recovery ended', function(string $ending, ?string $reason) {
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $settings = AbandonedCart::$plugin->getSettings();
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();

    if ($ending === 'late order') {
        $sequence->attributionWindowMinutes = 60;
    }

    $this->turnOn($sequence, '-10 days');
    $settings->deliveryPaused = $ending === 'early order';
    $order = $this->createCart('ending@example.test', idleMinutes: 390);
    $recoveries->run(new DateTime('-325 minutes'));
    $changed = changeEndingCart($order);

    switch ($ending) {
        case 'stop':
            postStopEmails(endingCartRecoveries($order)[0]);
            break;
        case 'delete':
            Craft::$app->getElements()->deleteElement($changed);
            $recoveries->run();
            Craft::$app->getElements()->restoreElement(Order::find()->id($order->id)->trashed(true)->status(null)->one());
            break;
        default:
            $this->completeOrder($this->createCart('ending@example.test', $this->createVariant(40), idleMinutes: 0));
    }

    $settings->deliveryPaused = false;
    $ended = endingCartRecoveries($order)[0];

    expect($ended->status)->toBe($reason === null ? Recovery::STATUS_RECOVERED : Recovery::STATUS_ENDED)
        ->and($ended->endReason)->toBe($reason)
        ->and(runAfterEnding())->toBe(['enrolled' => 0, 'sent' => 0])
        ->and(endingCartRecoveries($order))->toHaveCount(1)
        // As when a run comes between the change and the end, the recovery has the cart's time and value at the change.
        ->and($ended->abandonedAt->getTimestamp())->toBeGreaterThan((new DateTime('-5 minutes'))->getTimestamp())
        ->and((float)$ended->cartTotal)->toEqual((float)$changed->getTotal());
})->with([
    'staff stopped its emails' => ['stop', Recovery::END_STOPPED],
    'the customer ordered from another cart' => ['order', null],
    'the customer ordered from another cart before any email' => ['early order', Recovery::END_COMPLETED_BEFORE_EMAIL],
    'the customer ordered from another cart after the attribution window' => ['late order', Recovery::END_COMPLETED_OUTSIDE_WINDOW],
    'staff deleted it, then restored it' => ['delete', Recovery::END_ORDER_REMOVED],
]);

it('starts a cart again when the customer changes it after its recovery ended', function(bool $byOrder) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('after.ending@example.test', idleMinutes: 390);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-325 minutes'));

    // Changed 30 minutes ago too, with no run before the end.
    changeEndingCart($order);
    $this->backdateCart($order, 30);

    if ($byOrder) {
        $this->completeOrder($this->createCart('after.ending@example.test', $this->createVariant(40), idleMinutes: 0));
    } else {
        postStopEmails(endingCartRecoveries($order)[0]);
    }

    changeEndingCart($order);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('+63 minutes'));
    $recoveries = endingCartRecoveries($order);

    expect($recoveries)->toHaveCount(2)
        ->and($recoveries[0]->getIsActive())->toBeFalse()
        ->and($recoveries[1]->getIsActive())->toBeTrue();
})->with([
    'staff stopped its emails' => [false],
    'the customer ordered from another cart' => [true],
]);

it('picks up a cart changed between the end of its recovery period and the next run', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('after.period@example.test', idleMinutes: 390);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-325 minutes'));
    Db::update(Table::RECOVERIES, ['expiresAt' => Db::prepareDateForDb(new DateTime('-30 minutes'))], ['orderId' => $order->id], [], false);

    changeEndingCart($order);
    AbandonedCart::$plugin->getRecoveries()->run();
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('+63 minutes'));
    $recoveries = endingCartRecoveries($order);

    expect($recoveries)->toHaveCount(2)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_EXPIRED)
        ->and($recoveries[1]->getIsActive())->toBeTrue();
});

it('still picks a cart up for its new email address when staff stop its emails just after the address changed', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('old.address@example.test', idleMinutes: 390);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-325 minutes'));

    $order = Order::find()->id($order->id)->status(null)->one();
    $order->setEmail('new.address@example.test');

    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();

    postStopEmails(endingCartRecoveries($order)[0]);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('+63 minutes'));
    $recoveries = endingCartRecoveries($order);

    expect($recoveries)->toHaveCount(2)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_STOPPED)
        ->and($recoveries[1]->getIsActive())->toBeTrue()
        ->and($recoveries[1]->getCustomer()?->email)->toBe('new.address@example.test');
});

it('keeps the time a cart was abandoned when only its element was saved before the end', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('unchanged@example.test', idleMinutes: 390);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-325 minutes'));
    $abandonedAt = endingCartRecoveries($order)[0]->abandonedAt;

    // Saving a cart's addresses and restoring it from the trash move the element's date, not the order's own.
    Db::update('{{%elements}}', ['dateUpdated' => Db::prepareDateForDb(new DateTime())], ['id' => $order->id], [], false);
    postStopEmails(endingCartRecoveries($order)[0]);

    expect(endingCartRecoveries($order)[0]->abandonedAt)->toEqual($abandonedAt)
        ->and(endingCartRecoveries($order)[0]->endReason)->toBe(Recovery::END_STOPPED);
});

it('keeps the time the customer changed a cart that staff then trashed, restored and stopped', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('restored.ending@example.test', idleMinutes: 390);
    AbandonedCart::$plugin->getRecoveries()->run(new DateTime('-325 minutes'));

    // The customer changed it 30 minutes ago. Restoring it now only moves the element's date.
    $total = (float)changeEndingCart($order)->getTotal();
    $this->backdateCart($order, 30);
    $changed = Order::find()->id($order->id)->status(null)->one();
    $changedAt = clone $changed->dateUpdated;
    Craft::$app->getElements()->deleteElement($changed);
    Craft::$app->getElements()->restoreElement(Order::find()->id($order->id)->trashed(true)->status(null)->one());
    postStopEmails(endingCartRecoveries($order)[0]);
    $ended = endingCartRecoveries($order)[0];

    expect($ended->abandonedAt)->toEqual($changedAt)
        ->and((float)$ended->cartTotal)->toEqual($total)
        ->and(runAfterEnding())->toBe(['enrolled' => 0, 'sent' => 0]);
});
