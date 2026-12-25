<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;

use craft\helpers\App;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Opens an invalid recovery link as a web request, with `$source` saved as the site layout set for Page Template.
 */
function customerPageInLayout(string $source, string $extension = 'twig'): craft\web\Response
{
    $app = Craft::$app;
    $name = '_customer-pages-test/layout-' . bin2hex(random_bytes(4));
    $path = $app->getPath()->getSiteTemplatesPath() . '/' . $name . '.' . $extension;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];

    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, $source);
    AbandonedCart::$plugin->getSettings()->customerPageTemplate = $name;

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/abandoned-cart/recover/test',
    ]));
    $app->set('response', new craft\web\Response());

    try {
        return (new RecoveryController('recovery', AbandonedCart::$plugin))->actionRestore('test');
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }

        @unlink($path);
    }
}

it('outputs the CSS, JS and head tags the Page Template registers, as on the site’s own pages', function(string $head, string $beginBody, string $endBody) {
    $response = customerPageInLayout(<<<TWIG
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Layout Store</title>
    {% css %}.layout-registered-css { color: red; }{% endcss %}
    {% do view.registerCssFile('/layout-registered.css') %}
    {% do view.registerMetaTag({ name: 'layout-registered-meta', content: 'yes' }) %}
    $head
</head>
<body>
    $beginBody
    <header>Layout header</header>
    <main>{% block content %}{% endblock %}</main>
    {% js %}window.layoutRegisteredJs = true;{% endjs %}
    $endBody
</body>
</html>
TWIG);

    $html = (string)$response->data;
    $headHtml = strstr($html, '</head>', true);

    expect($response->getStatusCode())->toBe(404)
        ->and($html)->toContain('<header>Layout header</header>')
        ->and($html)->toContain('data-page="notFound"')
        ->and($headHtml)->toContain('.layout-registered-css { color: red; }')
        ->and($headHtml)->toContain('/layout-registered.css')
        ->and($headHtml)->toContain('name="layout-registered-meta"')
        ->and($html)->toContain('window.layoutRegisteredJs = true;')
        ->and($html)->not->toContain('YII-BLOCK');
})->with([
    'a layout like the docs’ example' => ['', '', ''],
    'a layout that calls head(), beginBody() and endBody()' => ['{{ head() }}', '{{ beginBody() }}', '{{ endBody() }}'],
]);

it('shows customer pages in the Page Template on a site that leaves out .twig', function() {
    $app = Craft::$app;
    $general = $app->getConfig()->getGeneral();
    $extensions = $general->defaultTemplateExtensions;
    $view = $app->get('view');

    try {
        $general->defaultTemplateExtensions = ['html'];
        // A new view, because a view keeps the extensions and template paths it has already looked up.
        $app->set('view', App::viewConfig());
        $response = customerPageInLayout('<header>Layout header</header><main>{% block content %}{% endblock %}</main>', 'html');
    } finally {
        $general->defaultTemplateExtensions = $extensions;
        $app->set('view', $view);
    }

    expect((string)$response->data)->toContain('<header>Layout header</header>')
        ->toContain('data-page="notFound"');
});

it('keeps the customer page wrapper from being requested as a site page', function() {
    // A fresh view, because a view caches resolved templates without regard to whether only public ones were wanted.
    $view = new craft\web\View();

    expect($view->doesTemplateExist('abandoned-cart/_customer-page', craft\web\View::TEMPLATE_MODE_SITE, true))->toBeFalse()
        ->and($view->doesTemplateExist('abandoned-cart/_customer-page', craft\web\View::TEMPLATE_MODE_SITE))->toBeTrue();
});
