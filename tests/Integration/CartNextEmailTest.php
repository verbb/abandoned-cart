<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Presets;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function nextEmailAdmin(): User
{
    $user = new User(['username' => 'next-email-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);
    Craft::$app->getElements()->saveElement($user, false);

    return $user;
}

/**
 * Runs a Carts controller action as a signed-in admin in a web request.
 */
function nextEmailAsAdmin(User $admin, callable $fn, array $params = []): mixed
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams($params);
    $request->getHeaders()->set('Accept', 'application/json');
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);

    try {
        return $fn(new CartsController('carts', AbandonedCart::$plugin));
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * The cart page, rendered from the real template. Craft's `_layouts/cp` chrome needs a web session, so it's swapped for a
 * bare shell through the plugin layout's `parentLayout` variable.
 */
function nextEmailCartHtml(User $admin, Recovery $recovery): string
{
    return nextEmailAsAdmin($admin, function(CartsController $controller) use ($admin, $recovery): string {
        $response = $controller->actionView($recovery->id);
        $view = Craft::$app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% block content %}{% endblock %}{% endblock %}');

        return $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);
    });
}

/**
 * The text of the cart page's outcome box.
 */
function nextEmailCartPage(User $admin, Recovery $recovery): string
{
    preg_match('#<div class="ac-outcome ac-outcome--\w+">(.*?)<div class="ac-card">#s', nextEmailCartHtml($admin, $recovery), $matches);

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($matches[1] ?? ''))));
}

/**
 * The class and text of each email in the cart page's Journey.
 */
function nextEmailJourney(User $admin, Recovery $recovery): array
{
    preg_match('#<ol class="ac-journey">(.*?)</ol>#s', nextEmailCartHtml($admin, $recovery), $matches);
    preg_match_all('#<li class="ac-journey--(\w+)">(.*?)</li>#s', $matches[1] ?? '', $steps, PREG_SET_ORDER);
    $steps = array_map(static fn(array $step): string => $step[1] . ': ' . trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($step[2])))), $steps);

    return array_values(array_filter($steps, static fn(string $step): bool => str_contains($step, 'mail ')));
}

/**
 * The cart's Detail column in the Carts list.
 */
function nextEmailListDetail(User $admin, Recovery $recovery): ?string
{
    return nextEmailAsAdmin($admin, function(CartsController $controller) use ($recovery): ?string {
        foreach ($controller->actionList()->data['data'] as $row) {
            if ($row['id'] === 'recovery-' . $recovery->id) {
                return $row['detail'];
            }
        }

        return null;
    }, ['status' => 'all', 'per_page' => 100]);
}

function nextEmailRecovery(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

function nextEmailMakeDue(Recovery $recovery, int $position): void
{
    Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb(new DateTime('-5 minutes'))], ['recoveryId' => $recovery->id, 'position' => $position]);
}

it('says a switched-off sequence’s next email is held rather than sending on the next run', function() {
    $admin = nextEmailAdmin();
    $sequences = AbandonedCart::$plugin->getSequences();
    $sequence = $this->turnOn($sequences->getFallbackSequence());
    $this->createCart('held.off@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('held.off@example.test');

    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 sends in')
        ->and(nextEmailListDetail($admin, $recovery))->toStartWith('Email 2 in');

    $sequence->enabled = false;
    $sequences->saveSequence($sequence);
    nextEmailMakeDue($recovery, 2);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();

    expect($summary['sent'])->toBe(0)
        ->and(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 is held while the sequence is off')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 is held while the sequence is off');

    $sequence->enabled = true;
    $sequences->saveSequence($sequence);

    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 sends on the next run')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 on the next run');
});

it('says the next email is held while all sending is paused', function() {
    $admin = nextEmailAdmin();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('held.paused@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('held.paused@example.test');

    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;
    nextEmailMakeDue($recovery, 2);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();

    expect($summary['sent'])->toBe(0)
        ->and(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 is held while sending is paused')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 is held while sending is paused');
});

it('doesn’t promise emails from a deleted sequence, before or after the run cancels them', function() {
    $admin = nextEmailAdmin();
    $presets = AbandonedCart::$plugin->getPresets();
    $bigCarts = $this->turnOn($presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_THREE_REMINDERS), [
        'name' => 'Big Carts',
        'audienceType' => Sequence::AUDIENCE_CART_VALUE,
        'audienceSettings' => ['operator' => 'atLeast', 'amount' => 100],
    ]));
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('deleted.sequence@example.test', $this->createVariant(150), idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('deleted.sequence@example.test');

    expect($recovery->sequenceId)->toBe($bigCarts->id)
        ->and(AbandonedCart::$plugin->getSequences()->deleteSequence($bigCarts))->toBeTrue();

    $page = nextEmailCartPage($admin, $recovery);

    expect($page)->toStartWith('No more emails to send')
        ->and($page)->not->toContain('“”')
        ->and($page)->not->toContain('Send Now')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('No more emails to send');

    // Once emails 2 and 3 come due, the run cancels them rather than sending them, and the cart stays in recovery.
    nextEmailMakeDue($recovery, 2);
    nextEmailMakeDue($recovery, 3);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();
    $statuses = array_map(static fn(Attempt $attempt): string => $attempt->status, AbandonedCart::$plugin->getAttempts()->getAttemptsByRecoveryId($recovery->id));
    $page = nextEmailCartPage($admin, $recovery);

    expect($summary['sent'])->toBe(0)
        ->and($statuses)->toBe([Attempt::STATUS_SENT, Attempt::STATUS_CANCELLED, Attempt::STATUS_CANCELLED])
        ->and(AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id)->getIsActive())->toBeTrue()
        ->and($page)->toStartWith('No more emails to send')
        ->and($page)->not->toContain('All emails sent')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('No more emails to send');
});

it('passes over an email deleted from the sequence to the next one that will be sent', function() {
    $admin = nextEmailAdmin();
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('deleted.email@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('deleted.email@example.test');
    [, $second, $third] = $sequence->getEmails();

    AbandonedCart::$plugin->getEmails()->deleteEmail($second);
    nextEmailMakeDue($recovery, 2);
    $page = nextEmailCartPage($admin, $recovery);

    expect($page)->toStartWith('Email 3 sends in')
        ->and($page)->toContain('“' . $third->subject . '”')
        ->and(nextEmailListDetail($admin, $recovery))->toStartWith('Email 3 in');

    // The run cancels email 2 and sends email 3, so every email still in the sequence has gone out.
    nextEmailMakeDue($recovery, 3);
    $summary = AbandonedCart::$plugin->getRecoveries()->run();

    expect($summary['sent'])->toBe(1)
        ->and(nextEmailCartPage($admin, $recovery))->toStartWith('All emails sent')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('All emails sent');
});

it('shows an email deleted from its sequence as not sent in the Journey, before and after the run cancels it', function() {
    $admin = nextEmailAdmin();
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('deleted.journey@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('deleted.journey@example.test');

    expect(nextEmailJourney($admin, $recovery)[1])->toStartWith('scheduled: Email 2 scheduled Due ')
        ->and(AbandonedCart::$plugin->getEmails()->deleteEmail($sequence->getEmails()[1]))->toBeTrue();

    $journey = nextEmailJourney($admin, $recovery);

    expect($journey)->toHaveCount(3)
        ->and($journey[0])->toStartWith('sent: Email 1 sent ')
        ->and($journey[1])->toBe('cancelled: Email 2 not sent the email was deleted from its sequence')
        ->and($journey[2])->toStartWith('scheduled: Email 3 scheduled Due ');

    // The run stores what the page already showed.
    nextEmailMakeDue($recovery, 2);
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(AbandonedCart::$plugin->getAttempts()->getAttemptsByRecoveryId($recovery->id)[1]->status)->toBe(Attempt::STATUS_CANCELLED)
        ->and(nextEmailJourney($admin, $recovery)[1])->toBe($journey[1]);
});

it('doesn’t promise an email due as the recovery period ends, and still offers Send Now for it', function() {
    $admin = nextEmailAdmin();
    $plugin = AbandonedCart::$plugin;
    $sequence = $plugin->getSequences()->getFallbackSequence();
    // Email 2 is due 1 day after email 1, the moment a 1-day recovery period ends.
    $sequence->recoveryWindowMinutes = 1440;
    $sequence = $this->turnOn($sequence);
    $this->createCart('late.window@example.test', idleMinutes: 90);
    $plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('late.window@example.test');
    $second = $recovery->getAttempts()[1];
    $moveSecond = fn(DateTime $dueAt) => Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb($dueAt)], ['id' => $second->id]);

    expect($second->dueAt->getTimestamp())->toBe($recovery->expiresAt->getTimestamp());

    // Due a minute sooner, it can still go out.
    $moveSecond((clone $recovery->expiresAt)->modify('-1 minute'));
    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 sends in')
        ->and(nextEmailJourney($admin, $recovery)[1])->toStartWith('scheduled: Email 2 scheduled Due ')
        ->and(nextEmailListDetail($admin, $recovery))->toStartWith('Email 2 in');

    $moveSecond($recovery->expiresAt);
    $page = nextEmailCartPage($admin, $recovery);
    $journey = nextEmailJourney($admin, $recovery);

    expect($page)->toStartWith('Email 2 won’t be sent “' . $sequence->getEmails()[1]->subject . '” is due ')
        ->and($page)->toContain('Emails that haven’t been sent when the recovery period ends, ')
        ->and($page)->toEndWith('Send Now')
        ->and($journey[0])->toStartWith('sent: Email 1 sent ')
        ->and($journey[1])->toStartWith('scheduled: Email 2 won’t be sent Due ')
        ->and($journey[1])->toEndWith(', once the recovery period has ended')
        ->and($journey[2])->toStartWith('scheduled: Email 3 won’t be sent Due ')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 won’t be sent');

    // Sending again after a pause wouldn't send it either, so it isn't described as held.
    $plugin->getSettings()->deliveryPaused = true;
    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 won’t be sent')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 won’t be sent');
    $plugin->getSettings()->deliveryPaused = false;

    expect($plugin->getAttempts()->sendNow($recovery, $second))->toBe('sent');
});

it('doesn’t promise an email that cart changes moved past the end of the recovery period', function() {
    $admin = nextEmailAdmin();
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-10 days');
    $day = 24 * 60;

    // Left 6 days ago with the default 7-day recovery period, and changed 3 days and 5 days after that.
    $order = $this->createCart('late.changes@example.test', idleMinutes: 6 * $day);
    $recoveries->run(new DateTime('-6 days +65 minutes'));
    $recoveries->run(new DateTime('-5 days +65 minutes'));
    $this->backdateCart($order, 3 * $day);
    $recoveries->run(new DateTime('-3 days +5 minutes'));
    $this->backdateCart($order, $day);
    $recoveries->run();
    $recovery = nextEmailRecovery('late.changes@example.test');
    $statuses = array_map(static fn(Attempt $attempt): string => $attempt->status, $recovery->getAttempts());

    expect($statuses)->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SCHEDULED])
        ->and($recovery->getAttempts()[2]->dueAt > $recovery->expiresAt)->toBeTrue()
        ->and(nextEmailCartPage($admin, $recovery))->toStartWith('Email 3 won’t be sent')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 3 won’t be sent');

    // The run ends the recovery instead of sending it.
    $summary = $recoveries->run(new DateTime('+26 hours'));

    expect($summary)->toMatchArray(['ended' => 1, 'sent' => 0])
        ->and($recoveries->getRecoveryById($recovery->id)->getAttempts()[2]->status)->toBe(Attempt::STATUS_CANCELLED);
});

it('doesn’t promise an email still waiting once the recovery period is over, or offer Send Now for it', function() {
    $admin = nextEmailAdmin();
    $plugin = AbandonedCart::$plugin;
    $sequence = $this->turnOn($plugin->getSequences()->getFallbackSequence());
    $this->createCart('period.over@example.test', idleMinutes: 90);
    $plugin->getRecoveries()->run();
    $recovery = nextEmailRecovery('period.over@example.test');
    $endPeriod = fn(string $when) => Db::update(Table::RECOVERIES, ['expiresAt' => Db::prepareDateForDb(new DateTime($when))], ['id' => $recovery->id]);
    $setEnabled = function(bool $enabled) use ($plugin, $sequence): void {
        $sequence->enabled = $enabled;
        $plugin->getSequences()->saveSequence($sequence);
    };

    // Email 2 fell due while nothing was running. A run before the period ends still sends it.
    nextEmailMakeDue($recovery, 2);
    $endPeriod('+1 hour');

    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 sends on the next run')
        ->and(nextEmailCartPage($admin, $recovery))->toEndWith('Send Now')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 on the next run')
        ->and($plugin->getReports()->getRightNow()['scheduled'])->toBe(1);

    // The period ends after the email was due, and no run has ended the recovery yet.
    $endPeriod('-1 minute');
    $page = nextEmailCartPage($admin, $recovery);
    $journey = nextEmailJourney($admin, $recovery);

    expect($page)->toStartWith('Email 2 won’t be sent')
        ->and($page)->not->toContain('Send Now')
        ->and($journey[1])->toStartWith('scheduled: Email 2 won’t be sent Due ')
        ->and($journey[1])->not->toContain('once the recovery period has ended')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 won’t be sent')
        ->and($plugin->getReports()->getRightNow()['scheduled'])->toBe(0);

    // With the sequence off, turning it on again wouldn't send it either.
    $setEnabled(false);
    expect(nextEmailCartPage($admin, $recovery))->toStartWith('Email 2 won’t be sent')
        ->and(nextEmailListDetail($admin, $recovery))->toBe('Email 2 won’t be sent');
    $setEnabled(true);

    $summary = $plugin->getRecoveries()->run();

    expect($summary)->toMatchArray(['ended' => 1, 'sent' => 0])
        ->and($plugin->getRecoveries()->getRecoveryById($recovery->id)->getAttempts()[1]->status)->toBe(Attempt::STATUS_CANCELLED);
});
