<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\EmailTemplatesController;
use verbb\abandonedcart\controllers\PresetsController;
use verbb\abandonedcart\models\Preset;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders an editor as an admin, with admin changes on or off. Tests run as a console request, which can't render the full
 * control panel layout, so the page renders inside a bare layout that follows the parts of Craft's own layout this
 * needs: `fullPageForm` wraps the page in the form that has the Save button, and `contentNotice` is shown above it.
 */
function renderSettingsEditor(callable $makeController, callable $render, bool $allowAdminChanges): string
{
    $app = Craft::$app;
    $general = $app->getConfig()->getGeneral();
    $user = new User(['username' => 'read-only-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalAllowAdminChanges = $general->allowAdminChanges;
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    $general->allowAdminChanges = $allowAdminChanges;
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        // The template's `{% requireAdmin %}` tag checks the current controller, which takes the request and
        // response in use when it's made.
        $app->controller = $makeController();
        $response = $render($app->controller);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $template = $response->getBehavior(TemplateResponseBehavior::NAME);
        $layout = $view->getTwig()->createTemplate('{% if fullPageForm ?? false %}<form id="main-form">{% endif %}<div class="content-notice">{{ contentNotice ?? \'\' }}</div>{% block content %}{% endblock %}');

        return $view->renderTemplate($template->template, ['parentLayout' => $layout, 'currentUser' => $user] + $template->variables);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
        $general->allowAdminChanges = $originalAllowAdminChanges;
    }
}

it('shows the Email Templates and Sequence Presets editors read-only, without a Save form, where admin changes are off', function() {
    $template = AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate();
    $preset = new Preset([
        'uid' => StringHelper::UUID(),
        'name' => 'Read Only Preset',
        'handle' => 'readOnlyPreset',
        'emails' => [['delayMinutes' => 60, 'subject' => 'Still thinking it over?']],
    ]);

    expect($template)->not->toBeNull();

    $render = fn(bool $allowAdminChanges) => [
        'email template' => renderSettingsEditor(fn() => new EmailTemplatesController('email-templates', AbandonedCart::$plugin), fn(EmailTemplatesController $controller) => $controller->actionEdit($template->id), $allowAdminChanges),
        'preset' => renderSettingsEditor(fn() => new PresetsController('presets', AbandonedCart::$plugin), fn(PresetsController $controller) => $controller->actionEdit(null, $preset), $allowAdminChanges),
    ];
    $pages = $render(false);

    foreach ($pages as $html) {
        // Craft shows the Save button and the save shortcut only for a full-page form, so neither editor should be
        // one, nor carry a save action. Both show Craft's read-only notice instead, as General Settings does.
        expect($html)->not->toContain('id="main-form"')
            ->and($html)->not->toContain('name="action"')
            ->and($html)->toContain('Changes to these settings aren’t permitted in this environment.')
            ->and(preg_match('/<input[^>]*\bid="name"[^>]*>/', $html, $name))->toBe(1)
            ->and($name[0])->toContain('disabled');
    }

    expect($pages['email template'])->toContain($template->name)
        ->and($pages['preset'])->toContain('Read Only Preset')
        ->and($pages['preset'])->toContain('Still thinking it over?')
        // The page's script only looks for the add and remove buttons in an editor it can edit.
        ->and($pages['preset'])->not->toContain('data-ac-preset-emails');

    // Where admin changes are allowed, both editors still save as before.
    $editable = $render(true);
    expect($editable['preset'])->toContain('data-ac-preset-emails');

    foreach ($editable as $html) {
        expect($html)->toContain('id="main-form"')
            ->and($html)->toContain('name="action"')
            ->and($html)->not->toContain('Changes to these settings aren’t permitted in this environment.');
    }
});
