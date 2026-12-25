<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\models\SkippedCart;
use verbb\abandonedcart\services\Presets;
use verbb\abandonedcart\services\State;

use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function engine(): verbb\abandonedcart\services\Recoveries
{
    return AbandonedCart::$plugin->getRecoveries();
}

function tokenFrom(string $url): string
{
    preg_match('#(?:recover|unsubscribe)/([A-Za-z0-9_-]+)#', urldecode($url), $matches);

    return $matches[1] ?? '';
}

function attemptStatuses(Recovery $recovery): array
{
    return array_map(fn(Attempt $attempt) => $attempt->status, $recovery->getAttempts());
}

/**
 * Opens an unsubscribe link as an anonymous visitor. A body posts to it, like the confirmation form or a one-click
 * unsubscribe, and no body only opens it.
 */
function visitUnsubscribe(string $unsubscribeUrl, ?array $body = null): Response
{
    $app = Craft::$app;
    $token = tokenFrom($unsubscribeUrl);
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setUrl('/abandoned-cart/unsubscribe/' . $token);
    $request->setHostInfo('https://shop.test');

    if ($body !== null) {
        $request->setBodyParams($body);
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    }

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        return (new RecoveryController('recovery', AbandonedCart::$plugin))->actionUnsubscribe($token);
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('does nothing while every sequence is off', function() {
    $this->createCart('waiting@example.test');

    expect(engine()->run())->toMatchArray(['enrolled' => 0, 'skipped' => 0, 'sent' => 0]);
});

it('enrols an idle cart in the default sequence and sends the first email', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('amelia.hart@example.test', idleMinutes: 90);
    $before = $this->sentMailCount();

    expect(AbandonedCart::$plugin->getState()->get(State::FIRST_SENT_AT))->toBeNull();

    $summary = engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('amelia.hart@example.test')->id)[0];

    expect($summary)->toMatchArray(['enrolled' => 1, 'sent' => 1])
        ->and($recovery->orderId)->toBe($order->id)
        ->and($recovery->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and($this->sentMailCount())->toBe($before + 1)
        // The Overview's setup ends here.
        ->and(AbandonedCart::$plugin->getState()->get(State::FIRST_SENT_AT))->toBeString();
});

it('waits for a cart that hasn’t been idle long enough', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('still.shopping@example.test', idleMinutes: 20);

    expect(engine()->run())->toMatchArray(['enrolled' => 0, 'skipped' => 0]);
});

it('records why carts are skipped', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $customers->changeStatus($customers->getOrCreateCustomer('blocked@example.test'), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['competitor.example'];

    $this->createCart('blocked@example.test');
    $this->createCart('buyer@competitor.example');
    engine()->run();

    $reasons = (new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->orderBy(['reason' => SORT_ASC])->column();

    expect($reasons)->toBe([SkippedCart::REASON_BLOCKED_DOMAIN, SkippedCart::REASON_DO_NOT_EMAIL]);
});

it('gives each cart the first sequence it matches, from the top', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $highValue = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_HIGH_VALUE_CARTS), ['audienceSettings' => ['operator' => 'atLeast', 'amount' => 100]]);
    $this->turnOn($highValue);
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    $this->createCart('big@example.test', $this->createVariant(150));
    $this->createCart('small@example.test', $this->createVariant(20));
    engine()->run();

    $sequenceFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0]->sequenceId;

    expect($sequenceFor('big@example.test'))->toBe($highValue->id)
        ->and($sequenceFor('small@example.test'))->toBe(AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id);
});

it('reaches carts beyond those still waiting for a slower sequence when a run is full', function() {
    AbandonedCart::$plugin->getSettings()->maxEnrollmentsPerRun = 2;
    $sequences = AbandonedCart::$plugin->getSequences();
    $presets = AbandonedCart::$plugin->getPresets();
    $highValue = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_HIGH_VALUE_CARTS), ['audienceSettings' => ['operator' => 'atLeast', 'amount' => 100]]);
    $this->turnOn($highValue, '-3 days');
    $fallback = $sequences->getFallbackSequence();
    $fallback->abandonedAfterMinutes = 1440;
    $fallback = $this->turnOn($fallback, '-3 days');

    // Older carts that match the default sequence and wait a day for it, ahead of a cart ready for High-Value Carts.
    $small = $this->createVariant(20);
    $this->createCart('waiting.one@example.test', $small, idleMinutes: 600);
    $this->createCart('waiting.two@example.test', $small, idleMinutes: 500);
    $this->createCart('waiting.three@example.test', $small, idleMinutes: 400);
    $big = $this->createCart('big.spender@example.test', $this->createVariant(150), idleMinutes: 90);

    $first = engine()->run();
    $second = engine()->run();
    $recoveriesFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)?->id ?? 0);

    expect($first)->toMatchArray(['enrolled' => 0, 'skipped' => 0])
        ->and($second)->toMatchArray(['enrolled' => 1, 'skipped' => 0])
        ->and($recoveriesFor('big.spender@example.test')[0]->orderId)->toBe($big->id)
        ->and($recoveriesFor('big.spender@example.test')[0]->sequenceId)->toBe($highValue->id)
        // The waiting carts still wait for the first sequence they match.
        ->and($recoveriesFor('waiting.one@example.test'))->toBe([])
        ->and($recoveriesFor('waiting.three@example.test'))->toBe([]);

    // Once the later carts are done, runs go back to the oldest carts, which are enrolled when their wait is over.
    engine()->run();
    expect(engine()->run(new DateTime('+1 day')))->toMatchArray(['enrolled' => 2])
        ->and($recoveriesFor('waiting.one@example.test')[0]->sequenceId)->toBe($fallback->id)
        ->and($recoveriesFor('waiting.two@example.test')[0]->sequenceId)->toBe($fallback->id);
});

it('ignores a malformed enrolment cursor and enrols as usual', function(mixed $cursor) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('amelia.hart@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getState()->set(State::ENROLLMENT_CURSOR, $cursor);

    expect(engine()->run())->toMatchArray(['enrolled' => 1])
        ->and(AbandonedCart::$plugin->getState()->get(State::ENROLLMENT_CURSOR))->toBeNull();
})->with([
    'no date' => [['dateUpdated' => false, 'id' => 1]],
    'date as a list' => [['dateUpdated' => ['2000-01-01 00:00:00'], 'id' => 1]],
    'not a cursor' => ['2000-01-01 00:00:00'],
]);

it('enrols and emails carts with a custom line item while a Products sequence is on', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $variant = $this->createVariant();
    $products = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_THREE_REMINDERS), [
        'name' => 'Bag Carts',
        'audienceType' => Sequence::AUDIENCE_PRODUCTS,
        'audienceSettings' => ['match' => 'any', 'productIds' => [$variant->primaryOwnerId]],
    ]);
    $this->turnOn($products);
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    // Custom line items have no purchasable, so they don't count as any product.
    $this->createCustomItemCart('engraving@example.test');
    $this->createCustomItemCart('engraved.bag@example.test', $variant);
    $this->createCart('plain@example.test');

    $summary = engine()->run();
    $recoveryFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];

    expect($summary)->toMatchArray(['enrolled' => 3, 'sent' => 3, 'failed' => 0])
        ->and($recoveryFor('engraving@example.test')->sequenceId)->toBe(AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id)
        ->and($recoveryFor('engraved.bag@example.test')->sequenceId)->toBe($products->id)
        ->and(attemptStatuses($recoveryFor('engraving@example.test'))[0])->toBe(Attempt::STATUS_SENT)
        ->and(attemptStatuses($recoveryFor('engraved.bag@example.test'))[0])->toBe(Attempt::STATUS_SENT);
});

it('only takes carts abandoned after a sequence was turned on', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), 'now');
    $this->createCart('old.cart@example.test', idleMinutes: 180);

    expect(engine()->run())->toMatchArray(['enrolled' => 0, 'skipped' => 0]);
});

it('finds carts for a slower sequence switched on together with a quicker one', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $highValue = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_HIGH_VALUE_CARTS), ['audienceSettings' => ['operator' => 'atLeast', 'amount' => 200], 'abandonedAfterMinutes' => 1440]);
    $highValue = $this->turnOn($highValue, '-22 hours');
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-22 hours');

    // Changed 3 hours before both went on, so it hadn't reached High-Value's day yet, and it has now.
    $waiting = $this->createCart('considered@example.test', $this->createVariant(250), idleMinutes: 25 * 60);
    // Changed a day and an hour before both went on, so it had already reached both sequences' points.
    $backlog = $this->createCart('backlog@example.test', $this->createVariant(250), idleMinutes: 47 * 60);

    $found = array_map(fn($order) => $order->id, engine()->discover(new DateTime()));

    expect($found)->toContain($waiting->id)
        ->and($found)->not->toContain($backlog->id);

    engine()->run();
    $recoveries = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('considered@example.test')->id);

    expect($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->sequenceId)->toBe($highValue->id);
});

it('credits a recovered order to the email that was sent', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('returning@example.test', $this->createVariant(80));
    engine()->run();

    $this->completeOrder($order);
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('returning@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->creditedAttemptId)->toBe($recovery->getAttempts()[0]->id)
        ->and($recovery->orderTotal)->toEqual(80.0)
        ->and($recovery->isFirstOrder)->toBeTrue()
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

it('doesn’t credit an order completed before any email went out', function() {
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $sequence->abandonedAfterMinutes = 60;
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);
    $this->turnOn($sequence);

    // Email 1 waits an hour after abandonment, so set a long first delay.
    $first = $sequence->getEmails()[0];
    $first->delayMinutes = 600;
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    $order = $this->createCart('quick.buyer@example.test', idleMinutes: 90);
    engine()->run();
    $this->completeOrder($order);

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('quick.buyer@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_ENDED)
        ->and($recovery->endReason)->toBe(Recovery::END_COMPLETED_BEFORE_EMAIL);
});

it('holds a sequence’s emails while it’s off and sends them when it’s back on', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->delayMinutes = 600;
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    $order = $this->createCart('paused@example.test', idleMinutes: 90);
    $recovery = engine()->enroll($order, new DateTime());

    // Switch off, then let the first email fall due.
    $sequence->enabled = false;
    $sequences->saveSequence($sequence);
    craft\helpers\Db::update('{{%abandonedcart_attempts}}', ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-5 minutes'))], ['recoveryId' => $recovery->id, 'position' => 1]);

    $held = AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());

    $sequence->enabled = true;
    $sequences->saveSequence($sequence);
    $released = AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());

    expect($held['sent'])->toBe(0)
        ->and($released['sent'])->toBe(1);
});

it('stops a sequence when the customer unsubscribes and remembers the choice', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('leaving@example.test');
    engine()->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('leaving@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $urls = engine()->getUrls($recovery);
    $token = tokenFrom($urls['unsubscribeUrl']);

    expect(engine()->resolveUnsubscribeToken($token)?->id)->toBe($customer->id)
        ->and(engine()->resolveUnsubscribeToken('nonsense'))->toBeNull();

    AbandonedCart::$plugin->getCustomers()->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($recovery->endReason)->toBe(Recovery::END_UNSUBSCRIBED)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

it('keeps an unsubscribe made while on Do Not Email, from the form or one click', function(array $body) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('blocked.then.left@example.test');
    engine()->run();

    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getCustomerByEmail('blocked.then.left@example.test');
    $unsubscribeUrl = engine()->getUrls(engine()->getRecoveriesByCustomerId($customer->id)[0])['unsubscribeUrl'];
    expect($customers->changeStatus($customer, Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF, 'Asked by phone'))->toBeTrue();

    expect(visitUnsubscribe($unsubscribeUrl, $body)->getStatusCode())->toBe(200);

    // Do Not Email stays in force, with the unsubscribe kept underneath it.
    $blocked = $customers->getCustomerById($customer->id);

    expect($blocked->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($blocked->statusNote)->toBe('Asked by phone')
        ->and($blocked->previousStatus['status'] ?? null)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($blocked->previousStatus['source'] ?? null)->toBe(Customer::SOURCE_UNSUBSCRIBE);

    // Opening the link again says they're unsubscribed, and unsubscribing again keeps the first unsubscribe's date.
    $blocked->previousStatus = ['changedAt' => '2020-01-01 00:00:00'] + $blocked->previousStatus;
    expect($customers->saveCustomer($blocked))->toBeTrue()
        ->and(visitUnsubscribe($unsubscribeUrl)->data)->toContain('data-page="unsubscribed"')
        ->and(visitUnsubscribe($unsubscribeUrl, $body)->getStatusCode())->toBe(200);

    $blocked = $customers->getCustomerById($customer->id);

    expect($blocked->previousStatus['changedAt'] ?? null)->toBe('2020-01-01 00:00:00');

    expect($customers->removeDoNotEmail($blocked))->toBeTrue();
    $restored = $customers->getCustomerById($customer->id);

    expect($restored->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($restored->statusSource)->toBe(Customer::SOURCE_UNSUBSCRIBE)
        ->and($restored->getIsEmailable())->toBeFalse();
})->with([
    'confirmation form' => [[]],
    'one-click' => [['List-Unsubscribe' => 'One-Click']],
]);

it('resolves recovery links to the recovery and the email clicked', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('clicker@example.test');
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('clicker@example.test')->id)[0];
    $attempt = $recovery->getAttempts()[0];
    $token = tokenFrom(engine()->getUrls($recovery, $attempt)['recoverUrl']);
    [$resolved, $resolvedAttempt] = engine()->resolveRecoverToken($token);

    expect($resolved->id)->toBe($recovery->id)
        ->and($resolvedAttempt->id)->toBe($attempt->id)
        ->and(engine()->resolveRecoverToken(substr($token, 0, -4) . 'abcd'))->toBeNull();
});

it('moves a recovery under way to the customer’s newer cart, keeping its schedule', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $older = $this->createCart('frequent@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('frequent@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $due = array_map(fn(Attempt $attempt) => $attempt->dueAt, $original->getAttempts());
    $before = $this->sentMailCount();

    $newer = $this->createCart('frequent@example.test', idleMinutes: 90);
    $summary = engine()->run();
    engine()->run();

    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);
    $active = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->getIsActive()));
    $ended = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->orderId === $older->id));

    expect($summary['skipped'])->toBe(0)
        ->and($this->sentMailCount())->toBe($before)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($newer->id)
        ->and(attemptStatuses($active[0]))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and(array_map(fn(Attempt $attempt) => $attempt->dueAt, $active[0]->getAttempts()))->toEqual($due)
        ->and($ended)->toHaveCount(1)
        ->and($ended[0]->status)->toBe(Recovery::STATUS_ENDED)
        ->and($ended[0]->endReason)->toBe(Recovery::END_NEWER_CART)
        ->and((int)(new craft\db\Query())->from('{{%abandonedcart_skippedcarts}}')->count())->toBe(0);
});

it('applies the contact limit to a new cart after the last recovery has ended', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('frequent@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('frequent@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);

    $this->createCart('frequent@example.test', idleMinutes: 90);
    engine()->run();

    $reasons = (new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->column();

    expect($reasons)->toBe([SkippedCart::REASON_CONTACT_LIMIT]);
});

it('applies the contact limit to a new cart after the emailed cart was permanently deleted', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $this->createCart('tidied@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('tidied@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // Deleting the cart for good leaves its recovery, and the email it sent, without a cart.
    Craft::$app->getElements()->deleteElement($first, true);
    engine()->run();

    expect(engine()->getRecoveryById($recovery->id))
        ->orderId->toBeNull()
        ->endReason->toBe(Recovery::END_ORDER_REMOVED);

    $second = $this->createCart('tidied@example.test', idleMinutes: 90);
    $before = $this->sentMailCount();
    engine()->run();

    $reasons = (new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $second->id])->column();
    $nextSequenceAt = (new ReflectionMethod(verbb\abandonedcart\controllers\CustomersController::class, '_nextSequenceAt'))->invoke(null, $customer);

    // The customer's page counts the same email, so it agrees the customer can't start a sequence yet.
    expect($reasons)->toBe([SkippedCart::REASON_CONTACT_LIMIT])
        ->and($this->sentMailCount())->toBe($before)
        ->and($nextSequenceAt)->toBeInstanceOf(DateTime::class);
});

it('keeps an old recovery while its delivery still counts towards another cart’s contact limit', function() {
    $settings = AbandonedCart::$plugin->getSettings();
    $settings->historyRetentionDays = 30;
    $settings->contactLimitMinutes = 7 * 1440;
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence(), '-70 days');
    $sequence->contactLimitMinutes = 60 * 1440;
    $sequence->recoveryWindowMinutes = 35 * 1440;
    $sequences->saveSequence($sequence);

    // The scheduler caught up on a cart left 61 days ago and delivered its first email 31 days ago.
    $order = $this->createCart('history.contact@example.test', idleMinutes: 61 * 1440);
    engine()->run(new DateTime('-31 days'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('history.contact@example.test');
    $first = engine()->getRecoveriesByCustomerId($customer->id)[0];
    expect($first->getAttempts()[0]->status)->toBe(Attempt::STATUS_SENT);
    Craft::$app->getElements()->deleteElement($order, true);
    engine()->run(new DateTime('-20 days'));

    engine()->purgeHistory();
    $second = $this->createCart('history.contact@example.test');
    $summary = engine()->run();
    $skip = (new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $second->id])->scalar();
    expect($summary['sent'])->toBe(0)->and($skip)->toBe(SkippedCart::REASON_CONTACT_LIMIT);

    // Once every configured limit has elapsed, the normal purge removes the old recovery.
    $sequence->contactLimitMinutes = 20 * 1440;
    $sequences->saveSequence($sequence);
    engine()->purgeHistory();
    expect(engine()->getRecoveryById($first->id))->toBeNull();
});

it('finishes the history purge, and removes nothing extra, when a setting reaches back before any date a database takes', function(string $setting, int $value, bool $keepsRecovery, bool $keepsSkipped) {
    $settings = AbandonedCart::$plugin->getSettings();
    $settings->historyRetentionDays = 30;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-500 days');

    // Left 400 days ago. One was sent email 1 and then stopped, and the other was skipped.
    $this->createCart('long.setting@example.test', idleMinutes: 400 * 1440);
    engine()->run(new DateTime('-' . (400 * 1440 - 90) . ' minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('long.setting@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];
    engine()->endRecovery($recovery, Recovery::END_STOPPED);
    $skipped = $this->createCart('long.setting.skipped@example.test', idleMinutes: 400 * 1440);
    engine()->skip($skipped, null, new DateTime('-400 days'), SkippedCart::REASON_NO_SEQUENCE);

    expect($recovery->getAttempts()[0]->status)->toBe(Attempt::STATUS_SENT);

    $settings->$setting = $value;
    engine()->purgeHistory();

    expect(engine()->getRecoveryById($recovery->id) !== null)->toBe($keepsRecovery)
        ->and((new craft\db\Query())->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $skipped->id])->exists())->toBe($keepsSkipped);
})->with([
    'Keep History For, 365 days' => ['historyRetentionDays', 365, false, false],
    'Keep History For, 999999 days' => ['historyRetentionDays', 999999, true, true],
    'Keep History For, the largest number' => ['historyRetentionDays', PHP_INT_MAX, true, true],
    'Contact Limit, 999999 days' => ['contactLimitMinutes', 999999 * 1440, true, false],
    'Recovery Ends After, 999999 days' => ['recoveryWindowMinutes', 999999 * 1440, true, true],
]);

it('finishes a run, and counts every earlier email, when the Contact Limit is 999999 days', function() {
    AbandonedCart::$plugin->getSettings()->contactLimitMinutes = 999999 * 1440;
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('emailed.once@example.test', idleMinutes: 90);

    expect(engine()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('emailed.once@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];
    engine()->endRecovery($recovery, Recovery::END_STOPPED);
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['sentAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-3000 days'))], ['id' => $recovery->getAttempts()[0]->id]);
    $second = $this->createCart('emailed.once@example.test', idleMinutes: 70);

    expect(engine()->run())->toMatchArray(['enrolled' => 0, 'skipped' => 1, 'sent' => 0])
        ->and((new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $second->id])->scalar())->toBe(SkippedCart::REASON_CONTACT_LIMIT);
});

it('still picks up carts for other sequences when one sequence’s Abandoned After is 999999 days', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $highValue = $presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_HIGH_VALUE_CARTS), ['audienceSettings' => ['operator' => 'atLeast', 'amount' => 200], 'abandonedAfterMinutes' => 999999 * 1440]);
    $this->turnOn($highValue);
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('other.sequence@example.test', idleMinutes: 90);

    expect(engine()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);
});

it('ends recoveries once their recovery period is over', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-30 days');
    $sequence->recoveryWindowMinutes = 120;
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);

    $this->createCart('expiring@example.test', idleMinutes: 150);
    engine()->run();
    $ended = engine()->sweep(new DateTime('+1 hour'));
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('expiring@example.test')->id)[0];

    expect($ended)->toBe(1)
        ->and($recovery->endReason)->toBe(Recovery::END_EXPIRED);
});

it('lets staff retry an email that failed, but nothing else', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('retry.me@example.test', idleMinutes: 90);
    engine()->run();

    $attempts = AbandonedCart::$plugin->getAttempts();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('retry.me@example.test')->id)[0];
    [$first, $second] = $recovery->getAttempts();

    expect($attempts->retry($recovery, $first))->toBeNull()
        ->and($attempts->retry($recovery, $second))->toBeNull();

    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED, 'tries' => Attempt::MAX_TRIES, 'sentAt' => null], ['id' => $first->id]);
    $before = $this->sentMailCount();

    expect($attempts->retry($recovery, $attempts->getAttemptById($first->id)))->toBe('sent')
        ->and($attempts->getAttemptById($first->id)->status)->toBe(Attempt::STATUS_SENT)
        ->and($this->sentMailCount())->toBe($before + 1);
});

it('records an interrupted send in the cart’s history', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('interrupted@example.test', idleMinutes: 90);
    engine()->run();

    $attempts = AbandonedCart::$plugin->getAttempts();
    $activities = AbandonedCart::$plugin->getActivities();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('interrupted@example.test')->id)[0];
    $second = $recovery->getAttempts()[1];

    // A run claimed email 2 and died mid-send, so its lease ran out without the attempt being settled.
    $attempts->claim($second->id, new DateTime('-10 minutes'));
    engine()->run();

    // A later run doesn't release it again.
    $attempts->releaseStaleLeases(new DateTime());

    $failures = array_values(array_filter($activities->getActivitiesByRecoveryId($recovery->id), fn(array $activity) => $activity['attemptId'] === $second->id));

    expect($attempts->getAttemptById($second->id)->status)->toBe(Attempt::STATUS_FAILED)
        ->and($failures)->toHaveCount(1)
        ->and($failures[0]['type'])->toBe(verbb\abandonedcart\services\Activities::TYPE_FAILED)
        ->and($activities->describe($failures[0]))->toBe('Email 2 couldn’t be sent: Sending was interrupted, so it isn’t known whether the email went out.');
});

it('builds recovery and unsubscribe links from URL-safe tokens that resolve', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('link.check@example.test', idleMinutes: 90);
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('link.check@example.test')->id)[0];
    $urls = engine()->getUrls($recovery, $recovery->getAttempts()[0]);
    $recoverToken = tokenFrom($urls['recoverUrl']);
    $unsubscribeToken = tokenFrom($urls['unsubscribeUrl']);

    expect(preg_match('#/recover/([^/?&]+)#', urldecode($urls['recoverUrl']), $raw))->toBe(1)
        ->and($raw[1])->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(engine()->resolveRecoverToken($recoverToken)[0]->id)->toBe($recovery->id)
        ->and(engine()->resolveUnsubscribeToken($unsubscribeToken)?->id)->toBe($recovery->customerId);
});

it('skips a cart whose new customer a module refuses, and carries on with the rest', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('refused@example.test', idleMinutes: 90);
    $this->createCart('welcome@example.test', idleMinutes: 90);
    $customers = AbandonedCart::$plugin->getCustomers();
    $refuse = function(verbb\abandonedcart\events\CustomerEvent $event) {
        $event->isValid = $event->customer->email !== 'refused@example.test';
    };
    $customers->on(verbb\abandonedcart\services\Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);

    try {
        $summary = engine()->run();
    } finally {
        $customers->off(verbb\abandonedcart\services\Customers::EVENT_BEFORE_SAVE_CUSTOMER, $refuse);
    }

    $skipped = (new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->select(['reason', 'customerId'])->all();

    expect($summary)->toMatchArray(['enrolled' => 1, 'skipped' => 1])
        ->and($skipped)->toHaveCount(1)
        ->and($skipped[0]['reason'])->toBe(SkippedCart::REASON_CANCELLED)
        ->and($skipped[0]['customerId'])->toBeNull();
});

it('enrols carts with the internationalised addresses Craft accepts, and blocks their domains in either form', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['XN--BCHER-KVA.EXAMPLE'];
    $this->createCart('kunde@münchen.de', idleMinutes: 90);
    $this->createCart('jörg@example.de', idleMinutes: 90);
    $this->createCart('leser@bücher.example', idleMinutes: 90);

    $summary = engine()->run();
    $skipped = (new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->select(['reason', 'detail'])->all();

    expect($skipped)->toBe([['reason' => SkippedCart::REASON_BLOCKED_DOMAIN, 'detail' => 'bücher.example']])
        ->and($summary)->toMatchArray(['enrolled' => 2, 'skipped' => 1])
        ->and(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('Kunde@xn--mnchen-3ya.de')?->email)->toBe('kunde@münchen.de');
});

it('still applies Do Not Email and blocked domains to customers stored in punycode form', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->blockedDomains = ['bücher.example'];
    $table = verbb\abandonedcart\db\Table::CUSTOMERS;
    $before = (int)(new craft\db\Query())->from($table)->count();
    // Before internationalised addresses were accepted, these could only be stored in punycode form.
    craft\helpers\Db::insert($table, ['email' => 'kunde@xn--mnchen-3ya.de', 'status' => Customer::STATUS_DO_NOT_EMAIL, 'statusSource' => Customer::SOURCE_STAFF]);
    $blockedId = (int)Craft::$app->getDb()->getLastInsertID($table);
    craft\helpers\Db::insert($table, ['email' => 'leser@xn--bcher-kva.example', 'status' => Customer::STATUS_ACTIVE]);
    $readerId = (int)Craft::$app->getDb()->getLastInsertID($table);
    $this->createCart('kunde@münchen.de', idleMinutes: 90);
    $this->createCart('leser@bücher.example', idleMinutes: 90);

    $summary = engine()->run();
    $skipped = array_map('intval', array_column((new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->select(['reason', 'customerId'])->all(), 'customerId', 'reason'));
    $customers = AbandonedCart::$plugin->getCustomers();

    expect($summary)->toMatchArray(['enrolled' => 0, 'skipped' => 2])
        ->and($skipped)->toEqual([SkippedCart::REASON_DO_NOT_EMAIL => $blockedId, SkippedCart::REASON_BLOCKED_DOMAIN => $readerId])
        ->and((int)(new craft\db\Query())->from($table)->count())->toBe($before + 2)
        ->and($customers->removeDoNotEmail($customers->getCustomerById($blockedId)))->toBeTrue()
        ->and($customers->getCustomerById($blockedId)->status)->toBe(Customer::STATUS_ACTIVE);
});

it('only undoes an unsubscribe when the customer opts in on the order itself', function() {
    $handle = 'cartConsent' . craft\helpers\StringHelper::randomString(6);
    $field = new craft\fields\Lightswitch(['name' => 'Cart Consent', 'handle' => $handle]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $addToLayout = function(string $type) use ($field) {
        $layout = Craft::$app->getFields()->getLayoutByType($type);
        $tab = new craft\models\FieldLayoutTab(['name' => 'Consent', 'layout' => $layout, 'elements' => [new craft\fieldlayoutelements\CustomField($field, ['uid' => craft\helpers\StringHelper::UUID()])]]);
        $layout->setTabs(array_merge($layout->getTabs(), [$tab]));
        expect(Craft::$app->getFields()->saveLayout($layout, false))->toBeTrue();
    };

    $addToLayout(craft\elements\User::class);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $handle;

    $customers = AbandonedCart::$plugin->getCustomers();
    $user = Craft::$app->getUsers()->ensureUserByEmail('opted.in@example.test');
    $user->setFieldValue($handle, true);
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    $customer = $customers->getOrCreateCustomer('opted.in@example.test', $user->id);
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    // Consent saved on the account is older than the unsubscribe, so it doesn't count.
    $this->completeOrder($this->createCart('opted.in@example.test'));

    expect($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_UNSUBSCRIBED);

    $addToLayout(craft\commerce\elements\Order::class);
    $order = $this->createCart('opted.in@example.test');
    $order->setFieldValue($handle, true);
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->completeOrder($order);

    expect($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_ACTIVE);

    // On Do Not Email, the opt-in replaces the unsubscribe kept underneath it, and Do Not Email stays in force.
    $blocked = $customers->getOrCreateCustomer('opted.in.blocked@example.test');
    $customers->changeStatus($blocked, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
    expect($customers->changeStatus($customers->getCustomerById($blocked->id), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF))->toBeTrue();

    $order = $this->createCart('opted.in.blocked@example.test');
    $order->setFieldValue($handle, true);
    expect(Craft::$app->getElements()->saveElement($order, false))->toBeTrue();
    $this->completeOrder($order);
    $blocked = $customers->getCustomerById($blocked->id);

    expect($blocked->status)->toBe(Customer::STATUS_DO_NOT_EMAIL)
        ->and($blocked->previousStatus['status'] ?? null)->toBe(Customer::STATUS_ACTIVE)
        ->and($blocked->previousStatus['source'] ?? null)->toBe(Customer::SOURCE_CHECKOUT)
        ->and($customers->removeDoNotEmail($blocked))->toBeTrue()
        ->and($customers->getCustomerById($blocked->id)->status)->toBe(Customer::STATUS_ACTIVE);
});

it('never asks resolveConsent listeners about an unsubscribed customer', function() {
    // The site keeps consent outside the field, which isn't on its orders, so only a listener could say yes.
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = 'marketingConsent';

    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('newsletter.reader@example.test');
    $customers->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);

    $calls = 0;
    $listener = function(verbb\abandonedcart\events\ConsentEvent $event) use (&$calls) {
        $calls++;
        $event->hasConsent = true;
    };
    engine()->on(verbb\abandonedcart\services\Recoveries::EVENT_RESOLVE_CONSENT, $listener);

    try {
        // Only the consent field switched on for the order undoes an unsubscribe, whatever a listener decides.
        $this->completeOrder($this->createCart('newsletter.reader@example.test'));
        $this->createCart('newsletter.reader@example.test', idleMinutes: 90);
        engine()->run();
    } finally {
        engine()->off(verbb\abandonedcart\services\Recoveries::EVENT_RESOLVE_CONSENT, $listener);
    }

    $skipped = (new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->select(['reason'])->column();

    expect($calls)->toBe(0)
        ->and($customers->getCustomerById($customer->id)->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
        ->and($skipped)->toBe([SkippedCart::REASON_UNSUBSCRIBED]);
});

it('ends the recovery and credits the email when the customer orders from another cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $left = $this->createCart('two.devices@example.test', $this->createVariant(60), idleMinutes: 90);
    engine()->run();

    $bought = $this->completeOrder($this->createCart('two.devices@example.test', $this->createVariant(40), idleMinutes: 0));
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('two.devices@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->orderId)->toBe($left->id)
        ->and($recovery->recoveredOrderId)->toBe($bought->id)
        ->and($recovery->getRecoveredOrder()?->id)->toBe($bought->id)
        ->and($recovery->orderTotal)->toEqual(40.0)
        ->and($recovery->creditedAttemptId)->toBe($recovery->getAttempts()[0]->id)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

/**
 * Follows email 1's recovery link as a signed-out visitor in another browser. Returns the visits recorded and the cart
 * number the response would put in the visitor's cart cookie, if any. The request is marked as a web request so
 * Commerce sets its cart cookie. The tests run in a console app, which has no session, so a link that restores the cart
 * stops at the "welcome back" notice, after the cart and visit are set.
 */
function followFirstEmailLink(Recovery $recovery): array
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];
    $carts = craft\commerce\Plugin::getInstance()->getCarts();
    $token = tokenFrom(engine()->getUrls($recovery, $recovery->getAttempts()[0])['recoverUrl']);
    $response = new craft\web\Response();

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/abandoned-cart/recover/' . $token,
        'isConsoleRequest' => false,
    ]));
    $app->set('response', $response);

    try {
        (new verbb\abandonedcart\controllers\RecoveryController('recovery', AbandonedCart::$plugin))->actionRestore($token);
    } catch (craft\errors\MissingComponentException $e) {
        if (!str_contains($e->getMessage(), 'Session')) {
            throw $e;
        }
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }

        $carts->forgetCart();
    }

    $visits = (new craft\db\Query())->select(['result'])->from([verbb\abandonedcart\db\Table::VISITS])->where(['recoveryId' => $recovery->id])->column();

    return [$visits, $response->getCookies()->getValue($carts->cartCookie['name'])];
}

it('restores a cart from its recovery link after the customer orders from another cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $left = $this->createCart('second.device@example.test', $this->createVariant(60), idleMinutes: 90);
    engine()->run();

    $this->completeOrder($this->createCart('second.device@example.test', $this->createVariant(40), idleMinutes: 0));
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('second.device@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->getOrder()->isCompleted)->toBeFalse()
        ->and(followFirstEmailLink($recovery))->toBe([['restored'], $left->number]);
});

it('still says the order is complete when the recovery link’s own cart was ordered', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('same.cart@example.test', idleMinutes: 90);
    engine()->run();
    $this->completeOrder($order);
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('same.cart@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and(followFirstEmailLink($recovery))->toBe([['alreadyCompleted'], null]);
});

/**
 * The emails the cart's page marks as clicked in its Journey, from the variables its view action passes to the template.
 */
function journeyClicks(Recovery $recovery): array
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];

    $app->set('request', new craft\web\Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new craft\web\Response());

    try {
        $response = (new verbb\abandonedcart\controllers\CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id);
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }

    return array_values($response->getBehavior(craft\web\TemplateResponseBehavior::NAME)->variables['clicked']);
}

it('leaves a recovery link followed after an order from another cart out of the recovered cart’s Journey', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('later.click@example.test', $this->createVariant(60), idleMinutes: 90);
    engine()->run();

    $this->completeOrder($this->createCart('later.click@example.test', $this->createVariant(40), idleMinutes: 0));
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('later.click@example.test')->id)[0];

    // The order was placed a minute before the link was followed.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::RECOVERIES, ['recoveredAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $recovery->id], [], false);
    $recovery = engine()->getRecoveryById($recovery->id);
    $visits = followFirstEmailLink($recovery)[0];
    $after = engine()->getRecoveryById($recovery->id);
    $history = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($visits)->toBe(['restored'])
        ->and($history)->toContain('clicked')
        ->and(journeyClicks($after))->toBe([])
        ->and($after->clickedBeforeOrder)->toBeFalse()
        ->and($after->creditedAttemptId)->toBe($recovery->creditedAttemptId);
});

it('shows a recovery link followed before the order in the recovered cart’s Journey', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('earlier.click@example.test', $this->createVariant(60), idleMinutes: 90);
    engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('earlier.click@example.test')->id)[0];

    expect(followFirstEmailLink($recovery)[0])->toBe(['restored']);

    // The link was followed a minute before the order.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ACTIVITIES, ['dateCreated' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id, 'type' => 'clicked'], [], false);
    $this->completeOrder($this->createCart('earlier.click@example.test', $this->createVariant(40), idleMinutes: 0));
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->clickedBeforeOrder)->toBeTrue()
        ->and(journeyClicks($recovery))->toBe([$recovery->getAttempts()[0]->id]);
});

it('ends the recovery without credit when the customer orders another cart before any email', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->delayMinutes = 600;
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    $this->createCart('early.buyer@example.test', idleMinutes: 90);
    engine()->run();
    $this->completeOrder($this->createCart('early.buyer@example.test', idleMinutes: 0));

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('early.buyer@example.test')->id)[0];

    expect($recovery->status)->toBe(Recovery::STATUS_ENDED)
        ->and($recovery->endReason)->toBe(Recovery::END_COMPLETED_BEFORE_EMAIL)
        ->and($recovery->recoveredOrderId)->toBeNull()
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

it('credits an order to one recovery when it falls within two carts’ attribution windows', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    AbandonedCart::$plugin->getSettings()->contactLimitMinutes = 0;

    $left = $this->createCart('two.carts@example.test', $this->createVariant(100), idleMinutes: 90);
    engine()->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('two.carts@example.test');
    $first = engine()->getRecoveriesByCustomerId($customer->id)[0];
    engine()->endRecovery($first, Recovery::END_STOPPED);

    // With no contact limit, a second cart starts its own recovery while the first cart's email can still earn credit.
    $this->createCart('two.carts@example.test', $this->createVariant(40), idleMinutes: 90);
    engine()->run();

    $second = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->id !== $first->id))[0];

    expect(attemptStatuses($second)[0])->toBe(Attempt::STATUS_SENT);

    $bought = $this->completeOrder($left);
    $first = engine()->getRecoveryById($first->id);
    $second = engine()->getRecoveryById($second->id);
    $summary = AbandonedCart::$plugin->getReports()->getSummary(new DateTime('-1 day'), new DateTime('tomorrow'));

    expect($first->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($first->recoveredOrderId)->toBe($bought->id)
        ->and($first->orderTotal)->toEqual(100.0)
        ->and($second->status)->toBe(Recovery::STATUS_ENDED)
        ->and($second->recoveredOrderId)->toBeNull()
        ->and((int)$summary['recovered'])->toBe(1)
        ->and((float)$summary['revenue'])->toEqual(100.0)
        ->and($second->endReason)->toBe(Recovery::END_CREDITED_TO_ANOTHER_CART)
        ->and(attemptStatuses($second))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

it('credits the most recent recovery across all the addresses used by the account', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $user = Craft::$app->getUsers()->ensureUserByEmail('first.address@example.test');
    $customers->getOrCreateCustomer($user->email, $user->id);
    $user->email = 'middle.address@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    $this->createCart($user->email, idleMinutes: 120);
    engine()->run();
    $middle = $customers->getCustomerByEmail($user->email);
    $recovery = engine()->getRecoveriesByCustomerId($middle->id)[0];
    expect(attemptStatuses($recovery)[0])->toBe(Attempt::STATUS_SENT);

    $user->email = 'latest.address@example.test';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    $order = $this->completeOrder($this->createCart($user->email, idleMinutes: 0));
    $recovery = engine()->getRecoveryById($recovery->id);
    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->recoveredOrderId)->toBe($order->id);
});

it('credits an order from a new cart to one recovery when the customer has two records in recovery', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('old.address@example.test', $this->createVariant(100), idleMinutes: 90);
    $this->createCart('new.address@example.test', $this->createVariant(40), idleMinutes: 120);
    engine()->run();

    $customers = AbandonedCart::$plugin->getCustomers();
    $oldRecord = $customers->getCustomerByEmail('old.address@example.test');
    $newRecord = $customers->getCustomerByEmail('new.address@example.test');
    $user = Craft::$app->getUsers()->ensureUserByEmail('new.address@example.test');

    // The account changed its email address, so its own customer record is still under the old one, while the new
    // address has a record of its own. Each has a cart in recovery with an email sent.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::CUSTOMERS, ['userId' => null], ['id' => $newRecord->id]);
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::CUSTOMERS, ['userId' => $user->id], ['id' => $oldRecord->id]);

    $older = engine()->getRecoveriesByCustomerId($newRecord->id)[0];
    $newer = engine()->getRecoveriesByCustomerId($oldRecord->id)[0];

    expect(attemptStatuses($older)[0])->toBe(Attempt::STATUS_SENT)
        ->and(attemptStatuses($newer)[0])->toBe(Attempt::STATUS_SENT);

    // The order's own cart was never in recovery, so one of the other two takes the credit.
    $bought = $this->completeOrder($this->createCart('new.address@example.test', $this->createVariant(60), idleMinutes: 0));
    $older = engine()->getRecoveryById($older->id);
    $newer = engine()->getRecoveryById($newer->id);
    $summary = AbandonedCart::$plugin->getReports()->getSummary(new DateTime('-1 day'), new DateTime('tomorrow'));

    expect($newer->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($newer->recoveredOrderId)->toBe($bought->id)
        ->and($newer->orderTotal)->toEqual(60.0)
        ->and($older->status)->toBe(Recovery::STATUS_ENDED)
        ->and($older->endReason)->toBe(Recovery::END_CREDITED_TO_ANOTHER_CART)
        ->and($older->recoveredOrderId)->toBeNull()
        ->and((int)$summary['recovered'])->toBe(1)
        ->and((float)$summary['revenue'])->toEqual(60.0);
});

it('credits an ended recovery when the customer orders from another cart within the attribution window', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $left = $this->createCart('fresh.cart@example.test', $this->createVariant(60), idleMinutes: 90);
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('fresh.cart@example.test')->id)[0];
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id]);
    AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());

    // Every email went out and the recovery period is over, but the last email's attribution window is still open.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::RECOVERIES, ['expiresAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $recovery->id]);
    engine()->sweep(new DateTime());

    expect(engine()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_FINISHED);

    $bought = $this->completeOrder($this->createCart('fresh.cart@example.test', $this->createVariant(40), idleMinutes: 0));
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->endReason)->toBeNull()
        ->and($recovery->orderId)->toBe($left->id)
        ->and($recovery->recoveredOrderId)->toBe($bought->id)
        ->and($recovery->orderTotal)->toEqual(40.0)
        ->and($recovery->creditedAttemptId)->toBe($recovery->getAttempts()[2]->id);
});

it('doesn’t credit an ended recovery when the customer orders from another cart after the attribution window', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('late.buyer@example.test', idleMinutes: 90);
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('late.buyer@example.test')->id)[0];
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::RECOVERIES, ['expiresAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $recovery->id]);
    engine()->sweep(new DateTime());
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['sentAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-30 days'))], ['recoveryId' => $recovery->id, 'status' => Attempt::STATUS_SENT]);

    $this->completeOrder($this->createCart('late.buyer@example.test', idleMinutes: 0));
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($recovery->status)->toBe(Recovery::STATUS_ENDED)
        ->and($recovery->endReason)->toBe(Recovery::END_EXPIRED)
        ->and($recovery->recoveredOrderId)->toBeNull();
});

it('credits only a cart’s newest recovery when the customer orders from another cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $left = $this->createCart('came.back@example.test', idleMinutes: 300);
    engine()->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('came.back@example.test');
    $first = engine()->getRecoveriesByCustomerId($customer->id)[0];
    engine()->endRecovery($first, Recovery::END_STOPPED);

    // The customer changes the same cart and leaves it again, so it enters the sequence again while the first
    // recovery's email is still within its attribution window.
    $this->backdateCart($left, 90);
    engine()->run();

    $second = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->id !== $first->id))[0];

    expect($second->orderId)->toBe($left->id)
        ->and(attemptStatuses($second)[0])->toBe(Attempt::STATUS_SENT)
        ->and(attemptStatuses(engine()->getRecoveryById($first->id))[0])->toBe(Attempt::STATUS_SENT);

    $bought = $this->completeOrder($this->createCart('came.back@example.test', idleMinutes: 0));
    $first = engine()->getRecoveryById($first->id);
    $second = engine()->getRecoveryById($second->id);
    $credited = array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->recoveredOrderId === $bought->id);

    expect($second->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($second->recoveredOrderId)->toBe($bought->id)
        ->and($first->status)->toBe(Recovery::STATUS_ENDED)
        ->and($first->endReason)->toBe(Recovery::END_STOPPED)
        ->and($first->recoveredOrderId)->toBeNull()
        ->and($credited)->toHaveCount(1);
});

it('leaves the older cart’s record alone after a takeover when the customer orders from another cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $older = $this->createCart('took.over@example.test', idleMinutes: 300);
    engine()->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('took.over@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $newer = $this->createCart('took.over@example.test', idleMinutes: 90);
    engine()->run();

    $bought = $this->completeOrder($this->createCart('took.over@example.test', idleMinutes: 0));
    $original = engine()->getRecoveryById($original->id);
    $replaced = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->orderId === $older->id))[0];
    $credited = array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->recoveredOrderId === $bought->id);

    expect($original->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($original->orderId)->toBe($newer->id)
        ->and($original->recoveredOrderId)->toBe($bought->id)
        ->and($replaced->status)->toBe(Recovery::STATUS_ENDED)
        ->and($replaced->endReason)->toBe(Recovery::END_NEWER_CART)
        ->and($replaced->recoveredOrderId)->toBeNull()
        ->and($credited)->toHaveCount(1);
});

it('credits only a click that restored the cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('signed.out@example.test', idleMinutes: 90);
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('signed.out@example.test')->id)[0];
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['recoveryId' => $recovery->id, 'position' => 2]);
    AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());
    [$first, $second] = $recovery->getAttempts();

    // Email 1's link restored the cart. Email 2's link only asked the customer to sign in.
    engine()->recordVisit($recovery, $first, 'restored');
    engine()->recordVisit($recovery, $second, 'signInRequired');
    $this->completeOrder($order);
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($second->status)->toBe(Attempt::STATUS_SENT)
        ->and($recovery->creditedAttemptId)->toBe($first->id)
        ->and($recovery->clickedBeforeOrder)->toBeTrue()
        ->and($recovery->recoveredOrderId)->toBe($order->id);
});

it('gives no click credit for a link that didn’t restore the cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('expired.link@example.test', idleMinutes: 90);
    engine()->run();

    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('expired.link@example.test')->id)[0];
    engine()->recordVisit($recovery, $recovery->getAttempts()[0], 'signInRequired');
    $this->completeOrder($order);
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->creditedAttemptId)->toBe($recovery->getAttempts()[0]->id)
        ->and($recovery->clickedBeforeOrder)->toBeFalse();
});

it('doesn’t move later emails back when a recovery link applies a discount code', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('discount.saver@example.test', idleMinutes: 90);
    $other = $this->createCart('plain.saver@example.test', idleMinutes: 90);
    engine()->run();
    $recoveryFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
    $dueDates = fn(Recovery $recovery) => array_map(fn(Attempt $attempt) => $attempt->dueAt, engine()->getRecoveryById($recovery->id)->getAttempts());
    $recovery = $recoveryFor('discount.saver@example.test');
    $otherRecovery = $recoveryFor('plain.saver@example.test');
    $due = $dueDates($recovery);
    $otherDue = $dueDates($otherRecovery);

    // Saving the order with a code is a cart change, as far as the scheduler can tell.
    $other->couponCode = 'COMEBACK10';
    Craft::$app->getElements()->saveElement($other, false);

    // The recovery link applies its code without the cart looking changed.
    engine()->applyDiscountCode($order, 'COMEBACK10');
    engine()->rescheduleChangedCarts();

    expect($dueDates($otherRecovery)[1] > $otherDue[1])->toBeTrue()
        ->and($dueDates($recovery))->toEqual($due)
        ->and(craft\commerce\elements\Order::find()->id($order->id)->status(null)->one()->couponCode)->toBe('COMEBACK10');
});

it('keeps a recovery’s cart value up to date when the customer changes the cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('growing.cart@example.test', $this->createVariant(80), idleMinutes: 90);
    engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('growing.cart@example.test')->id)[0];
    $load = fn() => craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    $reports = AbandonedCart::$plugin->getReports();

    expect($recovery->cartTotal)->toEqual(80.0)
        ->and($reports->getRightNow()['value'])->toEqual(80.0);

    // The customer adds an item.
    $grown = $load();
    $grown->addLineItem(craft\commerce\Plugin::getInstance()->getLineItems()->create($grown, ['purchasableId' => $this->createVariant(420)->id, 'qty' => 1]));
    Craft::$app->getElements()->saveElement($grown, false);
    $this->backdateCart($grown, 60);
    engine()->rescheduleChangedCarts();

    expect($load()->getTotal())->toEqual(500.0)
        ->and(engine()->getRecoveryById($recovery->id)->cartTotal)->toEqual(500.0)
        ->and($reports->getRightNow()['value'])->toEqual(500.0);

    // Then removes the first one again.
    $shrunk = $load();
    $shrunk->removeLineItem(array_values(array_filter($shrunk->getLineItems(), fn($lineItem) => $lineItem->purchasableId === $order->getLineItems()[0]->purchasableId))[0]);
    Craft::$app->getElements()->saveElement($shrunk, false);
    engine()->rescheduleChangedCarts();

    expect($load()->getTotal())->toEqual(420.0)
        ->and(engine()->getRecoveryById($recovery->id)->cartTotal)->toEqual(420.0)
        ->and($reports->getRightNow()['value'])->toEqual(420.0);
});

it('keeps one recovery for each cart when more carts in recovery changed than a run moves', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    // Sending isn't what's checked here, and would only slow the test down.
    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;
    $variant = $this->createVariant();
    $ids = [];

    for ($i = 0; $i < 501; $i++) {
        $ids[] = $this->createCart("many.changed.{$i}@example.test", $variant, idleMinutes: 30 * 60)->id;
    }

    foreach (craft\commerce\elements\Order::find()->id($ids)->status(null)->all() as $order) {
        engine()->enroll($order, new DateTime('-28 hours'));
    }

    // Each customer then changes their cart, which moves both of its dates.
    $changed = craft\helpers\Db::prepareDateForDb(new DateTime('-2 hours'));
    craft\helpers\Db::update('{{%elements}}', ['dateUpdated' => $changed], ['id' => $ids], [], false);
    craft\helpers\Db::update('{{%commerce_orders}}', ['dateUpdated' => $changed], ['id' => $ids], [], false);

    $active = fn(): array => (new craft\db\Query())->select(['orderId'])->from('{{%abandonedcart_recoveries}}')->where(['orderId' => $ids, 'status' => Recovery::STATUS_ACTIVE])->column();
    $rescheduled = fn(): int => (int)(new craft\db\Query())
        ->from(['a' => '{{%abandonedcart_activities}}'])
        ->innerJoin(['r' => '{{%abandonedcart_recoveries}}'], '[[r.id]] = [[a.recoveryId]]')
        ->where(['a.type' => verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED, 'r.orderId' => $ids])
        ->count();

    $summary = engine()->run();

    expect($summary)->toMatchArray(['enrolled' => 0])
        ->and($active())->toHaveCount(501)
        ->and($rescheduled())->toBe(500);

    // The next run moves the one left over.
    $next = engine()->run(new DateTime('+5 minutes'));

    expect($next)->toMatchArray(['enrolled' => 0])
        ->and($active())->toHaveCount(501)
        ->and($rescheduled())->toBe(501);
});

it('doesn’t move later emails back when a recovery link is followed from another device', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('other.device@example.test', idleMinutes: 90);
    $other = $this->createCart('earlier.visit@example.test', idleMinutes: 300);

    // The customer last used the cart on another network, in another language.
    craft\helpers\Db::update('{{%commerce_orders}}', ['lastIp' => '198.51.100.7', 'orderLanguage' => 'de'], ['id' => $order->id], [], false);
    engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('other.device@example.test')->id)[0];
    $dueDates = fn() => array_map(fn(Attempt $attempt) => $attempt->dueAt, engine()->getRecoveryById($recovery->id)->getAttempts());
    $due = $dueDates();
    $load = fn() => craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    $saves = 0;
    $countSaves = function(craft\events\ElementEvent $event) use (&$saves, $order): void {
        $saves += (int)($event->element->id === $order->id);
    };

    // The link is followed in a web request from another IP address, in a browser that already has another cart.
    $carts = craft\commerce\Plugin::getInstance()->getCarts();
    $originals = [$_SERVER, $_COOKIE, Craft::$app->getRequest(), Craft::$app->getResponse(), Craft::getAlias('@web', false)];
    $_SERVER = array_merge($_SERVER, ['REMOTE_ADDR' => '203.0.113.5', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => CRAFT_WEB_ROOT . '/index.php']);
    $config = array_merge(craft\helpers\App::webRequestConfig(), ['isConsoleRequest' => false]);
    $_COOKIE[$carts->cartCookie['name']] = Craft::$app->getSecurity()->hashData(serialize([$carts->cartCookie['name'], $other->number]), $config['cookieValidationKey']);
    $request = Craft::createObject($config);
    craft\base\Event::on(craft\services\Elements::class, craft\services\Elements::EVENT_AFTER_SAVE_ELEMENT, $countSaves);

    try {
        Craft::$app->set('request', $request);
        Craft::$app->set('response', Craft::createObject(craft\helpers\App::webResponseConfig()));
        engine()->reopenCart($load(), 'COMEBACK10');
        $sessionCart = Craft::$app->getResponse()->getCookies()->getValue($carts->cartCookie['name']);

        // These are what Commerce's Carts::getCart() sets from the request when the Return Page loads the cart, and
        // it saves the cart if any of them changes. The payment currency only changes under a constant, unset here.
        $loaded = $load();
        $cartWithNothingToSave = [
            'lastIp' => $request->getUserIP(),
            'orderLanguage' => Craft::$app->language,
            'orderSiteId' => Craft::$app->getSites()->getCurrentSite()->id,
        ];

        // Following the link again from the same place has nothing to save.
        engine()->reopenCart($load(), 'COMEBACK10');
    } finally {
        craft\base\Event::off(craft\services\Elements::class, craft\services\Elements::EVENT_AFTER_SAVE_ELEMENT, $countSaves);
        [$_SERVER, $_COOKIE] = $originals;
        Craft::$app->set('request', $originals[2]);
        Craft::$app->set('response', $originals[3]);
        Craft::setAlias('@web', $originals[4] ?: null);
    }

    engine()->rescheduleChangedCarts();
    $activityTypes = fn() => array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($sessionCart)->toBe($order->number)
        ->and(['lastIp' => $loaded->lastIp, 'orderLanguage' => $loaded->orderLanguage, 'orderSiteId' => $loaded->orderSiteId])->toBe($cartWithNothingToSave)
        ->and($loaded->lastIp)->toBe('203.0.113.5')
        ->and($loaded->couponCode)->toBe('COMEBACK10')
        ->and($saves)->toBe(1)
        ->and($dueDates())->toEqual($due)
        ->and(engine()->getRecoveryById($recovery->id)->abandonedAt)->toEqual($recovery->abandonedAt)
        ->and($activityTypes())->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);

    // A change the customer makes afterwards still moves the remaining emails later.
    $changed = $load();
    $changed->getLineItems()[0]->qty = 2;
    Craft::$app->getElements()->saveElement($changed, false);
    engine()->rescheduleChangedCarts();

    expect($dueDates()[1] > $due[1])->toBeTrue()
        ->and($activityTypes())->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('applies the discount code a sent email showed, after the email is changed or deleted', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $emails = AbandonedCart::$plugin->getEmails();
    $attempts = AbandonedCart::$plugin->getAttempts();
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'SAVE10';
    $emails->saveEmail($first);

    $this->createCart('promised.code@example.test', idleMinutes: 90);
    engine()->run();
    $sentFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0]->getAttempts()[0];
    $promised = $sentFor('promised.code@example.test');

    // A cart that got the same email while it had no code.
    $first->discountCode = null;
    $emails->saveEmail($first);
    $this->createCart('no.code@example.test', idleMinutes: 90);
    engine()->run();
    $withoutCode = $sentFor('no.code@example.test');

    expect($promised->status)->toBe(Attempt::STATUS_SENT)
        ->and($withoutCode->status)->toBe(Attempt::STATUS_SENT);

    $codes = fn() => [
        $attempts->getAttemptById($promised->id)->getDiscountCode(),
        $attempts->getAttemptById($withoutCode->id)->getDiscountCode(),
    ];

    // Cleared since it was sent.
    expect($codes())->toBe(['SAVE10', null]);

    // Changed to another code.
    $first->discountCode = 'SAVE5';
    $emails->saveEmail($first);
    expect($codes())->toBe(['SAVE10', null]);

    // Deleted from its sequence.
    $emails->deleteEmail($first);
    expect($codes())->toBe(['SAVE10', null]);
});

it('applies the email’s current discount code when it isn’t known whether the email went out', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'SAVE10';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    $this->createCart('interrupted.send@example.test', idleMinutes: 90);
    engine()->run();
    $attempt = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('interrupted.send@example.test')->id)[0]->getAttempts()[0];

    // The worker died mid-send, so the attempt was never marked as sent.
    craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['status' => Attempt::STATUS_SENDING, 'discountCode' => null, 'leaseExpiresAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $attempt->id]);
    AbandonedCart::$plugin->getAttempts()->releaseStaleLeases(new DateTime());

    $first->discountCode = 'SAVE5';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);
    $interrupted = AbandonedCart::$plugin->getAttempts()->getAttemptById($attempt->id);

    expect($interrupted->status)->toBe(Attempt::STATUS_FAILED)
        ->and($interrupted->getDiscountCode())->toBe('SAVE5');
});

it('keeps a working coupon code the customer applied when they follow a recovery link with a discount code', function() {
    $this->saveCouponDiscount('Win Back 10%', ['COMEBACK10']);
    $this->saveCouponDiscount('Welcome 20%', ['WELCOME20']);
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'COMEBACK10';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    // One customer entered their own code before leaving the cart, and the other didn't enter one.
    $own = $this->createCart('own.coupon@example.test', idleMinutes: 90);
    $own->couponCode = 'WELCOME20';
    Craft::$app->getElements()->saveElement($own, false);
    $this->backdateCart($own, 90);
    $this->createCart('no.coupon@example.test', idleMinutes: 90);
    engine()->run();

    $recoveryFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
    $couponCode = fn(string $email) => craft\commerce\elements\Order::find()->id($recoveryFor($email)->orderId)->status(null)->one()->couponCode;

    expect($recoveryFor('own.coupon@example.test')->getAttempts()[0]->getDiscountCode())->toBe('COMEBACK10')
        ->and(followFirstEmailLink($recoveryFor('own.coupon@example.test'))[0])->toBe(['restored'])
        ->and(followFirstEmailLink($recoveryFor('no.coupon@example.test'))[0])->toBe(['restored'])
        ->and($couponCode('own.coupon@example.test'))->toBe('WELCOME20')
        ->and($couponCode('no.coupon@example.test'))->toBe('COMEBACK10');

    // Following the link again still leaves the customer's own code in place.
    followFirstEmailLink($recoveryFor('own.coupon@example.test'));

    expect($couponCode('own.coupon@example.test'))->toBe('WELCOME20');
});

it('replaces a coupon code Commerce no longer accepts with the email’s discount code when a recovery link is followed', function() {
    $this->saveCouponDiscount('Win Back 10%', ['COMEBACK10']);
    $ended = $this->saveCouponDiscount('Spring Sale', ['SPRING15']);
    $disabled = $this->saveCouponDiscount('Old Promotion', ['OLDPROMO']);
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $first = $sequence->getEmails()[0];
    $first->discountCode = 'COMEBACK10';
    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    // Each customer entered a code that worked at the time, and the sale ended or the discount was turned off while
    // the cart sat abandoned.
    foreach (['ended.code@example.test' => 'SPRING15', 'disabled.code@example.test' => 'OLDPROMO'] as $email => $code) {
        $cart = $this->createCart($email, idleMinutes: 90);
        $cart->couponCode = $code;
        Craft::$app->getElements()->saveElement($cart, false);
        $this->backdateCart($cart, 90);
    }

    $discounts = craft\commerce\Plugin::getInstance()->getDiscounts();
    $ended->dateTo = new DateTime('-1 day');
    $disabled->enabled = false;

    expect($discounts->saveDiscount($ended))->toBeTrue()
        ->and($discounts->saveDiscount($disabled))->toBeTrue();

    engine()->run();

    $recoveryFor = fn(string $email) => engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
    $couponCode = fn(string $email) => craft\commerce\elements\Order::find()->id($recoveryFor($email)->orderId)->status(null)->one()->couponCode;

    expect($couponCode('ended.code@example.test'))->toBe('SPRING15')
        ->and($couponCode('disabled.code@example.test'))->toBe('OLDPROMO')
        ->and(followFirstEmailLink($recoveryFor('ended.code@example.test'))[0])->toBe(['restored'])
        ->and(followFirstEmailLink($recoveryFor('disabled.code@example.test'))[0])->toBe(['restored'])
        ->and($couponCode('ended.code@example.test'))->toBe('COMEBACK10')
        ->and($couponCode('disabled.code@example.test'))->toBe('COMEBACK10');
});

it('points the older cart at the recovery that carried on after a takeover', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $older = $this->createCart('moved.on@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('moved.on@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    $this->createCart('moved.on@example.test', idleMinutes: 90);
    engine()->run();

    $ended = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->orderId === $older->id))[0];
    $activities = AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($ended->id);

    expect($ended->getAttempts())->toBeEmpty()
        ->and($activities)->toHaveCount(1)
        ->and($activities[0]['type'])->toBe(verbb\abandonedcart\services\Activities::TYPE_ENDED)
        ->and($activities[0]['data']['recoveryId'])->toBe($original->id);
});

it('enrols or skips a cart whose site has been deleted, and carries on with the rest', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $customers->changeStatus($customers->getOrCreateCustomer('left.site@example.test'), Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_STAFF);
    $enrolled = $this->createCart('old.site@example.test', idleMinutes: 150);
    $skipped = $this->createCart('left.site@example.test', idleMinutes: 140);
    $this->createCart('primary.site@example.test', idleMinutes: 90);
    $before = $this->sentMailCount();

    // Commerce keeps an order's site id after Craft's garbage collection removes the site.
    $goneSiteId = (int)(new craft\db\Query())->from('{{%sites}}')->max('id') + 100;
    craft\helpers\Db::update('{{%commerce_orders}}', ['orderSiteId' => $goneSiteId], ['id' => [$enrolled->id, $skipped->id]], [], false);

    $summary = engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId($customers->getCustomerByEmail('old.site@example.test')->id)[0];
    $skip = (new craft\db\Query())->from(verbb\abandonedcart\db\Table::SKIPPED_CARTS)->where(['orderId' => $skipped->id])->one();

    expect($summary)->toMatchArray(['enrolled' => 2, 'skipped' => 1, 'sent' => 2])
        ->and($recovery->orderId)->toBe($enrolled->id)
        ->and($recovery->siteId)->toBeNull()
        ->and($skip['reason'])->toBe(SkippedCart::REASON_UNSUBSCRIBED)
        ->and($skip['siteId'])->toBeNull()
        ->and($this->sentMailCount())->toBe($before + 2);
});

it('moves a recovery under way to a newer cart whose site has been deleted', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('switched.site@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('switched.site@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    $newer = $this->createCart('switched.site@example.test', idleMinutes: 90);
    $goneSiteId = (int)(new craft\db\Query())->from('{{%sites}}')->max('id') + 100;
    craft\helpers\Db::update('{{%commerce_orders}}', ['orderSiteId' => $goneSiteId], ['id' => $newer->id], [], false);

    engine()->run();
    $active = engine()->getRecoveryById($original->id);

    expect($active->orderId)->toBe($newer->id)
        ->and($active->getIsActive())->toBeTrue()
        ->and($active->siteId)->toBeNull();
});

it('moves the links of a cart’s later emails to the site the cart moved to', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('switched.language@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('switched.language@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // The rollback removes the site's row, but Craft's sites service keeps it in memory for the rest of this process.
    // Each suite run installs a fresh app, and no later test relies on the list of sites.
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();
    $suffix = bin2hex(random_bytes(4));
    $french = new craft\models\Site([
        'groupId' => $primary->groupId,
        'name' => 'Français',
        'handle' => 'french' . $suffix,
        'language' => 'fr',
        'hasUrls' => true,
        'baseUrl' => 'https://shop-' . $suffix . '.test/fr/',
        'primary' => false,
    ]);

    if (!$sites->saveSite($french)) {
        $this->fail('Unable to save the second site: ' . json_encode($french->getErrors()));
    }

    expect($recovery->siteId)->toBe($primary->id);

    // Commerce moves the cart to whichever site the customer opens, and saves it.
    $order = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    $order->orderSiteId = $french->id;
    $order->setRecalculationMode(craft\commerce\elements\Order::RECALCULATION_MODE_NONE);
    Craft::$app->getElements()->saveElement($order, false);

    // Staff press Send Now before the next run has noticed the change.
    $rendered = null;
    $handler = function(verbb\abandonedcart\events\SendEvent $event) use (&$rendered) {
        $rendered = $event->rendered;
    };
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $omitScriptName = $generalConfig->omitScriptNameInUrls;
    // Console URLs otherwise include `index.php?p=`, which isn't how a store's links look.
    $generalConfig->omitScriptNameInUrls = true;
    yii\base\Event::on(verbb\abandonedcart\services\Attempts::class, verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $handler);

    try {
        $result = AbandonedCart::$plugin->getAttempts()->sendNow($recovery);
    } finally {
        yii\base\Event::off(verbb\abandonedcart\services\Attempts::class, verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $handler);
        $generalConfig->omitScriptNameInUrls = $omitScriptName;
    }

    $recovery = engine()->getRecoveryById($recovery->id);
    $base = 'https://shop-' . $suffix . '.test/fr/abandoned-cart/';

    expect($result)->toBe('sent')
        ->and($rendered?->recoverUrl)->toStartWith($base . 'recover/')
        ->and($rendered?->unsubscribeUrl)->toStartWith($base . 'unsubscribe/')
        ->and($rendered?->html)->toContain($base . 'recover/')
        ->and($recovery->siteId)->toBe($french->id);
});

it('keeps the links on the stored site when the cart’s site has been deleted', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('deleted.language@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('deleted.language@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // Commerce keeps an order's site id after Craft's garbage collection removes the site.
    $goneSiteId = (int)(new craft\db\Query())->from('{{%sites}}')->max('id') + 100;
    craft\helpers\Db::update('{{%commerce_orders}}', ['orderSiteId' => $goneSiteId], ['id' => $order->id], [], false);

    $result = AbandonedCart::$plugin->getAttempts()->sendNow($recovery);

    expect($result)->toBe('sent')
        ->and(engine()->getRecoveryById($recovery->id)->siteId)->toBe(Craft::$app->getSites()->getPrimarySite()->id);
});

it('gives afterEnroll listeners and enroll() callers the recovery as it was stored', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('listener@example.test', idleMinutes: 120);
    $seen = null;
    $listen = function(verbb\abandonedcart\events\RecoveryEvent $event) use (&$seen) {
        $seen = ['abandonedAt' => $event->recovery->abandonedAt, 'expiresAt' => $event->recovery->expiresAt];
    };
    engine()->on(verbb\abandonedcart\services\Recoveries::EVENT_AFTER_ENROLL, $listen);

    try {
        $recovery = engine()->enroll($order, new DateTime());
    } finally {
        engine()->off(verbb\abandonedcart\services\Recoveries::EVENT_AFTER_ENROLL, $listen);
    }

    $stored = engine()->getRecoveryById($recovery->id);
    $firstDelay = $sequence->getAbandonedAfterMinutes() + $sequence->getEmails()[0]->delayMinutes;

    expect($stored->abandonedAt)->toEqual(craft\helpers\DateTimeHelper::toDateTime($order->dateUpdated))
        ->and($seen)->toEqual(['abandonedAt' => $stored->abandonedAt, 'expiresAt' => $stored->expiresAt])
        ->and($recovery->abandonedAt)->toEqual($stored->abandonedAt)
        // The first email is still due Abandoned After (plus its own delay) from when the cart was abandoned.
        ->and($recovery->getAttempts()[0]->dueAt->getTimestamp() - $stored->abandonedAt->getTimestamp())->toBe($firstDelay * 60);
});

it('looks for idle carts through an indexed Commerce column, not by reading every order', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('amelia.hart@example.test', idleMinutes: 90);
    $paid = $this->completeOrder($this->createCart('paid.up@example.test', idleMinutes: 90));
    $this->backdateCart($paid, 90);

    // The SQL that narrows the carts, as the element query builds it.
    $sql = [];
    $capture = function(craft\events\CancelableEvent $event) use (&$sql) {
        $sql[] = $event->sender->subQuery->createCommand()->getRawSql();
    };

    yii\base\Event::on(craft\commerce\elements\db\OrderQuery::class, craft\elements\db\ElementQuery::EVENT_AFTER_PREPARE, $capture);

    try {
        $found = engine()->discover(new DateTime());
    } finally {
        yii\base\Event::off(craft\commerce\elements\db\OrderQuery::class, craft\elements\db\ElementQuery::EVENT_AFTER_PREPARE, $capture);
    }

    // Neither `elements.dateUpdated` nor `commerce_orders.isCompleted` is indexed, so without a condition on an
    // indexed column the database reads every order the store has ever taken. Carts have no order status, and
    // Commerce indexes that column.
    expect(array_map(fn($order) => $order->id, $found))->toBe([$cart->id])
        ->and($sql)->toHaveCount(1)
        ->and($sql[0])->toContain(Craft::$app->getDb()->quoteColumnName('commerce_orders.orderStatusId') . ' IS NULL');
});

it('keeps a stopped cart’s history while its sequence could still pick the cart up again', function() {
    AbandonedCart::$plugin->getSettings()->historyRetentionDays = 30;
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $sequence->recoveryWindowMinutes = 45 * 24 * 60;
    $this->turnOn($sequence, '-40 days');

    // Left 31 days ago and stopped by staff, so past Keep History For but still inside the sequence's reach.
    $stopped = $this->createCart('stopped.long.ago@example.test', idleMinutes: 31 * 24 * 60);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('stopped.long.ago@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);
    $before = $this->sentMailCount();

    // A skipped cart past both Keep History For and the sequence's reach is still removed.
    $old = $this->createCart('skipped.long.ago@example.test', idleMinutes: 50 * 24 * 60);
    engine()->skip($old, null, new DateTime('-50 days'), SkippedCart::REASON_NO_SEQUENCE);

    engine()->purgeHistory();
    $summary = engine()->run();
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($summary)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and($this->sentMailCount())->toBe($before)
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->orderId)->toBe($stopped->id)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_STOPPED)
        ->and((int)(new craft\db\Query())->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $old->id])->count())->toBe(0);
});

it('doesn’t pick up a stopped cart again when a sequence’s reach is made longer after its history was removed', function() {
    AbandonedCart::$plugin->getSettings()->historyRetentionDays = 30;
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence(), '-40 days');

    // Left 35 days ago, sent email 1 and stopped by staff, so past both Keep History For and the sequence's reach.
    $this->createCart('reach.lengthened@example.test', idleMinutes: 35 * 24 * 60);
    engine()->run(new DateTime('-' . (35 * 24 * 60 - 90) . ' minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('reach.lengthened@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);
    engine()->purgeHistory();

    expect(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);

    // Staff then lengthen Recovery Ends After, and a purge with the longer reach uses an earlier cutoff. A new cart is
    // left as usual.
    $sequence->recoveryWindowMinutes = 45 * 24 * 60;
    $sequences->saveSequence($sequence);
    engine()->purgeHistory();
    $this->createCart('reach.new.cart@example.test', idleMinutes: 90);
    $before = $this->sentMailCount();
    $summary = engine()->run();

    expect($summary)->toMatchArray(['enrolled' => 1, 'sent' => 1])
        ->and($this->sentMailCount())->toBe($before + 1)
        ->and(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);
});

it('doesn’t pick up a restored cart when a sequence’s reach is made longer after its history was removed', function() {
    AbandonedCart::$plugin->getSettings()->historyRetentionDays = 30;
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence(), '-40 days');

    // Left 35 days ago, sent email 1 and stopped by staff, who then delete the cart by mistake and restore it. That
    // moves the element's `dateUpdated` past the purge's cutoff, but not the order's own.
    $order = $this->createCart('reach.restored@example.test', idleMinutes: 35 * 24 * 60);
    engine()->run(new DateTime('-' . (35 * 24 * 60 - 90) . ' minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('reach.restored@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);
    Craft::$app->getElements()->deleteElement($order);
    restoreTrashedCart($order);
    engine()->purgeHistory();

    expect(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);

    $sequence->recoveryWindowMinutes = 45 * 24 * 60;
    $sequences->saveSequence($sequence);
    $summary = engine()->run(new DateTime('+61 minutes'));

    expect($summary)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);
});

it('doesn’t pick up a cart whose order row was updated when a sequence’s reach is made longer after its history was removed', function() {
    AbandonedCart::$plugin->getSettings()->historyRetentionDays = 30;
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence(), '-40 days');

    // Left 35 days ago, sent email 1 and stopped by staff. Something other than the customer then updates only the order's
    // own row, such as deleting a payment currency. That moves its `dateUpdated` past the purge's cutoff, but not the element's.
    $order = $this->createCart('reach.order.row@example.test', idleMinutes: 35 * 24 * 60);
    engine()->run(new DateTime('-' . (35 * 24 * 60 - 90) . ' minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('reach.order.row@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);
    craft\helpers\Db::update('{{%commerce_orders}}', ['paymentCurrency' => $order->paymentCurrency], ['id' => $order->id]);
    engine()->purgeHistory();

    expect(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);

    $sequence->recoveryWindowMinutes = 45 * 24 * 60;
    $sequences->saveSequence($sequence);
    $summary = engine()->run(new DateTime('+61 minutes'));

    expect($summary)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and(engine()->getRecoveriesByCustomerId($customer->id))->toBe([]);
});

it('stops starting new emails once a run has used its sending time, and leaves the rest for the next run', function() {
    $settings = AbandonedCart::$plugin->getSettings();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    // Enrol four carts while paused, so four first emails are due at once.
    $settings->deliveryPaused = true;

    $names = ['slow.one', 'slow.two', 'slow.three', 'slow.four'];

    foreach ($names as $name) {
        $this->createCart($name . '@example.test', idleMinutes: 90);
    }

    expect(engine()->run())->toMatchArray(['enrolled' => 4, 'sent' => 0]);

    $settings->deliveryPaused = false;
    $attempts = AbandonedCart::$plugin->getAttempts();
    $recoveryIds = [];

    foreach ($names as $name) {
        $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($name . '@example.test');
        $recoveryIds[] = engine()->getRecoveriesByCustomerId($customer->id)[0]->id;
    }

    // A slow mail server: each send takes three seconds.
    $slow = function() {
        sleep(3);
    };

    $attempts->on(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $slow);

    try {
        // The run began long enough ago that two seconds of its sending time are left.
        $startedAt = microtime(true) - verbb\abandonedcart\services\Attempts::SEND_TIME_LIMIT_SECONDS + 2;
        $summary = $attempts->sendDue(new DateTime(), 100, $startedAt);
    } finally {
        $attempts->off(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $slow);
    }

    $firsts = (new craft\db\Query())
        ->select(['status', 'tries', 'leaseToken'])
        ->from(verbb\abandonedcart\db\Table::ATTEMPTS)
        ->where(['recoveryId' => $recoveryIds, 'position' => 1])
        ->all();
    $waiting = array_values(array_filter($firsts, fn(array $row) => $row['status'] === Attempt::STATUS_SCHEDULED));
    $statuses = array_count_values(array_column($firsts, 'status'));
    ksort($statuses);

    // The first send starts in time but uses up what's left. The other three weren't claimed, so they're still
    // scheduled with no tries used.
    expect($summary)->toBe(['sent' => 1, 'failed' => 0, 'cancelled' => 0])
        ->and($statuses)->toBe([Attempt::STATUS_SCHEDULED => 3, Attempt::STATUS_SENT => 1])
        ->and(array_map('intval', array_column($waiting, 'tries')))->toBe([0, 0, 0])
        ->and(array_column($waiting, 'leaseToken'))->toBe([null, null, null]);

    // The next run sends them.
    expect(engine()->run())->toMatchArray(['sent' => 3]);
});

/**
 * Stores Pause All Sending the way a control panel save in another request does, leaving this process's settings
 * model as it loaded them. The test's transaction rolls it back.
 */
function storeDeliveryPaused(bool $paused): void
{
    $path = craft\services\ProjectConfig::PATH_PLUGINS . '.' . AbandonedCart::$plugin->handle . '.settings.deliveryPaused';
    $value = craft\helpers\Json::encode($paused);

    craft\helpers\Db::upsert(craft\db\Table::PROJECTCONFIG, ['path' => $path, 'value' => $value], ['value' => $value]);
}

it('stops a run that’s already sending once sending is paused, and leaves the rest scheduled', function() {
    $settings = AbandonedCart::$plugin->getSettings();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    // Enrol three carts while paused, so three first emails are due at once.
    $settings->deliveryPaused = true;
    $names = ['inflight.one', 'inflight.two', 'inflight.three'];

    foreach ($names as $name) {
        $this->createCart($name . '@example.test', idleMinutes: 90);
    }

    expect(engine()->run())->toMatchArray(['enrolled' => 3, 'sent' => 0]);

    $settings->deliveryPaused = false;
    storeDeliveryPaused(false);
    $attempts = AbandonedCart::$plugin->getAttempts();
    $recoveryIds = [];

    foreach ($names as $name) {
        $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($name . '@example.test');
        $recoveryIds[] = engine()->getRecoveriesByCustomerId($customer->id)[0]->id;
    }

    // Someone pauses sending in the control panel while the first email is going out.
    $pause = function() {
        storeDeliveryPaused(true);
    };

    $attempts->on(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $pause);

    try {
        $summary = $attempts->sendDue(new DateTime());
    } finally {
        $attempts->off(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $pause);
    }

    $firsts = (new craft\db\Query())
        ->select(['status', 'tries', 'leaseToken'])
        ->from(verbb\abandonedcart\db\Table::ATTEMPTS)
        ->where(['recoveryId' => $recoveryIds, 'position' => 1])
        ->all();
    $waiting = array_values(array_filter($firsts, fn(array $row) => $row['status'] === Attempt::STATUS_SCHEDULED));

    // The email already handed to the mailer goes out. The other two weren't claimed, so they wait unchanged.
    expect($summary)->toBe(['sent' => 1, 'failed' => 0, 'cancelled' => 0])
        ->and($waiting)->toHaveCount(2)
        ->and(array_map('intval', array_column($waiting, 'tries')))->toBe([0, 0])
        ->and(array_column($waiting, 'leaseToken'))->toBe([null, null]);

    // Resuming sends them from the next run.
    storeDeliveryPaused(false);

    expect($attempts->sendDue(new DateTime()))->toMatchArray(['sent' => 2]);
});

it('lets the config file’s deliveryPaused override a pause stored in General Settings', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('config.file.sends@example.test', idleMinutes: 90);
    $path = Craft::$app->getConfig()->getConfigFilePath(AbandonedCart::$plugin->handle);

    expect(file_exists($path))->toBeFalse();

    // The project config says paused, but this environment's config file turns sending on, as Craft's settings do.
    storeDeliveryPaused(true);
    file_put_contents($path, "<?php\n\nreturn ['deliveryPaused' => false];\n");

    try {
        $summary = engine()->run();
    } finally {
        unlink($path);
    }

    expect($summary)->toMatchArray(['enrolled' => 1, 'sent' => 1]);
});

it('stops sending a sequence’s emails once it’s switched off during a run, and keeps sending the others', function() {
    $settings = AbandonedCart::$plugin->getSettings();
    $sequences = AbandonedCart::$plugin->getSequences();
    $presets = AbandonedCart::$plugin->getPresets();
    $fallback = $this->turnOn($sequences->getFallbackSequence());
    $bigCarts = $this->turnOn($presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_THREE_REMINDERS), [
        'name' => 'Big Carts',
        'audienceType' => Sequence::AUDIENCE_CART_VALUE,
        'audienceSettings' => ['operator' => 'atLeast', 'amount' => 100],
    ]));

    $settings->deliveryPaused = true;
    $big = $this->createVariant(150);
    $carts = [
        'small.first' => null,
        'big.one' => $big,
        'big.two' => $big,
        'small.second' => null,
        'small.third' => null,
    ];

    foreach ($carts as $name => $variant) {
        $this->createCart($name . '@example.test', $variant, idleMinutes: 240);
    }

    expect(engine()->run())->toMatchArray(['enrolled' => 5, 'sent' => 0]);

    $settings->deliveryPaused = false;
    $recoveries = [];

    // Due oldest first in the order above, so the first email to go out is one of All Other Carts'.
    foreach (array_keys($carts) as $i => $name) {
        $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($name . '@example.test');
        $recoveries[$name] = engine()->getRecoveriesByCustomerId($customer->id)[0];
        craft\helpers\Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['dueAt' => craft\helpers\Db::prepareDateForDb(new DateTime('-' . (60 - $i) . ' minutes'))], ['recoveryId' => $recoveries[$name]->id, 'position' => 1]);
    }

    expect($recoveries['big.one']->sequenceId)->toBe($bigCarts->id)
        ->and($recoveries['small.first']->sequenceId)->toBe($fallback->id);

    // Someone switches All Other Carts off while its first email is going out.
    $attempts = AbandonedCart::$plugin->getAttempts();
    $switchOff = function() use ($sequences, $fallback) {
        $sequence = $sequences->getSequenceById($fallback->id);

        if ($sequence->enabled) {
            $sequence->enabled = false;
            $sequences->saveSequence($sequence);
        }
    };

    $attempts->on(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $switchOff);

    try {
        $summary = $attempts->sendDue(new DateTime());
    } finally {
        $attempts->off(verbb\abandonedcart\services\Attempts::EVENT_BEFORE_SEND, $switchOff);
    }

    $statuses = array_map(fn(Recovery $recovery) => attemptStatuses($recovery)[0], $recoveries);

    expect($summary)->toBe(['sent' => 3, 'failed' => 0, 'cancelled' => 0])
        ->and($statuses)->toBe([
            'small.first' => Attempt::STATUS_SENT,
            'big.one' => Attempt::STATUS_SENT,
            'big.two' => Attempt::STATUS_SENT,
            'small.second' => Attempt::STATUS_SCHEDULED,
            'small.third' => Attempt::STATUS_SCHEDULED,
        ]);
});

/**
 * Trashes a cart as Commerce's Orders screen does, then dates the trash to `$at` in the test's timeline.
 */
function trashCartAt(craft\commerce\elements\Order $order, DateTime $at): void
{
    Craft::$app->getElements()->deleteElement($order);
    $date = craft\helpers\Db::prepareDateForDb($at);
    craft\helpers\Db::update('{{%elements}}', ['dateUpdated' => $date, 'dateDeleted' => $date], ['id' => $order->id], [], false);
}

/**
 * Restores a trashed cart now, which moves only the element's `dateUpdated`, not the order's.
 */
function restoreTrashedCart(craft\commerce\elements\Order $order): void
{
    Craft::$app->getElements()->restoreElement(craft\commerce\elements\Order::find()->id($order->id)->status(null)->trashed(true)->one());
}

it('doesn’t move a cart’s emails later when it’s trashed and restored before the next run', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('restored.before.run@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.before.run@example.test');
    $before = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $due = fn(Recovery $recovery): array => array_map(fn(Attempt $attempt) => $attempt->dueAt->format(DATE_ATOM), $recovery->getAttempts());

    // Staff delete the cart from Commerce's Orders screen by mistake and restore it straight away.
    Craft::$app->getElements()->deleteElement($order);
    restoreTrashedCart($order);
    $summary = engine()->run();
    $after = engine()->getRecoveryById($before->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($before->id), 'type');

    expect($summary)->toMatchArray(['ended' => 0, 'enrolled' => 0, 'sent' => 0])
        ->and($after->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and($after->abandonedAt->format(DATE_ATOM))->toBe($before->abandonedAt->format(DATE_ATOM))
        ->and($due($after))->toBe($due($before))
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('keeps one recovery for a cart trashed and restored before the next run, once it’s been idle for Abandoned After again', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('restored.idle.again@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.idle.again@example.test');
    $before = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $due = fn(Recovery $recovery): array => array_map(fn(Attempt $attempt) => $attempt->dueAt->format(DATE_ATOM), $recovery->getAttempts());

    Craft::$app->getElements()->deleteElement($order);
    restoreTrashedCart($order);

    // The next run comes an hour after the restore, when the restored cart looks idle for Abandoned After.
    $summary = engine()->run(new DateTime('+61 minutes'));
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($summary)->toMatchArray(['enrolled' => 0, 'skipped' => 0, 'sent' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->id)->toBe($before->id)
        ->and($recoveries[0]->status)->toBe(Recovery::STATUS_ACTIVE)
        ->and($recoveries[0]->abandonedAt->format(DATE_ATOM))->toBe($before->abandonedAt->format(DATE_ATOM))
        ->and($due($recoveries[0]))->toBe($due($before));
});

it('doesn’t send a stopped cart’s emails again when it’s trashed and restored', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('restored.stopped@example.test', idleMinutes: 30 * 60);
    // Email 1 goes out 90 minutes after the cart was abandoned, then staff stop the cart's emails.
    engine()->run(new DateTime('-1710 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.stopped@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);

    Craft::$app->getElements()->deleteElement($order);
    restoreTrashedCart($order);

    // An hour after the restore, email 2 of the original schedule is overdue.
    $later = engine()->run(new DateTime('+61 minutes'));
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($later)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_STOPPED);
});

it('doesn’t enrol a stopped cart again when Commerce updates only the order’s own row', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('order.row.only@example.test', idleMinutes: 30 * 60);
    engine()->run(new DateTime('-1710 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('order.row.only@example.test');
    engine()->endRecovery(engine()->getRecoveriesByCustomerId($customer->id)[0], Recovery::END_STOPPED);

    // Such as deleting a payment currency, which stamps the order's own `dateUpdated` but not the element's.
    craft\helpers\Db::update('{{%commerce_orders}}', ['paymentCurrency' => $order->paymentCurrency], ['id' => $order->id]);
    $later = engine()->run(new DateTime('+61 minutes'));
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($later)->toMatchArray(['enrolled' => 0, 'sent' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_STOPPED);
});

it('doesn’t move a cart’s emails later when Commerce updates only the order’s own row', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('order.row.active@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('order.row.active@example.test');
    $before = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $due = fn(Recovery $recovery): array => array_map(fn(Attempt $attempt) => $attempt->dueAt->format(DATE_ATOM), $recovery->getAttempts());

    // As in the test above, the order's own `dateUpdated` moves and the element's doesn't.
    craft\helpers\Db::update('{{%commerce_orders}}', ['paymentCurrency' => $order->paymentCurrency], ['id' => $order->id]);
    engine()->rescheduleChangedCarts();
    $after = engine()->getRecoveryById($before->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($before->id), 'type');

    expect($after->abandonedAt->format(DATE_ATOM))->toBe($before->abandonedAt->format(DATE_ATOM))
        ->and($due($after))->toBe($due($before))
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('doesn’t skip a cart again when it’s trashed and restored', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $customers->changeStatus($customers->getOrCreateCustomer('restored.skipped@example.test'), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);
    $order = $this->createCart('restored.skipped@example.test', idleMinutes: 90);
    $first = engine()->run();

    Craft::$app->getElements()->deleteElement($order);
    restoreTrashedCart($order);
    $later = engine()->run(new DateTime('+61 minutes'));
    $reasons = (new craft\db\Query())->select(['reason'])->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $order->id])->column();

    expect($first)->toMatchArray(['skipped' => 1])
        ->and($later)->toMatchArray(['enrolled' => 0, 'skipped' => 0])
        ->and($reasons)->toBe([SkippedCart::REASON_DO_NOT_EMAIL]);
});

/**
 * Gives a cart a shipping and billing address and saves it, with each address save slow enough that the element's
 * `dateUpdated`, which Craft moves when it saves the order's addresses, ends up later than the order's own.
 */
function saveCartWithSlowAddresses(craft\commerce\elements\Order $order): craft\commerce\elements\Order
{
    if (!method_exists(craft\services\Elements::class, 'touchOwners')) {
        test()->markTestSkipped('This Craft version doesn’t move an order’s element date when its addresses are saved.');
    }

    $address = ['countryCode' => 'US', 'addressLine1' => '1 Main St', 'locality' => 'Springfield', 'administrativeArea' => 'IL', 'postalCode' => '62701'];
    $order = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    $order->setShippingAddress($address);
    $order->setBillingAddress($address);
    $slow = static fn() => usleep(600000);
    yii\base\Event::on(craft\elements\Address::class, craft\base\Element::EVENT_BEFORE_SAVE, $slow);

    try {
        Craft::$app->getElements()->saveElement($order, false);
    } finally {
        yii\base\Event::off(craft\elements\Address::class, craft\base\Element::EVENT_BEFORE_SAVE, $slow);
    }

    return craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
}

/**
 * The element's and the order's own `dateUpdated` for a cart.
 */
function cartDates(craft\commerce\elements\Order $order): array
{
    return (new craft\db\Query())
        ->select(['element' => 'e.dateUpdated', 'order' => 'o.dateUpdated'])
        ->from(['e' => '{{%elements}}'])
        ->innerJoin(['o' => '{{%commerce_orders}}'], '[[o.id]] = [[e.id]]')
        ->where(['e.id' => $order->id])
        ->one();
}

it('skips a cart once when saving its addresses left its element a second later than the order', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $customers = AbandonedCart::$plugin->getCustomers();
    $customers->changeStatus($customers->getOrCreateCustomer('slow.address.skipped@example.test'), Customer::STATUS_DO_NOT_EMAIL, Customer::SOURCE_STAFF);
    $order = saveCartWithSlowAddresses($this->createCart('slow.address.skipped@example.test'));
    $dates = cartDates($order);

    $runs = array_map(fn(string $at) => engine()->run(new DateTime($at))['skipped'], ['+61 minutes', '+66 minutes', '+71 minutes']);
    $rows = (int)(new craft\db\Query())->from('{{%abandonedcart_skippedcarts}}')->where(['orderId' => $order->id])->count();

    expect($dates['element'] > $dates['order'])->toBeTrue()
        ->and($runs)->toBe([1, 0, 0])
        ->and($rows)->toBe(1);
});

it('doesn’t move a cart’s emails later when saving its addresses left its element a second later than the order', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = saveCartWithSlowAddresses($this->createCart('slow.address.enrolled@example.test'));
    $dates = cartDates($order);
    engine()->run(new DateTime('+61 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('slow.address.enrolled@example.test');
    $before = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $due = fn(Recovery $recovery): array => array_map(fn(Attempt $attempt) => $attempt->dueAt->format(DATE_ATOM), $recovery->getAttempts());

    engine()->run(new DateTime('+66 minutes'));
    $after = engine()->getRecoveryById($before->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($before->id), 'type');

    expect($dates['element'] > $dates['order'])->toBeTrue()
        ->and($after->abandonedAt->format(DATE_ATOM))->toBe($before->abandonedAt->format(DATE_ATOM))
        ->and($due($after))->toBe($due($before))
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('doesn’t send its emails again when a cart is restored from the trash after its recovery ended', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('restored.after.ended@example.test', idleMinutes: 30 * 60);
    // Email 1 goes out 90 minutes after the cart was abandoned.
    engine()->run(new DateTime('-1710 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.after.ended@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // Staff trash the cart. By the next run email 2 has fallen due, so the recovery has ended as Cart deleted.
    trashCartAt($order, new DateTime('-27 hours'));
    engine()->run(new DateTime('-1 hour'));
    $ended = engine()->getRecoveryById($recovery->id);
    restoreTrashedCart($order);

    // An hour after the restore, email 2 of the original schedule is long overdue.
    $later = engine()->run(new DateTime('+61 minutes'));
    $recovery = engine()->getRecoveryById($recovery->id);

    expect($ended->endReason)->toBe(Recovery::END_ORDER_REMOVED)
        ->and($later)->toMatchArray(['sent' => 0, 'enrolled' => 0])
        ->and(engine()->getRecoveriesByCustomerId($customer->id))->toHaveCount(1)
        ->and($recovery->endReason)->toBe(Recovery::END_ORDER_REMOVED)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED]);
});

it('doesn’t send every overdue email at once to a cart restored from the trash', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('restored.all.overdue@example.test', idleMinutes: 80 * 60);
    // Email 1 goes out 90 minutes after the cart was abandoned.
    engine()->run(new DateTime('-4710 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.all.overdue@example.test');

    trashCartAt($order, new DateTime('-77 hours'));
    engine()->run(new DateTime('-50 hours'));
    restoreTrashedCart($order);

    // All three emails of the original schedule are overdue by now.
    $later = engine()->run(new DateTime('+61 minutes'));
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($later)->toMatchArray(['sent' => 0, 'enrolled' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_ORDER_REMOVED);
});

it('doesn’t send a restored cart’s emails again once it’s been idle for a long Abandoned After', function() {
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $sequence->abandonedAfterMinutes = 1440;
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);
    $this->turnOn($sequence, '-10 days');
    $order = $this->createCart('restored.long.wait@example.test', idleMinutes: 80 * 60);
    // Email 1 goes out a day and 10 minutes after the cart was abandoned.
    engine()->run(new DateTime('-3350 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.long.wait@example.test');

    trashCartAt($order, new DateTime('-55 hours'));
    engine()->run(new DateTime('-6 hours'));
    restoreTrashedCart($order);

    // A day after the restore, the cart has been idle for Abandoned After again.
    $later = engine()->run(new DateTime('+1441 minutes'));
    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);

    expect($later)->toMatchArray(['sent' => 0, 'enrolled' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recoveries[0]->endReason)->toBe(Recovery::END_ORDER_REMOVED);
});

it('enrols a cart restored from the trash again once the customer changes it after its recovery ended', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $order = $this->createCart('restored.then.changed@example.test', idleMinutes: 30 * 60);
    // Email 1 goes out 90 minutes after the cart was abandoned.
    engine()->run(new DateTime('-1710 minutes'));
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.then.changed@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    trashCartAt($order, new DateTime('-27 hours'));
    engine()->run(new DateTime('-1 hour'));
    restoreTrashedCart($order);

    // The customer changes the restored cart and leaves it again.
    $restored = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    Craft::$app->getElements()->saveElement($restored, false);
    $changedAt = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one()->dateUpdated;

    $later = engine()->run(new DateTime('+61 minutes'));
    $active = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->getIsActive()));

    expect($later)->toMatchArray(['enrolled' => 1, 'sent' => 1])
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->not->toBe($original->id)
        ->and($active[0]->orderId)->toBe($order->id)
        ->and($active[0]->abandonedAt)->toEqual($changedAt)
        ->and(attemptStatuses($active[0]))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED]);
});

it('ends the recovery of a cart deleted to the trash on the next run, without moving its emails', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('trashed.cart@example.test', idleMinutes: 90);
    engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('trashed.cart@example.test')->id)[0];
    $due = array_map(fn(Attempt $attempt) => $attempt->dueAt, $recovery->getAttempts());

    // Commerce's Orders screen trashes a cart, which also moves the element's `dateUpdated`.
    Craft::$app->getElements()->deleteElement($order);

    $summary = engine()->run();
    $recovery = engine()->getRecoveryById($recovery->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($summary['ended'])->toBe(1)
        ->and($recovery->status)->toBe(Recovery::STATUS_ENDED)
        ->and($recovery->endReason)->toBe(Recovery::END_ORDER_REMOVED)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        ->and(array_map(fn(Attempt $attempt) => $attempt->dueAt, $recovery->getAttempts()))->toEqual($due)
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('doesn’t move later emails when a cart in recovery is trashed', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('trashed.waiting@example.test', idleMinutes: 90);
    engine()->run();
    $recovery = engine()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('trashed.waiting@example.test')->id)[0];
    $due = array_map(fn(Attempt $attempt) => $attempt->dueAt, $recovery->getAttempts());

    // Before a run's sweep has ended it, such as when the sweep's batch is full.
    Craft::$app->getElements()->deleteElement($order);
    engine()->rescheduleChangedCarts();

    $after = engine()->getRecoveryById($recovery->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($after->abandonedAt)->toEqual($recovery->abandonedAt)
        ->and(array_map(fn(Attempt $attempt) => $attempt->dueAt, $after->getAttempts()))->toEqual($due)
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('leaves a cart restored from the trash out of recovery, without sending its emails again', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('restored.cart@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.cart@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];

    Craft::$app->getElements()->deleteElement($order);
    engine()->run();
    Craft::$app->getElements()->restoreElement(craft\commerce\elements\Order::find()->id($order->id)->status(null)->trashed(true)->one());
    engine()->run();

    // A day later, email 2 of the original schedule has fallen due.
    $later = engine()->run(new DateTime('+1 day'));

    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);
    $recovery = engine()->getRecoveryById($recovery->id);
    $types = array_column(AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($recovery->id), 'type');

    expect($later)->toMatchArray(['sent' => 0, 'enrolled' => 0])
        ->and($recoveries)->toHaveCount(1)
        ->and($recovery->status)->toBe(Recovery::STATUS_ENDED)
        ->and($recovery->endReason)->toBe(Recovery::END_ORDER_REMOVED)
        ->and(attemptStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        ->and($types)->not->toContain(verbb\abandonedcart\services\Activities::TYPE_RESCHEDULED);
});

it('doesn’t send the whole sequence again to a cart restored from the trash after its last email', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-5 days');
    $order = $this->createCart('restored.finished@example.test', idleMinutes: 4400);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.finished@example.test');
    $recovery = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $sent = attemptStatuses($recovery);

    Craft::$app->getElements()->deleteElement($order);
    engine()->run();
    Craft::$app->getElements()->restoreElement(craft\commerce\elements\Order::find()->id($order->id)->status(null)->trashed(true)->one());
    $later = engine()->run(new DateTime('+2 hours'));

    expect($sent)->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SENT])
        ->and($later)->toMatchArray(['sent' => 0, 'enrolled' => 0])
        ->and(engine()->getRecoveriesByCustomerId($customer->id))->toHaveCount(1)
        ->and(engine()->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_ORDER_REMOVED);
});

it('enrols a cart restored from the trash again once the customer changes it', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('restored.changed@example.test', idleMinutes: 90);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('restored.changed@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    Craft::$app->getElements()->deleteElement($order);
    engine()->run();
    Craft::$app->getElements()->restoreElement(craft\commerce\elements\Order::find()->id($order->id)->status(null)->trashed(true)->one());

    // The customer changes the restored cart and leaves it again.
    $restored = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one();
    Craft::$app->getElements()->saveElement($restored, false);
    $changedAt = craft\commerce\elements\Order::find()->id($order->id)->status(null)->one()->dateUpdated;

    $later = engine()->run(new DateTime('+2 hours'));
    $active = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->getIsActive()));

    expect($later['enrolled'])->toBe(1)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->not->toBe($original->id)
        ->and($active[0]->orderId)->toBe($order->id)
        ->and($active[0]->abandonedAt)->toEqual($changedAt);
});

it('keeps the recovery on the customer’s newer cart when a cart they left earlier is abandoned', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $current = $this->createCart('back.again@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('back.again@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // The customer left a cart on another device, then came back to the cart in recovery and changed it after that.
    $left = $this->createCart('back.again@example.test', idleMinutes: 100);
    $this->backdateCart($current, 70);
    engine()->rescheduleChangedCarts();
    $before = engine()->getRecoveryById($original->id);
    $summary = engine()->run();

    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);
    $active = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->getIsActive()));
    $ended = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->orderId === $left->id));
    $activities = $ended ? AbandonedCart::$plugin->getActivities()->getActivitiesByRecoveryId($ended[0]->id) : [];

    expect($summary['enrolled'])->toBe(0)
        ->and($summary['skipped'])->toBe(0)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($current->id)
        ->and($active[0]->cartTotal)->toEqual($before->cartTotal)
        ->and($active[0]->abandonedAt)->toEqual($before->abandonedAt)
        ->and(attemptStatuses($active[0]))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED, Attempt::STATUS_SCHEDULED])
        ->and(array_map(fn(Attempt $attempt) => $attempt->dueAt, $active[0]->getAttempts()))->toEqual(array_map(fn(Attempt $attempt) => $attempt->dueAt, $before->getAttempts()))
        ->and($ended)->toHaveCount(1)
        ->and($ended[0]->status)->toBe(Recovery::STATUS_ENDED)
        ->and($ended[0]->endReason)->toBe(Recovery::END_NEWER_CART)
        ->and($ended[0]->getAttempts())->toBeEmpty()
        ->and($activities[0]['data']['recoveryId'] ?? null)->toBe($original->id)
        ->and(array_map(fn($order) => $order->id, engine()->discover(new DateTime())))->not->toContain($left->id);

    // Once the customer changes the cart they left, it's their newer cart and takes over.
    $this->backdateCart($left, 65);
    $summary = engine()->run();

    $active = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->getIsActive()));

    expect($summary['enrolled'])->toBe(1)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($left->id);
});

it('lets a newer cart take over although a recovery link to the cart in recovery was opened after the other cart changed', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $restored = $this->createCart('scanned.link@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('scanned.link@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // The customer's other cart was last changed after the cart in recovery. Email 1's link was then opened, as a mail
    // filter's link scanner does, without the cart in recovery changing. That alone doesn't make it newer.
    $newer = $this->createCart('scanned.link@example.test', idleMinutes: 100);
    engine()->recordVisit($original, $original->getAttempts()[0], 'restored');
    $summary = engine()->run();

    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);
    $active = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->getIsActive()));
    $ended = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->orderId === $restored->id && !$recovery->getIsActive()));

    expect($summary['enrolled'])->toBe(1)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($newer->id)
        ->and($ended)->toHaveCount(1)
        ->and($ended[0]->endReason)->toBe(Recovery::END_NEWER_CART);
});

it('lets another cart take over from a cart in recovery that the customer emptied', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $emptied = $this->createCart('fresh.start@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('fresh.start@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // The customer built a cart on their phone, then emptied the cart in recovery to carry on with it.
    $phone = $this->createCart('fresh.start@example.test', idleMinutes: 100);
    $emptied->setLineItems([]);
    Craft::$app->getElements()->saveElement($emptied, false);
    $this->backdateCart($emptied, 70);
    $summary = engine()->run();

    $active = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->getIsActive()));

    expect(craft\commerce\Plugin::getInstance()->getLineItems()->getAllLineItemsByOrderId($emptied->id))->toBeEmpty()
        ->and($summary['enrolled'])->toBe(1)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($phone->id);
});

it('doesn’t let an older cart replace a cart in recovery whose sequence was deleted', function() {
    $presets = AbandonedCart::$plugin->getPresets();
    $sequences = AbandonedCart::$plugin->getSequences();
    $highValue = $this->turnOn($presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_HIGH_VALUE_CARTS), ['audienceSettings' => ['operator' => 'atLeast', 'amount' => 100]]));
    $fallback = $sequences->getFallbackSequence();
    $fallback->contactLimitMinutes = 0;
    $this->turnOn($fallback);
    $current = $this->createCart('kept.shopping@example.test', $this->createVariant(150), idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('kept.shopping@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];
    $sequences->deleteSequence($highValue);

    $left = $this->createCart('kept.shopping@example.test', idleMinutes: 100);
    $this->backdateCart($current, 70);
    $summary = engine()->run();

    $recoveries = engine()->getRecoveriesByCustomerId($customer->id);
    $active = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->getIsActive()));
    $ended = array_values(array_filter($recoveries, fn(Recovery $recovery) => $recovery->orderId === $left->id));

    expect($original->sequenceId)->toBe($highValue->id)
        ->and($summary['enrolled'])->toBe(0)
        ->and($active)->toHaveCount(1)
        ->and($active[0]->id)->toBe($original->id)
        ->and($active[0]->orderId)->toBe($current->id)
        ->and($ended)->toHaveCount(1)
        ->and($ended[0]->endReason)->toBe(Recovery::END_NEWER_CART)
        ->and($ended[0]->getAttempts())->toBeEmpty();
});

it('ends the recovery of a cart in recovery that staff deleted, rather than moving it to the customer’s other cart', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $deleted = $this->createCart('trashed.cart@example.test', idleMinutes: 300);
    engine()->run();
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('trashed.cart@example.test');
    $original = engine()->getRecoveriesByCustomerId($customer->id)[0];

    // The cart in recovery changed after the customer's other cart, then staff deleted it, which only trashes it.
    $other = $this->createCart('trashed.cart@example.test', idleMinutes: 100);
    $this->backdateCart($deleted, 70);
    engine()->rescheduleChangedCarts();
    Craft::$app->getElements()->deleteElement($deleted);
    $summary = engine()->run();

    // A deleted cart ends its recovery, as a permanently deleted one does, so the other cart is a new abandonment
    // that the Contact Limit holds back.
    $active = array_values(array_filter(engine()->getRecoveriesByCustomerId($customer->id), fn(Recovery $recovery) => $recovery->getIsActive()));
    $ended = engine()->getRecoveryById($original->id);
    $skipped = (new craft\db\Query())->select(['reason'])->from(['{{%abandonedcart_skippedcarts}}'])->where(['orderId' => $other->id])->column();

    expect(craft\commerce\elements\Order::find()->id($deleted->id)->status(null)->trashed()->exists())->toBeTrue()
        ->and($summary)->toMatchArray(['ended' => 1, 'enrolled' => 0, 'skipped' => 1])
        ->and($ended->endReason)->toBe(Recovery::END_ORDER_REMOVED)
        ->and($active)->toBeEmpty()
        ->and($skipped)->toBe([verbb\abandonedcart\models\SkippedCart::REASON_CONTACT_LIMIT]);
});
