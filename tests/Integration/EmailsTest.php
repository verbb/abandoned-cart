<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\EmailsController;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Sequence;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use craft\web\TemplateResponseBehavior;

use yii\web\NotFoundHttpException;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function sequenceWithEmails(array $subjects): Sequence
{
    $sequence = new Sequence(['name' => 'Test Sequence']);
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);

    foreach ($subjects as $subject) {
        AbandonedCart::$plugin->getEmails()->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => $subject, 'delayMinutes' => 60]));
    }

    return $sequence;
}

function subjects(Sequence $sequence): array
{
    return array_map(fn(Email $email) => $email->position . ':' . $email->subject, $sequence->getEmails());
}

it('adds emails to the end, and between emails by moving the later ones down', function() {
    $sequence = sequenceWithEmails(['First', 'Second']);
    $between = new Email(['sequenceId' => $sequence->id, 'subject' => 'Between', 'position' => 2]);

    expect(AbandonedCart::$plugin->getEmails()->saveEmail($between))->toBeTrue()
        ->and(subjects($sequence))->toBe(['1:First', '2:Between', '3:Second']);
});

it('allows up to five emails', function() {
    $sequence = sequenceWithEmails(['One', 'Two', 'Three', 'Four', 'Five']);
    $sixth = new Email(['sequenceId' => $sequence->id, 'subject' => 'Six']);

    expect(AbandonedCart::$plugin->getEmails()->saveEmail($sixth))->toBeFalse()
        ->and($sixth->getErrors('position'))->not->toBeEmpty()
        ->and($sequence->getEmails())->toHaveCount(5);
});

it('closes the gap when an email is deleted', function() {
    $sequence = sequenceWithEmails(['First', 'Second', 'Third']);
    $second = $sequence->getEmails()[1];

    expect(AbandonedCart::$plugin->getEmails()->deleteEmail($second))->toBeTrue()
        ->and(subjects($sequence))->toBe(['1:First', '2:Third']);
});

it('keeps an email in place when it is edited', function() {
    $sequence = sequenceWithEmails(['First', 'Second']);
    $first = $sequence->getEmails()[0];
    $first->subject = 'Edited';
    $first->position = 2;

    AbandonedCart::$plugin->getEmails()->saveEmail($first);

    expect(subjects($sequence))->toBe(['1:Edited', '2:Second']);
});

it('requires a subject and an existing sequence', function() {
    $missingSubject = new Email(['sequenceId' => AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id]);
    $missingSequence = new Email(['sequenceId' => 999999, 'subject' => 'Orphan']);

    expect(AbandonedCart::$plugin->getEmails()->saveEmail($missingSubject))->toBeFalse()
        ->and($missingSubject->getErrors('subject'))->not->toBeEmpty()
        ->and(AbandonedCart::$plugin->getEmails()->saveEmail($missingSequence))->toBeFalse()
        ->and($missingSequence->getErrors('sequenceId'))->not->toBeEmpty();
});

it('moves the sequence’s Last Changed when its emails are saved, added or deleted', function() {
    $sequence = sequenceWithEmails(['First', 'Second', 'Third']);
    $emails = AbandonedCart::$plugin->getEmails();

    // Backdates the sequence row a day, then returns how many seconds ago it was last updated after `$change` runs.
    $secondsSinceUpdate = function(callable $change) use ($sequence): int {
        Db::update(Table::SEQUENCES, ['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $sequence->id], [], false);
        $change();
        $dateUpdated = (new Query())->select(['dateUpdated'])->from([Table::SEQUENCES])->where(['id' => $sequence->id])->scalar();

        return time() - DateTimeHelper::toDateTime($dateUpdated)->getTimestamp();
    };

    $edited = $secondsSinceUpdate(function() use ($sequence, $emails) {
        $second = $sequence->getEmails()[1];
        $second->subject = 'Edited';
        $second->delayMinutes = 2880;

        expect($emails->saveEmail($second))->toBeTrue();
    });

    $added = $secondsSinceUpdate(function() use ($sequence, $emails) {
        expect($emails->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Added', 'position' => 3])))->toBeTrue();
    });

    $deleted = $secondsSinceUpdate(function() use ($sequence, $emails) {
        expect($emails->deleteEmail($sequence->getEmails()[3]))->toBeTrue();
    });

    // Saving an email without changing it, or a save that's turned away, leaves Last Changed alone.
    $unchanged = $secondsSinceUpdate(function() use ($sequence, $emails) {
        expect($emails->saveEmail($sequence->getEmails()[0]))->toBeTrue();
    });

    $rejected = $secondsSinceUpdate(function() use ($sequence, $emails) {
        $first = $sequence->getEmails()[0];
        $first->subject = '';

        expect($emails->saveEmail($first))->toBeFalse();
    });

    expect($edited)->toBeLessThan(60)
        ->and($added)->toBeLessThan(60)
        ->and($deleted)->toBeLessThan(60)
        ->and($unchanged)->toBeGreaterThan(86000)
        ->and($rejected)->toBeGreaterThan(86000);
});

/**
 * Runs a control panel request to the sequence editor or its email panel as an admin, with JSON accepted.
 */
function asSequenceEditor(callable $callback, array $body = []): mixed
{
    $app = Craft::$app;
    $user = new User(['username' => 'emails-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return $callback($user);
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('says why the email panel couldn’t save an email', function() {
    $sequence = sequenceWithEmails(['One', 'Two', 'Three', 'Four', 'Five']);
    $save = fn(array $body) => asSequenceEditor(fn() => (new EmailsController('emails', AbandonedCart::$plugin))->actionSave(), $body);

    $between = $save(['sequenceId' => $sequence->id, 'position' => 3, 'subject' => 'Between', 'message' => 'Still thinking it over?']);
    $blank = $save(['id' => $sequence->getEmails()[0]->id, 'subject' => '']);

    expect($between->getStatusCode())->toBe(400)
        ->and($between->data['message'])->toContain('A sequence can have up to 5 emails.')
        ->and($between->data['errors'])->toHaveKey('position')
        ->and($sequence->getEmails())->toHaveCount(5)
        ->and($blank->getStatusCode())->toBe(400)
        ->and($blank->data['message'])->toContain('Subject cannot be blank.');
});

it('only offers to add emails between others while a sequence has room', function() {
    $render = function(Sequence $sequence): string {
        return asSequenceEditor(function(User $user) use ($sequence) {
            $response = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id);
            $template = $response->getBehavior(TemplateResponseBehavior::NAME);
            $view = Craft::$app->getView();
            $templateMode = $view->getTemplateMode();
            $view->setTemplateMode(View::TEMPLATE_MODE_CP);

            // The control panel layout needs a session, which console tests don't have, so the plugin layout's
            // `parentLayout` hook swaps it for one that only outputs the page's main block.
            try {
                return $view->renderTemplate($template->template, array_merge($template->variables, [
                    'currentUser' => $user,
                    'parentLayout' => $view->getTwig()->createTemplate('{% block main %}{% endblock %}'),
                ]));
            } finally {
                $view->setTemplateMode($templateMode);
            }
        });
    };
    $addButtons = function(string $html): array {
        preg_match_all('/<button[^>]*data-ac-add-email="\d+"[^>]*>/', $html, $matches);

        return array_map(fn(string $button) => str_contains($button, ' disabled'), $matches[0]);
    };

    $four = $addButtons($render(sequenceWithEmails(['One', 'Two', 'Three', 'Four'])));
    $five = $addButtons($render(sequenceWithEmails(['One', 'Two', 'Three', 'Four', 'Five'])));

    // Three between buttons and the end button, then four between buttons and the end button.
    expect($four)->toBe([false, false, false, false])
        ->and($five)->toBe([true, true, true, true, true]);
});

it('previews and tests an email with any cart the picker offers, and no other order', function() {
    $email = sequenceWithEmails(['{email}'])->getEmails()[0];
    $controller = fn() => new EmailsController('emails', AbandonedCart::$plugin);
    $preview = fn(?int $orderId) => asSequenceEditor(fn() => $controller()->actionPreview(), ['id' => $email->id, 'orderId' => $orderId]);
    $sendTest = fn(?int $orderId) => asSequenceEditor(fn() => $controller()->actionSendTest(), ['id' => $email->id, 'orderId' => $orderId, 'to' => 'staff@example.test']);

    $cart = $this->createCart('browsing@example.test');
    $completed = $this->completeOrder($this->createCart('bought@example.test'));
    $empty = $this->createCart('empty@example.test');
    $empty->setLineItems([]);

    expect(Craft::$app->getElements()->saveElement($empty, false))->toBeTrue()
        ->and($preview($cart->id)->data['subject'])->toBe('browsing@example.test')
        ->and($preview(null)->data['subject'])->not->toBe('browsing@example.test')
        ->and($sendTest($cart->id)->getStatusCode())->toBe(200);

    $sent = $this->sentMailCount();

    foreach ([$completed->id, $empty->id, 999999999] as $orderId) {
        expect(fn() => $preview($orderId))->toThrow(NotFoundHttpException::class, 'Cart not found')
            ->and(fn() => $sendTest($orderId))->toThrow(NotFoundHttpException::class, 'Cart not found');
    }

    expect($this->sentMailCount())->toBe($sent);
});
