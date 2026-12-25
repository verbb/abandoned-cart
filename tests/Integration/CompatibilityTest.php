<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\CartsController;
use verbb\abandonedcart\events\BeforeMailSend;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\services\Carts;

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\web\Request;
use craft\web\Response;

use yii\base\Event;
use yii\base\InlineAction;
use yii\console\ExitCode;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Swallows writes to STDOUT while attached, so a test can see what a console command printed.
 */
class CompatibilityStdoutCapture extends php_user_filter
{
    public static string $output = '';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            self::$output .= $bucket->data;
            $consumed += $bucket->datalen;
        }

        return PSFS_FEED_ME;
    }
}

/**
 * Runs the 4.x console command through Craft, as cron would, returning its exit code and what it printed to STDOUT.
 */
function runScheduleEmails(array $params): array
{
    if (!in_array('abandoned-cart-stdout-capture', stream_get_filters(), true)) {
        stream_filter_register('abandoned-cart-stdout-capture', CompatibilityStdoutCapture::class);
    }

    CompatibilityStdoutCapture::$output = '';
    $filter = stream_filter_append(STDOUT, 'abandoned-cart-stdout-capture', STREAM_FILTER_WRITE);

    try {
        $exitCode = Craft::$app->runAction('abandoned-cart/reminders/schedule-emails', $params);
    } finally {
        stream_filter_remove($filter);
    }

    return [$exitCode, CompatibilityStdoutCapture::$output];
}

/**
 * Calls the 4.x scheduler URL's action the way Yii does for a request. Calling the method from a test instead would hide
 * the fault this covers, because Craft could then tell which file the warning came from.
 */
function callFindCarts(string $passKey): Response
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response')];
    $method = $_SERVER['REQUEST_METHOD'] ?? null;

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams([]);
    $request->setBodyParams([]);
    $request->getHeaders()->set('Authorization', 'Bearer ' . $passKey);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        return (new InlineAction('find-carts', new CartsController('carts', AbandonedCart::$plugin), 'actionFindCarts'))->runWithParams([]);
    } finally {
        if ($method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $method;
        }

        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }
}

it('lists the 4.x console command and scheduler URL in Craft’s Deprecation Warnings once they’ve been used', function() {
    AbandonedCart::$plugin->getSettings()->passKey = 'compatibility-test-key';

    // Used twice each, as a cron job would, which is still one warning for each.
    for ($i = 0; $i < 2; $i++) {
        expect(runScheduleEmails(['silent' => true])[0])->toBe(ExitCode::OK)
            ->and(callFindCarts('compatibility-test-key')->getStatusCode())->toBe(200);

        // Craft does this at the end of each request.
        Craft::$app->getDeprecator()->storeLogs();
    }

    $stored = (new Query())
        ->select(['key', 'message', 'file', 'line'])
        ->from([CraftTable::DEPRECATIONERRORS])
        ->where(['key' => ['abandoned-cart/reminders/schedule-emails', 'abandoned-cart/carts/find-carts']])
        ->orderBy(['key' => SORT_ASC])
        ->all();

    expect(array_column($stored, 'key'))->toBe(['abandoned-cart/carts/find-carts', 'abandoned-cart/reminders/schedule-emails'])
        ->and($stored[0]['message'])->toContain('scheduler URL is deprecated')
        ->and($stored[0]['file'])->toEndWith('src/controllers/CartsController.php')
        ->and((int)$stored[0]['line'])->toBeGreaterThan(0)
        ->and($stored[1]['message'])->toContain('php craft abandoned-cart/reminders/schedule-emails')
        ->and($stored[1]['file'])->toEndWith('src/console/controllers/RemindersController.php')
        ->and((int)$stored[1]['line'])->toBeGreaterThan(0);
});

it('passes each email through 4.x beforeMailSend handlers in compatibility mode', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('legacy.handler@example.test', idleMinutes: 90);
    $seen = [];
    $handler = function(BeforeMailSend $event) use (&$seen) {
        $seen[] = $event->order->id;
        $event->message->setSubject('Changed by a 4.x handler');
    };
    Event::on(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND, $handler);

    try {
        AbandonedCart::$plugin->getRecoveries()->run();
    } finally {
        Event::off(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND, $handler);
    }

    expect($seen)->toBe([$order->id]);
});

it('lets a 4.x handler stop an email, and ignores 4.x handlers with compatibility mode off', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('legacy.cancel@example.test', idleMinutes: 90);
    $calls = 0;
    $handler = function(BeforeMailSend $event) use (&$calls) {
        $calls++;
        $event->isValid = false;
    };
    Event::on(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND, $handler);

    try {
        $summary = AbandonedCart::$plugin->getRecoveries()->run();
        expect($summary['sent'])->toBe(0)->and($calls)->toBe(1);

        AbandonedCart::$plugin->getSettings()->compatibilityMode = false;
        $this->createCart('modern.only@example.test', idleMinutes: 90);
        $summary = AbandonedCart::$plugin->getRecoveries()->run();
    } finally {
        Event::off(Carts::class, Carts::EVENT_BEFORE_MAIL_SEND, $handler);
    }

    expect($summary['sent'])->toBe(1)->and($calls)->toBe(1);
});

it('accepts 4.x’s --silent option on the 4.x console command, and runs without output', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('legacy.silent@example.test', idleMinutes: 90);
    $before = $this->sentMailCount();

    // `php craft abandoned-cart/reminders/schedule-emails --silent`, as 4.0.10 and later accepted.
    [$exitCode, $output] = runScheduleEmails(['silent' => true]);

    expect($exitCode)->toBe(ExitCode::OK)
        ->and($output)->toBe('')
        ->and($this->sentMailCount())->toBe($before + 1);

    // Without the option, the command still prints the deprecation notice and the run's summary.
    [$exitCode, $output] = runScheduleEmails([]);

    expect($exitCode)->toBe(ExitCode::OK)
        ->and($output)->toContain('abandoned-cart/reminders/schedule-emails is deprecated')
        ->and($output)->toContain('Enrolled 0');
});
