<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\EmailTemplatesController;
use verbb\abandonedcart\controllers\PresetsController;

use craft\base\ModelInterface;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

use yii\base\Model;
use yii\web\Response as YiiResponse;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Keeps the model that couldn't be saved, which Craft passes on to `actionEdit()`. The console test app has no session
 * for the notice that goes with it.
 */
trait KeepsFailedModel
{
    public ?Model $failed = null;

    public function asModelFailure(Model|ModelInterface $model, ?string $message = null, ?string $modelName = null, array $data = [], array $routeParams = []): ?YiiResponse
    {
        $this->failed = $model;

        return null;
    }
}

/**
 * Posts an editor's form as an admin with fields that can't be saved, and returns the page that comes back. Craft's
 * control panel layout needs a web session, so a bare one stands in for it, which reads `title` the way Craft's does.
 */
function editorAfterFailedSave(callable $makeController, array $fields): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'blank-name-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($fields);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        // The template's `{% requireAdmin %}` tag checks the current controller.
        $app->controller = $makeController();

        expect($app->controller->actionSave())->toBeNull()
            ->and($app->controller->failed)->not->toBeNull();

        $page = $app->controller->actionEdit(null, $app->controller->failed)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $layout = $view->getTwig()->createTemplate('<title>{{ title|striptags }}</title>{% block content %}{% endblock %}');

        return $view->renderTemplate($page->template, ['parentLayout' => $layout, 'currentUser' => $user] + $page->variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('shows the form again with its message when a saved email template or preset is given a blank name', function(callable $makeController, callable $fields) {
    // Twig only stops at a variable that isn't set while Dev Mode is on.
    expect(App::devMode())->toBeTrue();

    $named = editorAfterFailedSave($makeController, ['name' => 'Winter', 'handle' => 'not a handle'] + $fields());
    $blank = editorAfterFailedSave($makeController, ['name' => '', 'handle' => 'typedHandle'] + $fields());

    expect($named)->toContain('<title>Winter</title>')
        ->and($blank)->toContain('<title></title>')
        ->and($blank)->toContain('Name cannot be blank.')
        ->and($blank)->toContain('value="typedHandle"');
})->with([
    'Email Template editor' => [
        fn() => new class('email-templates', AbandonedCart::$plugin) extends EmailTemplatesController {
            use KeepsFailedModel;
        },
        fn(): array => ['templateId' => AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate()->id],
    ],
    'Sequence Preset editor' => [
        fn() => new class('presets', AbandonedCart::$plugin) extends PresetsController {
            use KeepsFailedModel;
        },
        fn(): array => ['uid' => AbandonedCart::$plugin->getPresets()->getSettingsPresets()[0]->uid, 'emails' => [['subject' => 'Still thinking it over?']]],
    ],
]);
