<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SettingsController;
use verbb\abandonedcart\models\Settings;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Posts the General Settings form as an admin.
 */
function postSettingsForm(array $settings): Response
{
    $app = Craft::$app;
    $user = new User(['username' => 'settings-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams(['settings' => $settings]);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return (new SettingsController('settings', AbandonedCart::$plugin))->actionSave();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('refuses a blank or zero recovery period, which would stop every cart being emailed', function() {
    $stored = Craft::$app->getPlugins()->getStoredPluginInfo('abandoned-cart')['settings']['recoveryWindowMinutes'] ?? null;

    foreach (['', '0'] as $value) {
        $response = postSettingsForm(['recoveryWindowMinutes' => ['value' => $value, 'unit' => 'days']]);

        expect($response->getStatusCode())->toBe(400)
            ->and($response->data['errors']['recoveryWindowMinutes'] ?? [])->not->toBeEmpty()
            ->and(Craft::$app->getPlugins()->getStoredPluginInfo('abandoned-cart')['settings']['recoveryWindowMinutes'] ?? null)->toBe($stored);
    }

    expect((new Settings(['recoveryWindowMinutes' => 1]))->validate(['recoveryWindowMinutes']))->toBeTrue();
});
