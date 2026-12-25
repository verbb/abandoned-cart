<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\services\Presets;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Renders the Overview's date range menu as a control panel request for `$path` would, then submits it the way a
 * browser submits a GET form: to the form's action (the page itself when there's none), with the URL's query string
 * replaced by the form's fields. Returns the page URL and the URL the browser goes to.
 */
function chooseOverviewRange(array $urlFormat, string $requestUrl, string $pathInfo, array $queryParams, int $days): array
{
    $app = Craft::$app;
    $generalConfig = $app->getConfig()->getGeneral();
    $settings = ['omitScriptNameInUrls' => $generalConfig->omitScriptNameInUrls, 'usePathInfo' => $generalConfig->usePathInfo, 'pathParam' => $generalConfig->pathParam];
    $originalRequest = $app->getRequest();
    $originalSite = $app->getSites()->getCurrentSite();
    $aliases = ['@web' => Craft::getRootAlias('@web'), '@webroot' => Craft::getRootAlias('@webroot')];
    $view = $app->getView();
    $templateMode = $view->getTemplateMode();

    try {
        foreach ($urlFormat as $name => $value) {
            $generalConfig->$name = $value;
        }

        $app->set('request', new Request([
            'hostInfo' => 'https://example.test',
            'baseUrl' => '',
            'scriptUrl' => '/index.php',
            'scriptFile' => $app->getPath()->getRuntimePath() . '/index.php',
            'url' => $requestUrl,
            'pathInfo' => $pathInfo,
            'queryParams' => $queryParams,
            'isCpRequest' => true,
        ]));

        $pageUrl = UrlHelper::cpUrl('abandoned-cart');
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $twig = $view->getTwig();
        $template = $twig->load('abandoned-cart/overview/index');

        // Only the menu's block is rendered, not the whole page and its layout, so set up the `forms` import
        // the page body would otherwise have made.
        $macros = new ReflectionProperty($template->unwrap(), 'macros');
        $macros->setValue($template->unwrap(), ['forms' => $twig->load('_includes/forms')->unwrap()->getMacroNamespace()] + $macros->getValue($template->unwrap()));

        $html = $template->renderBlock('actionButton', ['range' => 30, 'ranges' => [7, 30, 90]]);
    } finally {
        $view->setTemplateMode($templateMode);
        $app->set('request', $originalRequest);
        $app->getSites()->setCurrentSite($originalSite);

        foreach ($aliases as $alias => $value) {
            Craft::setAlias($alias, $value === false ? null : $value);
        }

        foreach ($settings as $name => $value) {
            $generalConfig->$name = $value;
        }
    }

    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $form = $dom->getElementsByTagName('form')->item(0);

    expect($form)->not->toBeNull()
        ->and(strtolower($form->getAttribute('method')))->toBe('get');

    $action = $form->getAttribute('action') ?: $pageUrl;
    $fields = [];

    foreach ((new DOMXPath($dom))->query('.//input[@name] | .//select[@name]', $form) as $field) {
        $name = $field->getAttribute('name');
        $fields[$name] = $field->nodeName === 'select' ? (string)$days : $field->getAttribute('value');
    }

    expect($fields)->toHaveKey('range');

    return [$pageUrl, strtok($action, '?#') . '?' . http_build_query($fields)];
}

/**
 * A URL split into its path and decoded query params, so the two can be compared whatever the encoding.
 */
function overviewUrlParts(string $url): array
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
    ksort($params);

    return [strtok($url, '?#'), $params];
}

/**
 * What the setup checklist says about timing on a new install, rendered as an admin sees it: its last step, then the
 * first line of How It Works. Craft's `_layouts/cp` chrome needs a web session, so it's swapped for a bare shell.
 */
function setupChecklistTiming(): array
{
    $app = Craft::$app;
    $admin = new User(['username' => 'overview-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($admin, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);

    try {
        $response = (new OverviewController('overview', AbandonedCart::$plugin))->actionIndex();

        expect($response->template)->toBe('abandoned-cart/overview/_setup');

        $view = $app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% endblock %}');
        $html = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    preg_match('#<pk-setup-step heading="Email your first abandoned cart">(.*?)</pk-setup-step>#s', $html, $step);
    preg_match('#<ol class="ac-howto">\s*<li>(.*?)</li>#s', $html, $howItWorks);

    return [trim($step[1] ?? ''), trim($howItWorks[1] ?? '')];
}

it('keeps the Overview when a period is chosen from the date range menu', function(array $urlFormat, string $requestUrl, string $pathInfo, array $queryParams) {
    [$pageUrl, $submittedUrl] = chooseOverviewRange($urlFormat, $requestUrl, $pathInfo, $queryParams, 7);

    // The Overview's own URL is in the format being tested.
    expect($pageUrl)->toEndWith($requestUrl)
        ->and(overviewUrlParts($submittedUrl))->toBe(overviewUrlParts($pageUrl . (str_contains($pageUrl, '?') ? '&' : '?') . 'range=7'));
})->with([
    // Craft's default: without URL rewriting, the route is in the `p` query param.
    'script name and path param' => [['omitScriptNameInUrls' => false, 'usePathInfo' => false, 'pathParam' => 'p'], '/index.php?p=admin/abandoned-cart', '', ['p' => 'admin/abandoned-cart']],
    'script name and path info' => [['omitScriptNameInUrls' => false, 'usePathInfo' => true, 'pathParam' => 'p'], '/index.php/admin/abandoned-cart', 'admin/abandoned-cart', []],
    'URL rewriting' => [['omitScriptNameInUrls' => true, 'usePathInfo' => false, 'pathParam' => 'p'], '/admin/abandoned-cart', 'admin/abandoned-cart', []],
]);

it('adds the first email’s own delay to the time the setup checklist gives for it', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $presets = AbandonedCart::$plugin->getPresets();
    $fallback = $sequences->getFallbackSequence();
    $howItWorks = 'A cart with an email address goes 1 hour without changes.';

    // Email 1 goes straight away on a new install, so it's due as soon as the cart is abandoned.
    expect(setupChecklistTiming())->toBe(['Once recovery is on, a cart with an email address that goes 1 hour without changes gets the first email.', $howItWorks]);

    $email = $fallback->getEmails()[0];
    $email->delayMinutes = 120;

    expect(AbandonedCart::$plugin->getEmails()->saveEmail($email))->toBeTrue()
        // A cart still counts as abandoned after an hour, so How It Works doesn't change.
        ->and(setupChecklistTiming())->toBe(['Once recovery is on, a cart with an email address that goes 3 hours without changes gets the first email.', $howItWorks]);

    $this->turnOn($fallback);

    expect(setupChecklistTiming())->toBe(['The first email goes out once a cart with an email address goes 3 hours without changes.', $howItWorks]);

    // The Single Reminder preset waits 3 hours without any editing, and goes above the default sequence.
    $this->turnOn($presets->createSequenceFromPreset($presets->getPresetByHandle(Presets::PRESET_SINGLE_REMINDER)));

    expect(setupChecklistTiming())->toBe(['The first email goes out once a cart with an email address goes 4 hours without changes.', $howItWorks]);
});
