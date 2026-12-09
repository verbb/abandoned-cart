<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * A recovery whose email 2 failed while email 3 still went out on schedule, five days and an hour ago, and which staff
 * then retried, so email 2 is the last email the customer was sent.
 */
function retriedAfterLaterEmail($test, string $email): array
{
    return (function() use ($email): array {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $cart = $this->createCart($email, idleMinutes: 90);
        AbandonedCart::$plugin->getRecoveries()->run();

        $attempts = AbandonedCart::$plugin->getAttempts();
        $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email)->id)[0];
        [$first, $second, $third] = $recovery->getAttempts();

        Db::update(Table::ATTEMPTS, ['sentAt' => Db::prepareDateForDb(new DateTime('-6 days'))], ['id' => $first->id], [], false);
        Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED, 'tries' => Attempt::MAX_TRIES, 'sentAt' => null], ['id' => $second->id], [], false);
        Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_SENT, 'sentAt' => Db::prepareDateForDb(new DateTime('-5 days -1 hour'))], ['id' => $third->id], [], false);

        expect($attempts->retry($recovery, $attempts->getAttemptById($second->id)))->toBe('sent');

        return [AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id), $attempts->getAttemptById($second->id), $cart];
    })->call($test);
}

/**
 * Renders a cart's page as an admin, with only the page's own blocks.
 */
function retriedCartPage(Recovery $recovery): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'carts-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    // Not flagged as a control panel request, because Craft then reads the session to list sites for the cart's
    // thumbnails, and the console test app has no session.
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setHostInfo('https://shop.test');
    $request->setBaseUrl('');
    $request->setScriptUrl('/index.php');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalView = $app->get('view');

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);
    $app->set('view', App::viewConfig());

    try {
        $page = (new CartsController('carts', AbandonedCart::$plugin))->actionView($recovery->id)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);

        // Craft's control panel chrome needs a session too, so only the page's own blocks are rendered.
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}{% block details %}{% endblock %}');

        return $view->renderTemplate($page->template, ['parentLayout' => $layout] + $page->variables);
    } finally {
        $app->set('view', $originalView);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('credits an order within the attribution window of an email retried after a later one went out', function() {
    [$recovery, $retried, $cart] = retriedAfterLaterEmail($this, 'retried.credit@example.test');

    // Email 3's window closed an hour ago, but the retried email 2 went out just now.
    $this->completeOrder($cart);
    $recovery = AbandonedCart::$plugin->getRecoveries()->getRecoveryById($recovery->id);

    expect($recovery->status)->toBe(Recovery::STATUS_RECOVERED)
        ->and($recovery->endReason)->toBeNull()
        ->and($recovery->creditedAttemptId)->toBe($retried->id);
});

it('shows the attribution window from an email retried after a later one went out', function() {
    [$recovery, $retried] = retriedAfterLaterEmail($this, 'retried.page@example.test');
    $expected = Craft::$app->getFormatter()->asDatetime((clone $retried->sentAt)->modify('+' . $recovery->attributionWindowMinutes . ' minutes'), 'short');

    preg_match('/An order before (.+?) still counts as recovered\./', retriedCartPage($recovery), $matches);

    expect($matches[1] ?? null)->toBe($expected);
});
