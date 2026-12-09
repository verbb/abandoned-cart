<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\models\Sequence;

use craft\elements\User;
use craft\helpers\App;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders a sequence's page as an admin. Craft's control panel chrome needs a session, which the console test app
 * doesn't have, so only the page's own blocks are rendered.
 */
function renderSequenceDetails(Sequence $sequence): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'sequence-page-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->setHostInfo('https://shop.test');
    $request->setBaseUrl('');
    $request->setScriptUrl('/index.php');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalView = $app->get('view');

    // Made before the request becomes a control panel one, which would look up the user's preferred locale in a session.
    $app->getFormattingLocale();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);
    // A new view, so its Twig globals such as `currentUser` come from this request.
    $app->set('view', App::viewConfig());

    try {
        $page = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}{% block details %}{% endblock %}');

        return $view->renderTemplate($page->template, ['parentLayout' => $layout] + $page->variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->set('view', $originalView);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('keeps the handle a sequence was created with and shows it on the sequence page', function() {
    $sequences = AbandonedCart::$plugin->getSequences();

    // Created as the New Sequence dialog's Blank Sequence does it, then renamed.
    $sequence = new Sequence(['name' => Craft::t('abandoned-cart', 'New Sequence')]);

    expect($sequences->saveSequence($sequence))->toBeTrue();

    $sequence->name = 'VIP Carts';
    $sequence->audienceType = Sequence::AUDIENCE_CUSTOM;

    expect($sequences->saveSequence($sequence))->toBeTrue();

    $renamed = $sequences->getSequenceById($sequence->id);

    expect($renamed->name)->toBe('VIP Carts')
        ->and($renamed->handle)->toBe('newSequence')
        ->and(renderSequenceDetails($renamed))->toMatch('/<h5 class="heading">Handle<\/h5>\s*<div class="value"><code>newSequence<\/code><\/div>/');
});
