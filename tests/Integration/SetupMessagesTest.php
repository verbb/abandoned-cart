<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SequencesController;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * What a new install's screens say about the default sequence, rendered as an admin sees them: the setup checklist's
 * Review your emails step, without its button, and the alert above the Sequences list. Craft's `_layouts/cp` chrome
 * needs a web session, so it's swapped for a bare shell.
 */
function setupMessages(): array
{
    $app = Craft::$app;
    $admin = new User(['username' => 'setup-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($admin, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->getUser()->setIdentity($admin);
    $pages = [];

    try {
        foreach (['overview' => OverviewController::class, 'sequences' => SequencesController::class] as $id => $class) {
            $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
            $app->set('response', new Response());

            $response = (new $class($id, AbandonedCart::$plugin))->actionIndex();
            $view = $app->getView();
            $variables = $response->variables + ['currentUser' => $admin];
            $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% endblock %}');
            $pages[$id] = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);
        }
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    preg_match('#<pk-setup-step heading="Review your emails"[^>]*>(.*?)<a slot="action"#s', $pages['overview'], $step);
    preg_match('#<pk-alert[^>]* heading="Your default sequence is ready">(.*?)</pk-alert>#s', $pages['sequences'], $alert);

    return [trim($step[1] ?? ''), trim($alert[1] ?? '')];
}

it('only says what’s true of the default sequence on a new install, whatever its emails', function() {
    // Loaded under the console request, as rendering the page swaps in a web request.
    Craft::$app->getFormatter();

    $emails = AbandonedCart::$plugin->getEmails();
    $alert = 'Check its emails and turn it on when you’re ready. Add more sequences later if some carts need different emails.';
    [, $second, $third] = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails();

    expect(setupMessages())->toBe(['Your default sequence has 3 emails.', $alert])
        ->and($emails->deleteEmail($third))->toBeTrue()
        ->and(setupMessages())->toBe(['Your default sequence has 2 emails.', $alert])
        ->and($emails->deleteEmail($second))->toBeTrue()
        ->and(setupMessages())->toBe(['Your default sequence has 1 email.', $alert]);
});
