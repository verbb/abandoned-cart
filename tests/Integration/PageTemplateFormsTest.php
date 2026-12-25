<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;

use craft\web\Request;
use craft\web\Response;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Emails a guest's cart and returns their recovery, with the path of the unsubscribe link in the email.
 */
function pageFormsRecovery(string $email): array
{
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $recoveries->run();

    $recovery = $recoveries->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];

    expect(preg_match('#abandoned-cart/unsubscribe/[A-Za-z0-9_-]+#', urldecode($recoveries->getUrls($recovery)['unsubscribeUrl']), $matches))->toBe(1);

    return [$recovery, '/' . $matches[0]];
}

/**
 * Runs `$callback` with a site layout set as the Page Template, which has a sign-in form in its header.
 */
function withPageFormsLayout(callable $callback): void
{
    $name = '_page-forms-test/layout-' . bin2hex(random_bytes(4));
    $path = Craft::$app->getPath()->getSiteTemplatesPath() . '/' . $name . '.twig';

    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, <<<'TWIG'
<header>Layout header <form method="post">{{ actionInput('users/login') }}<input type="text" name="loginName"><button>Sign in</button></form></header>
<main>{% block content %}{% endblock %}</main>
TWIG);
    AbandonedCart::$plugin->getSettings()->customerPageTemplate = $name;

    try {
        $callback();
    } finally {
        @unlink($path);
    }
}

/**
 * Opens an unsubscribe link, or posts `$body` to it when there is one. Craft runs a posted `action` before the page. When
 * the action fails, the page gets the same request, which is what this gives it.
 */
function visitPageForms(string $path, ?array $body = null, bool $rerouted = false): Response
{
    $app = Craft::$app;
    $request = new Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'isConsoleRequest' => false,
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => $path,
    ]);

    if ($body !== null) {
        $request->setBodyParams($body);
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    }

    if ($rerouted) {
        $request->checkIfActionRequest();
        $request->setIsActionRequest(false);
    }

    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];
    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        return (new RecoveryController('recovery', AbandonedCart::$plugin))->actionUnsubscribe(basename($path));
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }
}

/**
 * Presses Unsubscribe on a page, by posting the plugin's own form as a browser would.
 */
function pressUnsubscribe(Response $page): Response
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $page->data);
    libxml_clear_errors();

    $xpath = new DOMXPath($doc);
    $forms = $xpath->query('//div[@data-page="unsubscribe"]//form[@method="post"]');
    expect($forms->length)->toBe(1);

    $body = [];

    foreach ($xpath->query('.//*[@name]', $forms->item(0)) as $field) {
        $body[$field->getAttribute('name')] = $field->getAttribute('value');
    }

    return visitPageForms((string)parse_url($forms->item(0)->getAttribute('action'), PHP_URL_PATH), $body);
}

it('doesn’t unsubscribe a customer when another form on the page is posted and fails', function(array $body, bool $rerouted) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('other.form@example.test');
    [$recovery, $path] = pageFormsRecovery('other.form@example.test');

    withPageFormsLayout(function() use ($recovery, $path, $body, $rerouted) {
        $customers = AbandonedCart::$plugin->getCustomers();
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $page = visitPageForms($path, $body, $rerouted);

        expect($page->getStatusCode())->toBe(200)
            ->and($page->data)->toContain('Layout header')
            ->and($page->data)->toContain('data-page="unsubscribe"')
            ->and($customers->getCustomerById($recovery->customerId)->status)->toBe(Customer::STATUS_ACTIVE)
            ->and($recoveries->getRecoveryById($recovery->id)->getIsActive())->toBeTrue();

        // The button on the page that came back still works.
        expect(pressUnsubscribe($page)->data)->toContain('data-page="unsubscribed"')
            ->and($customers->getCustomerById($recovery->customerId)->status)->toBe(Customer::STATUS_UNSUBSCRIBED)
            ->and($recoveries->getRecoveryById($recovery->id)->endReason)->toBe(Recovery::END_UNSUBSCRIBED);
    });
})->with([
    'a sign-in form' => [['action' => 'users/login', 'loginName' => 'someone', 'password' => 'mistyped'], false],
    'a cart form' => [['action' => 'commerce/cart/update-cart', 'purchasableId' => '1', 'qty' => '5'], false],
    // Craft turns `getIsActionRequest()` off before it shows the page again for this one.
    'a set password form' => [['action' => 'users/set-password', 'newPassword' => 'short'], true],
]);

it('unsubscribes from the page’s own form and from one click, with and without a Page Template', function(bool $hasLayout, bool $isOneClick) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('confirms@example.test');
    [$recovery, $path] = pageFormsRecovery('confirms@example.test');

    $unsubscribe = function() use ($recovery, $path, $hasLayout, $isOneClick) {
        $customers = AbandonedCart::$plugin->getCustomers();
        $page = visitPageForms($path);

        // Opening the link only asks.
        expect(str_contains($page->data, 'Layout header'))->toBe($hasLayout)
            ->and($page->data)->toContain('data-page="unsubscribe"')
            ->and($customers->getCustomerById($recovery->customerId)->status)->toBe(Customer::STATUS_ACTIVE);

        $response = $isOneClick ? visitPageForms($path, ['List-Unsubscribe' => 'One-Click']) : pressUnsubscribe($page);

        expect($response->getStatusCode())->toBe(200)
            ->and($customers->getCustomerById($recovery->customerId)->status)->toBe(Customer::STATUS_UNSUBSCRIBED);

        // Mail clients expect a plain success response, and the customer a page.
        if ($isOneClick) {
            expect($response->data)->toBe('');
        } else {
            expect($response->data)->toContain('data-page="unsubscribed"');
        }
    };

    $hasLayout ? withPageFormsLayout($unsubscribe) : $unsubscribe();
})->with([
    'own form, standalone page' => [false, false],
    'own form, Page Template' => [true, false],
    'one click, standalone page' => [false, true],
    'one click, Page Template' => [true, true],
]);
