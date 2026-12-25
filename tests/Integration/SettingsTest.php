<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SettingsController;
use verbb\abandonedcart\models\Settings;

use craft\elements\User;
use craft\events\PluginEvent;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\services\Plugins;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders General Settings as an admin. Tests run as a console request, which can't render the full control panel
 * layout, so the page renders inside a bare layout that only outputs its content.
 */
function renderGeneralSettingsPage(): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'settings-page-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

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
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');

        return $view->renderTemplate($template->template, ['parentLayout' => $layout, 'currentUser' => $user] + $template->variables);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Whether the form control with this name is disabled, so the browser doesn't post it.
 */
function generalSettingsControlDisabled(string $html, string $name): bool
{
    $pattern = '/<(?:input|select|textarea)\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*>/';

    expect(preg_match($pattern, $html, $control))->toBe(1);

    return (bool)preg_match('/\sdisabled(?=[\s>=\/])/', $control[0]);
}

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

it('saves General Settings while the config file sets maxEnrollmentsPerRun to an environment variable, and keeps the stored number', function() {
    $plugins = Craft::$app->getPlugins();
    $projectConfig = Craft::$app->getProjectConfig();
    $path = 'plugins.abandoned-cart.settings';
    $originalConfig = $projectConfig->get($path);
    $pluginInfo = new ReflectionProperty(craft\services\Plugins::class, '_storedPluginInfo');
    $originalInfo = $pluginInfo->getValue($plugins);
    // The upgrade from 4.x stores a number.
    $stored = ['maxEnrollmentsPerRun' => 40] + ($originalConfig ?? []);

    try {
        // Craft reads the stored settings as it loads the plugin, and applies the config file's values over them.
        $projectConfig->set($path, $stored);
        $pluginInfo->setValue($plugins, ['abandoned-cart' => ['settings' => $stored] + $originalInfo['abandoned-cart']] + $originalInfo);
        $_SERVER['ABANDONED_CART_TEST_MAX'] = '250';
        AbandonedCart::$plugin->setSettings(['maxEnrollmentsPerRun' => '$ABANDONED_CART_TEST_MAX'] + $stored);

        $response = postSettingsForm(['historyRetentionDays' => '210']);

        expect($response->getStatusCode())->toBe(200)
            ->and($projectConfig->get("$path.historyRetentionDays"))->toBe(210)
            ->and($projectConfig->get("$path.maxEnrollmentsPerRun"))->toBe(40);
    } finally {
        unset($_SERVER['ABANDONED_CART_TEST_MAX']);
        $pluginInfo->setValue($plugins, $originalInfo);

        // The transaction is rolled back, but the project config Craft holds in memory isn't.
        if ($originalConfig === null) {
            $projectConfig->remove($path);
        } else {
            $projectConfig->set($path, $originalConfig);
        }
    }
});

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

/**
 * Whether a General Settings field is disabled. JavaScript draws Return Page and Page Template, from input settings that
 * only include `disabled` when it's on.
 */
function generalSettingsFieldDisabled(string $html, string $js, string $setting): bool
{
    if (in_array($setting, ['returnUrl', 'customerPageTemplate'], true)) {
        expect(preg_match('/"name":"settings\[' . $setting . '\]"[^}]*/', $js, $input))->toBe(1);

        return str_contains($input[0], '"disabled":true');
    }

    if (str_ends_with($setting, 'Minutes')) {
        return generalSettingsControlDisabled($html, "settings[$setting][value]") && generalSettingsControlDisabled($html, "settings[$setting][unit]");
    }

    return generalSettingsControlDisabled($html, "settings[$setting]");
}

it('never stores a setting that the config file sets to null for this environment', function(array $nulls, ?string $refused) {
    $settings = AbandonedCart::$plugin->getSettings();
    $projectConfig = Craft::$app->getProjectConfig();
    $path = 'plugins.abandoned-cart.settings';
    $originalConfig = $projectConfig->get($path);
    $pluginInfo = new ReflectionProperty(craft\services\Plugins::class, '_storedPluginInfo');
    $originalInfo = $pluginInfo->getValue(Craft::$app->getPlugins());
    $configFile = Craft::$app->getPath()->getConfigPath() . '/abandoned-cart.php';
    $originalFile = file_exists($configFile) ? file_get_contents($configFile) : null;

    $writeConfigFile = static function(string $contents) use ($configFile): void {
        file_put_contents($configFile, $contents);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($configFile, true);
        }
    };

    // Every field on the page has a value that saving the null, or what it's converted to, would change.
    $stored = [
        'pluginName' => 'Carts',
        'abandonedAfterMinutes' => 45,
        'returnUrl' => 'stored/cart',
        'recoveryWindowMinutes' => 4320,
        'attributionWindowMinutes' => 1440,
        'contactLimitMinutes' => 2880,
        'consentFieldHandle' => 'marketingOptIn',
        'returningCustomersOnly' => true,
        'blockedDomains' => ['blocked.test'],
        'customerPageTemplate' => '_layouts/site',
        'deliveryPaused' => true,
        'historyRetentionDays' => 90,
    ];
    $nulls = array_fill_keys($nulls, null);

    try {
        // One file for every environment. What it sets for the live site isn't set here.
        $writeConfigFile("<?php\nreturn " . var_export([
            '*' => [],
            Craft::$app->getConfig()->env => $nulls,
            'production' => ['pluginName' => 'Live', 'historyRetentionDays' => 60],
        ], true) . ";\n");

        // Craft reads the stored settings as it loads the plugin, and applies the config file's values over them.
        $projectConfig->set($path, $stored);
        $pluginInfo->setValue(Craft::$app->getPlugins(), ['abandoned-cart' => ['settings' => $stored] + $originalInfo['abandoned-cart']] + $originalInfo);
        $settings->setAttributes(array_replace($stored, $nulls), false);

        // Everything a page without disabled fields posts, with each null as the page shows it.
        $response = postSettingsForm([
            'pluginName' => 'Recovery',
            'abandonedAfterMinutes' => ['value' => '30', 'unit' => 'minutes'],
            'returnUrl' => '',
            'recoveryWindowMinutes' => ['value' => '2', 'unit' => 'days'],
            'attributionWindowMinutes' => ['value' => '0', 'unit' => 'hours'],
            'contactLimitMinutes' => ['value' => '0', 'unit' => 'hours'],
            'consentFieldHandle' => '',
            'returningCustomersOnly' => '',
            'blockedDomains' => '',
            'customerPageTemplate' => '',
            'deliveryPaused' => '',
            'historyRetentionDays' => '210',
        ]);
        $saved = $projectConfig->get($path) ?? [];
        $saved = array_map(static fn(string $setting): mixed => $saved[$setting] ?? null, array_combine(array_keys($stored), array_keys($stored)));

        // Craft applies the file again on the next request.
        $settings->setAttributes($nulls, false);
        Craft::$app->getView()->startJsBuffer();
        $html = renderGeneralSettingsPage();
        $js = (string)Craft::$app->getView()->clearJsBuffer(false);

        if ($refused === null) {
            expect($response->getStatusCode())->toBe(200)
                ->and($saved)->toBe(array_replace($stored, ['pluginName' => 'Recovery', 'abandonedAfterMinutes' => 30, 'recoveryWindowMinutes' => 2880, 'historyRetentionDays' => 210]));
        } else {
            // The value the plugin is running with isn't valid, so nothing saves until the file is corrected. The error is
            // on the disabled field, beside the warning that names the file.
            expect($response->getStatusCode())->toBe(400)
                ->and(array_keys($response->data['errors']))->toBe([$refused])
                ->and($saved)->toBe($stored)
                ->and($html)->toContain('id="settings-' . $refused . '-errors"');
        }

        foreach (array_keys($stored) as $setting) {
            $isInFile = array_key_exists($setting, $nulls);

            expect([$setting, generalSettingsFieldDisabled($html, $js, $setting)])->toBe([$setting, $isInFile])
                ->and([$setting, str_contains($html, "This is being overridden by the <code>$setting</code> setting")])->toBe([$setting, $isInFile]);
        }
    } finally {
        if ($originalFile === null) {
            @unlink($configFile);
        } else {
            $writeConfigFile($originalFile);
        }

        $pluginInfo->setValue(Craft::$app->getPlugins(), $originalInfo);

        // The transaction is rolled back, but the project config Craft holds in memory isn't.
        if ($originalConfig === null) {
            $projectConfig->remove($path);
        } else {
            $projectConfig->set($path, $originalConfig);
        }
    }
})->with([
    'settings that can be blank, off or zero' => [
        ['returnUrl', 'attributionWindowMinutes', 'contactLimitMinutes', 'consentFieldHandle', 'returningCustomersOnly', 'blockedDomains', 'customerPageTemplate', 'deliveryPaused'],
        null,
    ],
    'Plugin Name, which is required' => [['pluginName'], 'pluginName'],
    'Abandoned After, which can’t be zero' => [['abandonedAfterMinutes'], 'abandonedAfterMinutes'],
    'Recovery Ends After, which can’t be zero' => [['recoveryWindowMinutes'], 'recoveryWindowMinutes'],
    'Keep History For, which has a minimum' => [['historyRetentionDays'], 'historyRetentionDays'],
]);

it('leaves settings from the config file out of General Settings, so saving the page doesn’t copy them into project config', function() {
    $plugin = AbandonedCart::$plugin;
    $projectConfig = Craft::$app->getProjectConfig();
    $path = 'plugins.abandoned-cart.settings';
    $configFile = Craft::$app->getPath()->getConfigPath() . '/abandoned-cart.php';
    $originalFile = file_exists($configFile) ? file_get_contents($configFile) : null;
    $originalConfig = $projectConfig->get($path);
    $stored = $originalConfig ?? [];

    // A development environment pauses sending and shortens Abandoned After to try emails without waiting.
    $override = ['deliveryPaused' => true, 'abandonedAfterMinutes' => 2];

    $writeConfigFile = static function(string $contents) use ($configFile): void {
        file_put_contents($configFile, $contents);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($configFile, true);
        }
    };

    try {
        $writeConfigFile("<?php\nreturn " . var_export($override, true) . ";\n");

        // Craft applies the file's values over the stored ones as it loads the plugin.
        $plugin->getSettings()->setAttributes($override, false);

        $html = renderGeneralSettingsPage();

        // Both overridden fields say why and are disabled, so the browser doesn't post them. Other fields still save.
        expect(substr_count($html, 'This is being overridden by the'))->toBe(2)
            ->and(generalSettingsControlDisabled($html, 'settings[deliveryPaused]'))->toBeTrue()
            ->and(generalSettingsControlDisabled($html, 'settings[abandonedAfterMinutes][value]'))->toBeTrue()
            ->and(generalSettingsControlDisabled($html, 'settings[abandonedAfterMinutes][unit]'))->toBeTrue()
            ->and(generalSettingsControlDisabled($html, 'settings[recoveryWindowMinutes][value]'))->toBeFalse()
            ->and(generalSettingsControlDisabled($html, 'settings[blockedDomains]'))->toBeFalse()
            ->and(generalSettingsControlDisabled($html, 'settings[pluginName]'))->toBeFalse();

        // A page opened before the file changed still posts both, alongside the change the admin made.
        $response = postSettingsForm([
            'abandonedAfterMinutes' => ['value' => '2', 'unit' => 'minutes'],
            'blockedDomains' => 'example.com',
            'deliveryPaused' => '1',
        ]);
        // Read from project config, as Craft keeps the stored plugin info it loaded at the start of the request.
        $saved = $projectConfig->get($path) ?? [];

        expect($response->getStatusCode())->toBe(200)
            ->and($saved['blockedDomains'] ?? null)->toBe(['example.com'])
            ->and($saved['deliveryPaused'] ?? null)->toBe($stored['deliveryPaused'] ?? null)
            ->and($saved['abandonedAfterMinutes'] ?? null)->toBe($stored['abandonedAfterMinutes'] ?? null);

        // Without the file, every field is editable again.
        $writeConfigFile("<?php\nreturn [];\n");
        $html = renderGeneralSettingsPage();

        expect($html)->not->toContain('This is being overridden by the')
            ->and(generalSettingsControlDisabled($html, 'settings[deliveryPaused]'))->toBeFalse()
            ->and(generalSettingsControlDisabled($html, 'settings[abandonedAfterMinutes][value]'))->toBeFalse();
    } finally {
        if ($originalFile === null) {
            @unlink($configFile);
        } else {
            $writeConfigFile($originalFile);
        }

        // The transaction is rolled back, but the project config Craft holds in memory isn't.
        if ($originalConfig === null) {
            $projectConfig->remove($path);
        } else {
            $projectConfig->set($path, $originalConfig);
        }
    }
});

it('stores only the stored and posted settings when Craft stores every setting, as versions before 5.8.22 do', function(array $stored, array $configFile, array $posted, array $expected) {
    $settings = AbandonedCart::$plugin->getSettings();
    $plugins = Craft::$app->getPlugins();
    $projectConfig = Craft::$app->getProjectConfig();
    $path = 'plugins.abandoned-cart.settings';
    $originalConfig = $projectConfig->get($path);
    $pluginInfo = new ReflectionProperty(Plugins::class, '_storedPluginInfo');
    $originalInfo = $pluginInfo->getValue($plugins);

    // What those versions store. It changes nothing on them.
    $storeEverySetting = static function(PluginEvent $event) use ($projectConfig, $path): void {
        $projectConfig->set($path, $event->plugin->getSettings()->toArray());
    };

    try {
        // Craft reads the stored settings as it loads the plugin, and applies the config file's values over them.
        $projectConfig->set($path, $stored);
        $pluginInfo->setValue($plugins, ['abandoned-cart' => ['settings' => $stored] + $originalInfo['abandoned-cart']] + $originalInfo);
        $settings->setAttributes(array_replace((new Settings())->getAttributes(), $stored, $configFile), false);
        $plugins->on(Plugins::EVENT_AFTER_SAVE_PLUGIN_SETTINGS, $storeEverySetting);

        $response = postSettingsForm($posted);

        expect($response->getStatusCode())->toBe(200)
            ->and($projectConfig->get($path))->toBe(ProjectConfigHelper::cleanupConfig($expected));
    } finally {
        $plugins->off(Plugins::EVENT_AFTER_SAVE_PLUGIN_SETTINGS, $storeEverySetting);
        $pluginInfo->setValue($plugins, $originalInfo);

        // The transaction is rolled back, but the project config Craft holds in memory isn't.
        if ($originalConfig === null) {
            $projectConfig->remove($path);
        } else {
            $projectConfig->set($path, $originalConfig);
        }
    }
})->with([
    // The last of these has no field on the page.
    'nothing stored yet' => [
        [],
        ['deliveryPaused' => true, 'abandonedAfterMinutes' => 2, 'maxEnrollmentsPerRun' => 7],
        ['blockedDomains' => 'example.com'],
        ['blockedDomains' => ['example.com']],
    ],
    // Project config leaves out an empty list, so Blocked Domains isn't stored however often the page is saved.
    'Blocked Domains empty in project config and set in the file' => [
        ['pluginName' => 'Carts', 'deliveryPaused' => false, 'abandonedAfterMinutes' => 45],
        ['blockedDomains' => ['example.com']],
        ['pluginName' => 'Recovery'],
        ['pluginName' => 'Recovery', 'deliveryPaused' => false, 'abandonedAfterMinutes' => 45],
    ],
    'Blocked Domains emptied, with a stored setting in the file' => [
        ['deliveryPaused' => false, 'blockedDomains' => ['example.com']],
        ['deliveryPaused' => true, 'abandonedAfterMinutes' => 2],
        ['blockedDomains' => ''],
        ['deliveryPaused' => false],
    ],
    // Nothing is posted when the file sets every field on the page. Every version of Craft then stores every setting.
    'nothing stored or posted' => [
        [],
        ['deliveryPaused' => true],
        [],
        [],
    ],
]);
