<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\controllers\CustomersController;
use verbb\abandonedcart\controllers\EmailsController;
use verbb\abandonedcart\controllers\EmailTemplatesController;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\events\EmailEvent;
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\services\Customers;
use verbb\abandonedcart\services\Emails;
use verbb\abandonedcart\services\EmailTemplates;
use verbb\abandonedcart\services\Sequences;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

use yii\mutex\Mutex;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The console test app has no session, so the controllers under test keep their fail flash here instead.
 * Everything else, including the action's return type, is the real controller's.
 */
trait RecordsFailFlash
{
    public ?string $failFlash = null;

    public function setFailFlash(?string $default = null, array $settings = []): void
    {
        $this->failFlash = $default;
    }
}

/**
 * Posts a control panel form the way a browser does: no JSON Accept header, so `asFailure()` sets the flash and
 * returns null for Craft to show the page again.
 */
function postPlainCpForm(callable $makeController, string $action, array $body): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'cp-form-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $controller = $makeController();
        $result = $controller->$action();

        return [$result, $controller->failFlash];
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function cartsController(): CartsController
{
    return new class('carts', AbandonedCart::$plugin) extends CartsController {
        use RecordsFailFlash;
    };
}

it('shows the cart page with a notice when Send Now or Retry can’t send', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('paused.send@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('paused.send@example.test')->id)[0];
    $first = $recovery->getAttempts()[0];
    Db::update(verbb\abandonedcart\db\Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED], ['id' => $first->id], [], false);
    AbandonedCart::$plugin->getSettings()->deliveryPaused = true;

    expect(postPlainCpForm(cartsController(...), 'actionSendNow', ['recoveryId' => $recovery->id]))
        ->toBe([null, 'There’s no email waiting to send, or sending is paused.'])
        ->and(postPlainCpForm(cartsController(...), 'actionRetry', ['recoveryId' => $recovery->id, 'attemptId' => $first->id]))
        ->toBe([null, 'That email can’t be retried, or sending is paused.']);
});

it('shows the customer page with a notice when a handler stops the delete', function() {
    $customers = AbandonedCart::$plugin->getCustomers();
    $customer = $customers->getOrCreateCustomer('kept.customer@example.test');
    $cancel = fn(CustomerEvent $event) => $event->isValid = false;
    $customers->on(Customers::EVENT_BEFORE_DELETE_CUSTOMER, $cancel);

    try {
        $result = postPlainCpForm(fn() => new class('customers', AbandonedCart::$plugin) extends CustomersController {
            use RecordsFailFlash;
        }, 'actionDelete', ['id' => $customer->id]);
    } finally {
        $customers->off(Customers::EVENT_BEFORE_DELETE_CUSTOMER, $cancel);
    }

    expect($result)->toBe([null, 'Couldn’t delete customer.'])
        ->and($customers->getCustomerById($customer->id))->not->toBeNull();
});

it('shows the sequence pages with a notice when a sequence can’t be created or deleted', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $makeController = fn() => new class('sequences', AbandonedCart::$plugin) extends SequencesController {
        use RecordsFailFlash;
    };
    $cancel = fn(SequenceEvent $event) => $event->isValid = false;
    $sequences->on(Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $cancel);

    try {
        [$created, $createFlash] = postPlainCpForm($makeController, 'actionCreate', []);
    } finally {
        $sequences->off(Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $cancel);
    }

    expect($created)->toBeNull()
        ->and($createFlash)->toStartWith('Couldn’t create the sequence:')
        ->and(postPlainCpForm($makeController, 'actionDelete', ['id' => $sequences->getFallbackSequence()->id]))
        ->toBe([null, 'The default sequence can’t be deleted. Turn it off instead.']);
});

it('shows the page with a notice when the default email template, Send Tests or Run Now fail', function() {
    $template = AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate();

    expect($template)->not->toBeNull()
        ->and(postPlainCpForm(fn() => new class('email-templates', AbandonedCart::$plugin) extends EmailTemplatesController {
            use RecordsFailFlash;
        }, 'actionDelete', ['id' => $template->id]))
        ->toBe([null, 'Make another template the default first.'])
        ->and(postPlainCpForm(fn() => new class('overview', AbandonedCart::$plugin) extends OverviewController {
            use RecordsFailFlash;
        }, 'actionSendTests', ['to' => 'not-an-address']))
        ->toBe([null, 'Enter a valid email address to send the tests to.']);

    // Another run holds the lock.
    $app = Craft::$app;
    $originalMutex = $app->get('mutex');
    $app->set('mutex', new class() extends Mutex {
        protected function acquireLock($name, $timeout = 0): bool
        {
            return false;
        }

        protected function releaseLock($name): bool
        {
            return true;
        }
    });

    try {
        $run = postPlainCpForm(fn() => new class('system-status', AbandonedCart::$plugin) extends SystemStatusController {
            use RecordsFailFlash;
        }, 'actionRun', []);
    } finally {
        $app->set('mutex', $originalMutex);
    }

    expect($run)->toBe([null, 'Another run is already in progress.']);
});

it('says Run Now was skipped while Commerce is disabled', function() {
    $commerce = craft\commerce\Plugin::getInstance();

    try {
        // Craft still autoloads Commerce's classes while it's disabled, but its plugin instance isn't loaded. It's
        // unloaded once the form's user is saved, as Commerce listens for user saves.
        $run = postPlainCpForm(function() {
            craft\commerce\Plugin::setInstance(null);

            return new class('system-status', AbandonedCart::$plugin) extends SystemStatusController {
                use RecordsFailFlash;
            };
        }, 'actionRun', []);
    } finally {
        craft\commerce\Plugin::setInstance($commerce);
    }

    expect($run)->toBe([null, 'Commerce isn’t enabled, so the run was skipped.']);
});

it('says an email wasn’t deleted, and a template isn’t the new default, when a handler stops the change', function() {
    $emails = AbandonedCart::$plugin->getEmails();
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $email = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails()[0];
    $default = $templates->getDefaultTemplate();
    $other = new EmailTemplate(['name' => 'Second Template', 'handle' => 'secondTemplate']);
    expect($templates->saveTemplate($other))->toBeTrue();

    $stopDelete = function(EmailEvent $event) {
        $event->isValid = false;
    };
    $stopSave = function(EmailTemplateEvent $event) {
        $event->isValid = false;
    };
    $emails->on(Emails::EVENT_BEFORE_DELETE_EMAIL, $stopDelete);
    $templates->on(EmailTemplates::EVENT_BEFORE_SAVE_EMAIL_TEMPLATE, $stopSave);

    try {
        $delete = postPlainCpForm(fn() => new class('emails', AbandonedCart::$plugin) extends EmailsController {
            use RecordsFailFlash;
        }, 'actionDelete', ['id' => $email->id]);
        $makeDefault = postPlainCpForm(fn() => new class('email-templates', AbandonedCart::$plugin) extends EmailTemplatesController {
            use RecordsFailFlash;
        }, 'actionMakeDefault', ['id' => $other->id]);
    } finally {
        $emails->off(Emails::EVENT_BEFORE_DELETE_EMAIL, $stopDelete);
        $templates->off(EmailTemplates::EVENT_BEFORE_SAVE_EMAIL_TEMPLATE, $stopSave);
    }

    expect($delete)->toBe([null, 'Couldn’t delete email.'])
        ->and($emails->getEmailById($email->id))->not->toBeNull()
        ->and($makeDefault)->toBe([null, 'Couldn’t save email template.'])
        ->and($templates->getDefaultTemplate()->id)->toBe($default->id);
});
