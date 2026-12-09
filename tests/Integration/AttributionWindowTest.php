<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

use yii\base\Event;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Runs `$callback` with the app, its formatter and its views in `$timeZone`, as a control panel request from a user
 * with that Time Zone preference would.
 */
function attributionInTimeZone(string $timeZone, callable $callback): mixed
{
    $app = Craft::$app;
    $formatter = $app->getFormatter();
    $originalTimeZone = $app->getTimeZone();
    $originalFormatterTimeZone = $formatter->timeZone;

    $app->setTimeZone($timeZone);
    $formatter->timeZone = $timeZone;

    try {
        return $callback();
    } finally {
        $app->setTimeZone($originalTimeZone);
        $formatter->timeZone = $originalFormatterTimeZone;
    }
}

/**
 * Renders a cart's page as an admin, with only the page's own blocks.
 */
function attributionCartPage(Recovery $recovery): string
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
    // A new view, so its Twig globals and time zone come from this request.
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

dataset('attribution window crossings', [
    // The clocks go back on 1 November: the window's 120 hours end at 11:00 AM PST, so an order at 11:30 AM is too late.
    'autumn change' => ['2026-10-29 19:00:00', '2026-11-03 19:00:00', '2026-11-03 19:30:00', false],
    // The clocks go forward on 8 March: the window's 120 hours end at 1:00 PM PDT, so an order at 12:30 PM still counts.
    'spring change' => ['2026-03-05 20:00:00', '2026-03-10 20:00:00', '2026-03-10 19:30:00', true],
    'no change' => ['2026-04-20 19:00:00', '2026-04-25 19:00:00', '2026-04-25 18:30:00', true],
]);

it('shows the attribution window ending when the engine stops crediting orders, across a daylight saving change', function(string $lastSentAt, string $windowEndsAt, string $orderedAt, bool $credited) {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $cart = $this->createCart('daylight.saving@example.test', idleMinutes: 90);
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $recoveries->run();

    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail('daylight.saving@example.test');
    $recovery = $recoveries->getRecoveriesByCustomerId($customer->id)[0];
    $utc = new DateTimeZone('UTC');

    // Every email has gone out, a day apart, the last at `$lastSentAt` (UTC), and the recovery is still active.
    foreach ($recovery->getAttempts() as $attempt) {
        $sentAt = (new DateTime($lastSentAt, $utc))->modify('-' . (3 - $attempt->position) . ' days');
        Db::update(Table::ATTEMPTS, ['status' => 'sent', 'sentAt' => Db::prepareDateForDb($sentAt)], ['id' => $attempt->id], [], false);
    }

    attributionInTimeZone('America/Los_Angeles', function() use ($recovery, $recoveries, $cart, $windowEndsAt, $orderedAt, $credited, $utc) {
        $expected = Craft::$app->getFormatter()->asDatetime(new DateTime($windowEndsAt, $utc), 'short');

        preg_match('/An order before (.+?) still counts as recovered\./', attributionCartPage($recovery), $matches);

        expect($matches[1] ?? null)->toBe($expected);

        // The customer orders at `$orderedAt` (UTC), and the engine agrees with what the page said.
        $handler = static function(Event $event) use ($orderedAt, $utc): void {
            $event->sender->dateOrdered = new DateTime($orderedAt, $utc);
        };
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $handler);

        try {
            $this->completeOrder($cart);
        } finally {
            Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $handler);
        }

        $settled = $recoveries->getRecoveryById($recovery->id);

        expect($settled->status)->toBe($credited ? Recovery::STATUS_RECOVERED : Recovery::STATUS_ENDED)
            ->and($settled->endReason)->toBe($credited ? null : Recovery::END_COMPLETED_OUTSIDE_WINDOW);
    });
})->with('attribution window crossings');
