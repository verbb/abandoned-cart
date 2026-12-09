<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SettingsController;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders General Settings as an admin and returns the value the browser would submit for the Consent Field select:
 * the selected option, or the first option when none is selected.
 */
function submittedConsentField(): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'consent-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        // The template's `{% requireAdmin %}` tag checks the current controller.
        $app->controller = new SettingsController('settings', AbandonedCart::$plugin);
        $response = $app->controller->actionIndex();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $template = $response->getBehavior(TemplateResponseBehavior::NAME);
        // Tests run as a console request, which can't render the full control panel layout, so the page renders
        // inside a bare layout that only outputs its content. Twig's `currentUser` global is fixed once the
        // environment is first used, which may be by an earlier test with nobody signed in.
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');
        $html = $view->renderTemplate($template->template, ['parentLayout' => $layout, 'currentUser' => $user] + $template->variables);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    expect(preg_match('/<select[^>]*id="settings-consentFieldHandle"[^>]*>(.*?)<\/select>/s', $html, $select))->toBe(1);
    preg_match_all('/<option value="([^"]*)"([^>]*)>/', $select[1], $options, PREG_SET_ORDER);

    foreach ($options as $option) {
        if (str_contains($option[2], 'selected')) {
            return html_entity_decode($option[1]);
        }
    }

    return html_entity_decode($options[0][1] ?? '');
}

it('keeps a consent field that no longer exists selected, so saving General Settings doesn’t turn consent off', function() {
    $handle = 'goneConsent' . StringHelper::randomString(6);
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $handle;

    expect(Craft::$app->getFields()->getFieldByHandle($handle))->toBeNull()
        ->and(submittedConsentField())->toBe($handle);

    // A field that exists is still chosen the usual way, and None stays available.
    $field = new craft\fields\Lightswitch(['name' => 'Cart Consent', 'handle' => 'cartConsent' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    AbandonedCart::$plugin->getSettings()->consentFieldHandle = $field->handle;

    expect(submittedConsentField())->toBe($field->handle);

    AbandonedCart::$plugin->getSettings()->consentFieldHandle = null;

    expect(submittedConsentField())->toBe('');
});
