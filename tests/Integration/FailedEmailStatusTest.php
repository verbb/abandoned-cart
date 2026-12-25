<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function failedEmailAdmin(): User
{
    $user = new User(['username' => 'failed-email-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);
    Craft::$app->getElements()->saveElement($user, false);

    return $user;
}

/**
 * Runs a Carts controller action as a signed-in admin in a web request.
 */
function failedEmailAsAdmin(User $admin, callable $fn, array $params = []): mixed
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
function failedEmailCartPage(User $admin, Recovery $recovery): string
{
    return failedEmailAsAdmin($admin, function(CartsController $controller) use ($admin, $recovery): string {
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
function failedEmailListDetail(User $admin, Recovery $recovery): ?string
{
    return failedEmailAsAdmin($admin, function(CartsController $controller) use ($recovery): ?string {
        foreach ($controller->actionList()->data['data'] as $row) {
            if ($row['id'] === 'recovery-' . $recovery->id) {
                return $row['detail'];
            }
        }

        return null;
    }, ['status' => 'all', 'per_page' => 100]);
}

function failedEmailRecovery(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

function failedEmailStatuses(Recovery $recovery): array
{
    return array_map(static fn(Attempt $attempt): string => $attempt->status, AbandonedCart::$plugin->getAttempts()->getAttemptsByRecoveryId($recovery->id));
}

/**
 * Runs `$fn` while the mailer refuses every message, as it does when the mail server can't be reached.
 */
function failedEmailRefusingMail(callable $fn): void
{
    $mailer = Craft::$app->getMailer();
    $refuse = static function(MailEvent $event): void {
        $event->isValid = false;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $refuse);

    try {
        $fn();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $refuse);
    }
}

/**
 * Sends the recovery's scheduled emails, or only the one at `$position`, moving each one's due date (including the
 * automatic retries' later dates) into the past first, until none is left scheduled. An email whose every try fails
 * ends as Failed.
 */
function failedEmailSendAll(Recovery $recovery, ?int $position = null): void
{
    $where = ['recoveryId' => $recovery->id, 'status' => Attempt::STATUS_SCHEDULED] + ($position ? ['position' => $position] : []);

    for ($i = 0; $i < 12 && (new craft\db\Query())->from([Table::ATTEMPTS])->where($where)->exists(); $i++) {
        Db::update(Table::ATTEMPTS, ['dueAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], $where);
        AbandonedCart::$plugin->getAttempts()->sendDue(new DateTime());
    }
}

function failedEmailExpire(Recovery $recovery): Recovery
{
    Db::update(Table::RECOVERIES, ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $recovery->id]);
    AbandonedCart::$plugin->getRecoveries()->sweep(new DateTime());

    return AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);
}

/**
 * A cart in the default sequence whose emails 1 and 2 went out and whose email 3 failed every try.
 */
function failedEmailLastFails(string $email): Recovery
{
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = failedEmailRecovery($email);

    failedEmailSendAll($recovery, 2);
    failedEmailRefusingMail(fn() => failedEmailSendAll($recovery, 3));

    expect(failedEmailStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_FAILED]);

    return $recovery;
}

it('says the last email failed rather than all emails sent', function() {
    $admin = failedEmailAdmin();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('last.fails@example.test', idleMinutes: 90);
    $recovery = failedEmailLastFails('last.fails@example.test');
    $page = failedEmailCartPage($admin, $recovery);

    expect($page)->toStartWith('Email 3 failed to send')
        ->and($page)->toContain('Choose Retry')
        ->and($page)->toContain('still counts as recovered')
        ->and($page)->not->toContain('All emails sent')
        ->and(failedEmailListDetail($admin, $recovery))->toBe('Email 3 failed to send');
});

it('ends a recovery whose email failed as the recovery period ending, not emails finished', function() {
    $admin = failedEmailAdmin();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('last.fails.ended@example.test', idleMinutes: 90);
    $recovery = failedEmailExpire(failedEmailLastFails('last.fails.ended@example.test'));

    expect($recovery->endReason)->toBe(Recovery::END_EXPIRED)
        ->and(failedEmailCartPage($admin, $recovery))->toStartWith('Not recovered: recovery period ended')
        ->and(failedEmailListDetail($admin, $recovery))->toBe('Recovery period ended');
});

it('says how many emails failed when none of them could be sent', function() {
    $admin = failedEmailAdmin();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('all.fail@example.test', idleMinutes: 90);

    failedEmailRefusingMail(function() {
        AbandonedCart::$plugin->getRecoveries()->run();
        failedEmailSendAll(failedEmailRecovery('all.fail@example.test'));
    });

    $recovery = failedEmailRecovery('all.fail@example.test');
    $page = failedEmailCartPage($admin, $recovery);

    expect(failedEmailStatuses($recovery))->toBe([Attempt::STATUS_FAILED, Attempt::STATUS_FAILED, Attempt::STATUS_FAILED])
        ->and($page)->toStartWith('3 emails failed to send')
        ->and($page)->not->toContain('All emails sent')
        ->and($page)->not->toContain('still counts as recovered')
        ->and(failedEmailListDetail($admin, $recovery))->toBe('3 emails failed to send');

    expect(failedEmailExpire($recovery)->endReason)->toBe(Recovery::END_EXPIRED);
});

it('still says all emails sent, then emails finished, once every email went out', function() {
    $admin = failedEmailAdmin();
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('all.sent@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = failedEmailRecovery('all.sent@example.test');

    failedEmailSendAll($recovery);
    $page = failedEmailCartPage($admin, $recovery);

    expect(failedEmailStatuses($recovery))->toBe([Attempt::STATUS_SENT, Attempt::STATUS_SENT, Attempt::STATUS_SENT])
        ->and($page)->toStartWith('All emails sent')
        ->and($page)->not->toContain('failed')
        ->and(failedEmailListDetail($admin, $recovery))->toBe('All emails sent');

    $recovery = failedEmailExpire($recovery);

    expect($recovery->endReason)->toBe(Recovery::END_FINISHED)
        ->and(failedEmailCartPage($admin, $recovery))->toStartWith('Not recovered: emails finished');
});

it('doesn’t say all emails sent for a cart whose sequence had no emails', function() {
    $admin = failedEmailAdmin();
    $emails = AbandonedCart::$plugin->getEmails();
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());

    foreach ($emails->getEmailsBySequenceId($sequence->id) as $email) {
        $emails->deleteEmail($email);
    }

    $this->createCart('no.emails@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $recovery = failedEmailRecovery('no.emails@example.test');

    expect(failedEmailStatuses($recovery))->toBe([])
        ->and($recovery->getIsActive())->toBeTrue()
        ->and(failedEmailCartPage($admin, $recovery))->toBe('No emails to send')
        ->and(failedEmailListDetail($admin, $recovery))->toBeNull();

    // An email added later only goes to carts that enter the sequence afterwards.
    expect($emails->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Added later'])))->toBeTrue();
    AbandonedCart::$plugin->getRecoveries()->run();

    expect(failedEmailStatuses($recovery))->toBe([])
        ->and(failedEmailCartPage($admin, $recovery))->toBe('No emails to send');

    $recovery = failedEmailExpire($recovery);

    expect($recovery->endReason)->toBe(Recovery::END_FINISHED)
        ->and(failedEmailCartPage($admin, $recovery))->toStartWith('Not recovered: emails finished');
});
