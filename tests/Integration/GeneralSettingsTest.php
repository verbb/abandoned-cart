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
 * Renders General Settings as an admin and returns the Consent Field select's options as [value, attributes, label].
 */
function consentFieldOptions(): array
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
    preg_match_all('/<option value="([^"]*)"([^>]*)>(.*?)<\/option>/s', $select[1], $options, PREG_SET_ORDER);

    return array_map(static fn(array $option): array => [html_entity_decode($option[1]), $option[2], html_entity_decode(trim($option[3]))], $options);
}

/**
 * The value the browser would submit for the Consent Field select: the selected option, or the first option when none
 * is selected.
 */
function submittedConsentField(): string
{
    $options = consentFieldOptions();

    foreach ($options as $option) {
        if (str_contains($option[1], 'selected')) {
            return $option[0];
        }
    }

    return $options[0][0] ?? '';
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

it('names a consent handle that a field layout gives its field, rather than marking it not found', function() {
    $fields = Craft::$app->getFields();
    $this->forgetFieldLayouts();

    try {
        $field = new craft\fields\Lightswitch(['name' => 'Marketing Opt-in', 'handle' => 'marketingOptIn' . StringHelper::randomString(6)]);
        expect($fields->saveField($field))->toBeTrue();

        $override = 'cartReminderConsent' . StringHelper::randomString(6);
        $layout = $fields->getLayoutByType(craft\commerce\elements\Order::class);
        $element = new craft\fieldlayoutelements\CustomField($field, ['uid' => StringHelper::UUID(), 'handle' => $override]);
        $layout->setTabs(array_merge($layout->getTabs(), [new craft\models\FieldLayoutTab(['name' => 'Consent', 'layout' => $layout, 'elements' => [$element]])]));
        expect($fields->saveLayout($layout, false))->toBeTrue();

        AbandonedCart::$plugin->getSettings()->consentFieldHandle = $override;
        $selected = array_values(array_filter(consentFieldOptions(), static fn(array $option): bool => str_contains($option[1], 'selected')));

        expect($selected)->toHaveCount(1)
            ->and($selected[0][0])->toBe($override)
            ->and($selected[0][2])->toBe("Marketing Opt-in ($override)");
    } finally {
        $this->forgetFieldLayouts();
    }
});
