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
 * The text of the cart page's outcome box, rendered from the real template. Craft's `_layouts/cp` chrome needs a web
 * session, so it's swapped for a bare shell through the plugin layout's `parentLayout` variable.
 */
function nextEmailCartPage(User $admin, Recovery $recovery): string
{
    return nextEmailAsAdmin($admin, function(CartsController $controller) use ($admin, $recovery): string {
        $response = $controller->actionView($recovery->id);
        $view = Craft::$app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% block content %}{% endblock %}{% endblock %}');
        $html = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);

        preg_match('#<div class="ac-outcome ac-outcome--\w+">(.*?)<div class="ac-card">#s', $html, $matches);

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($matches[1] ?? ''))));
    });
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
