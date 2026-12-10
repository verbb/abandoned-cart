<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\EmailsController;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\Sequence;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * A second site. The rollback removes its row, but Craft's sites service keeps it in memory for the rest of this
 * process. Each suite run installs a fresh app, and no later test relies on the list of sites.
 */
function siteSendersSecondSite(): Site
{
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();
    $suffix = bin2hex(random_bytes(4));
    $site = new Site([
        'groupId' => $primary->groupId,
        'name' => 'German',
        'handle' => 'german' . $suffix,
        'language' => 'de',
        'hasUrls' => true,
        'baseUrl' => 'https://shop-' . $suffix . '.test/de/',
        'primary' => false,
    ]);

    if (!$sites->saveSite($site)) {
        throw new RuntimeException('Unable to save the second site: ' . json_encode($site->getErrors()));
    }

    return $site;
}

/**
 * Runs `$callback` with Craft's email settings sending as `Shop <shop@example.test>`, and `$override` as the Site
 * Override for `$site`, saved as Settings → Email saves them. Craft builds the mailer from those settings when the app
 * starts, so the mailer gets them too. Returns the callback's result and the From and Reply-To of each email sent.
 */
function withSiteSenderOverride(Site $site, callable $callback, array $override = ['fromEmail' => 'boutique@example.test', 'fromName' => 'Boutique', 'replyToEmail' => 'aide@example.test']): array
{
    $projectConfig = Craft::$app->getProjectConfig();
    $mailer = Craft::$app->getMailer();
    $originalSettings = $projectConfig->get('email');
    $originalMailer = [$mailer->from, $mailer->replyTo, $mailer->siteOverrides];
    $muted = $projectConfig->muteEvents;
    $sent = [];
    $format = static fn(array|string $addresses): array => array_map(static fn(string $address, ?string $name): string => $name ? "{$name} <{$address}>" : $address, array_keys((array)$addresses ?: []), array_values((array)$addresses ?: []));
    $capture = static function(MailEvent $event) use (&$sent, $format): void {
        $sent[] = [
            'to' => array_key_first((array)$event->message->getTo()),
            'from' => $format($event->message->getFrom()),
            'replyTo' => $format($event->message->getReplyTo() ?: []),
            'currentSiteId' => Craft::$app->getSites()->getCurrentSite()->id,
        ];
    };

    $projectConfig->muteEvents = true;
    $projectConfig->set('email', array_merge($originalSettings ?? [], [
        'fromEmail' => 'shop@example.test',
        'fromName' => 'Shop',
        'replyToEmail' => null,
        'siteOverrides' => [$site->uid => $override],
    ]));
    $mailer->from = ['shop@example.test' => 'Shop'];
    $mailer->replyTo = null;
    $mailer->siteOverrides = [$site->uid => $override];
    $mailer->on(BaseMailer::EVENT_AFTER_SEND, $capture);

    try {
        $result = $callback();
    } finally {
        $mailer->off(BaseMailer::EVENT_AFTER_SEND, $capture);
        [$mailer->from, $mailer->replyTo, $mailer->siteOverrides] = $originalMailer;
        $projectConfig->set('email', $originalSettings);
        $projectConfig->muteEvents = $muted;
    }

    return [$result, $sent];
}

function siteSendersRecovery(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

/**
 * Posts to the email panel's preview as an admin, with JSON accepted.
 */
function siteSendersPreview(array $body): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'site-senders-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return (new EmailsController('emails', AbandonedCart::$plugin))->actionPreview()->data;
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('sends a cart’s emails with the Site Override for its site in Craft’s email settings, for runs, Send Now, Retry and test sends', function() {
    $german = siteSendersSecondSite();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('primary.sender@example.test', idleMinutes: 90);

    // Commerce moves the cart to the site the customer is on and saves it.
    $order = $this->createCart('german.sender@example.test', idleMinutes: 90);
    $order->orderSiteId = $german->id;
    $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    Craft::$app->getElements()->saveElement($order, false);
    $this->backdateCart($order, 90);
    $order = Order::find()->id($order->id)->status(null)->one();

    // A sequence for the German site only, whose test sends use a sample cart from that site.
    $germanSequence = new Sequence(['name' => 'German Only', 'siteIds' => [$german->id]]);
    AbandonedCart::$plugin->getSequences()->saveSequence($germanSequence);
    $germanEmail = new Email(['sequenceId' => $germanSequence->id, 'subject' => 'Ihr Warenkorb', 'delayMinutes' => 60]);
    AbandonedCart::$plugin->getEmails()->saveEmail($germanEmail);

    [, $sent] = withSiteSenderOverride($german, function() use ($sequence, $order, $germanEmail) {
        $attempts = AbandonedCart::$plugin->getAttempts();
        AbandonedCart::$plugin->getRecoveries()->run();

        $recovery = siteSendersRecovery('german.sender@example.test');
        $attempts->sendNow($recovery);

        // Staff retry the first email after it failed.
        $first = $recovery->getAttempts()[0];
        Db::update(Table::ATTEMPTS, ['status' => Attempt::STATUS_FAILED, 'tries' => Attempt::MAX_TRIES, 'sentAt' => null], ['id' => $first->id]);
        $attempts->retry($recovery, $attempts->getAttemptById($first->id));

        $attempts->sendTest($sequence->getEmails()[0], 'staff.cart@example.test', $order);
        $attempts->sendTest($germanEmail, 'staff.sample@example.test');
    });

    $byRecipient = [];

    foreach ($sent as $message) {
        $byRecipient[$message['to']][] = $message;
    }

    $shop = ['from' => ['Shop <shop@example.test>'], 'replyTo' => []];
    $boutique = ['from' => ['Boutique <boutique@example.test>'], 'replyTo' => ['aide@example.test']];
    $headers = static fn(array $messages): array => array_map(static fn(array $message): array => ['from' => $message['from'], 'replyTo' => $message['replyTo']], $messages);

    expect($sent)->toHaveCount(6)
        ->and($headers($byRecipient['primary.sender@example.test']))->toBe([$shop])
        // The run, Send Now and Retry.
        ->and($headers($byRecipient['german.sender@example.test']))->toBe([$boutique, $boutique, $boutique])
        ->and($headers($byRecipient['staff.cart@example.test']))->toBe([$boutique])
        ->and($headers($byRecipient['staff.sample@example.test']))->toBe([$boutique])
        ->and(Craft::$app->getSites()->getCurrentSite()->id)->toBe($primaryId);
});

it('leaves the control panel’s Twig environment in place after sending a cart’s email for another site from the control panel', function() {
    $german = siteSendersSecondSite();
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $order = $this->createCart('german.cp@example.test', idleMinutes: 90);
    $order->orderSiteId = $german->id;
    $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    Craft::$app->getElements()->saveElement($order, false);
    $order = Order::find()->id($order->id)->status(null)->one();

    // Send Now, Retry and test sends run in a control panel request, so the control panel's template mode is current.
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();
    $view->setTemplateMode(View::TEMPLATE_MODE_CP);

    try {
        $cpTwig = $view->getTwig(View::TEMPLATE_MODE_CP);
        $siteTwig = $view->getTwig(View::TEMPLATE_MODE_SITE);

        [, $sent] = withSiteSenderOverride($german, fn() => AbandonedCart::$plugin->getAttempts()->sendTest($sequence->getEmails()[0], 'staff.cp@example.test', $order));

        expect($sent)->toHaveCount(1)
            ->and($sent[0]['from'])->toBe(['Boutique <boutique@example.test>'])
            ->and($view->getTemplateMode())->toBe(View::TEMPLATE_MODE_CP)
            ->and($view->getTwig(View::TEMPLATE_MODE_CP))->toBe($cpTwig)
            ->and($view->getTwig(View::TEMPLATE_MODE_SITE))->toBe($siteTwig);
    } finally {
        $view->setTemplateMode($templateMode);
    }
});

it('shows the sender of the previewed cart’s site in the email preview', function() {
    $german = siteSendersSecondSite();
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $primaryOrder = $this->createCart('preview.primary@example.test');
    $germanOrder = $this->createCart('preview.german@example.test');
    $germanOrder->orderSiteId = $german->id;
    $germanOrder->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    Craft::$app->getElements()->saveElement($germanOrder, false);

    [[$primaryPreview, $germanPreview]] = withSiteSenderOverride($german, fn() => [
        siteSendersPreview(['sequenceId' => $sequence->id, 'subject' => 'Your cart', 'orderId' => $primaryOrder->id]),
        siteSendersPreview(['sequenceId' => $sequence->id, 'subject' => 'Your cart', 'orderId' => $germanOrder->id]),
    ]);

    expect($primaryPreview['from'])->toBe('Shop')
        ->and($germanPreview['from'])->toBe('Boutique');
});

it('gives the sender of a site with a Site Override, and flags one that can’t send, on System Status and the Overview', function() {
    $german = siteSendersSecondSite();
    $attempts = AbandonedCart::$plugin->getAttempts();
    $checks = function(): array {
        $sending = array_values(array_filter((new SystemStatusController('system-status', AbandonedCart::$plugin))->getChecks(), static fn(array $check): bool => $check['label'] === 'Sending'))[0];
        $step = (new ReflectionMethod(OverviewController::class, '_sendingCheck'))->invoke(new OverviewController('overview', AbandonedCart::$plugin));

        return [$sending, $step];
    };

    [[$senders, $sending, $step]] = withSiteSenderOverride($german, fn() => [
        [$attempts->getSenderEmail(), $attempts->getSenderName(), $attempts->getSenderEmail($german->id), $attempts->getSenderName($german->id)],
        ...$checks(),
    ]);

    // Only the name is overridden, so the site keeps the global address.
    [[$nameOnly]] = withSiteSenderOverride($german, fn() => [[$attempts->getSenderEmail($german->id), $attempts->getSenderName($german->id)]], ['fromName' => 'Boutique']);

    // The override points at an environment variable this environment doesn't define.
    [[$broken, $brokenStep]] = withSiteSenderOverride($german, $checks, ['fromEmail' => '$AC_MISSING_SITE_FROM']);

    // Once the only sequence that's on is limited to the primary site, the German override isn't used.
    $primaryOnly = new Sequence(['name' => 'Primary Only', 'siteIds' => [Craft::$app->getSites()->getPrimarySite()->id]]);
    AbandonedCart::$plugin->getSequences()->saveSequence($primaryOnly);
    $this->turnOn($primaryOnly);
    [[$unused]] = withSiteSenderOverride($german, $checks, ['fromEmail' => '$AC_MISSING_SITE_FROM']);

    expect($senders)->toBe(['shop@example.test', 'Shop', 'boutique@example.test', 'Boutique'])
        ->and($nameOnly)->toBe(['shop@example.test', 'Boutique'])
        ->and($sending['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and($sending['message'])->toBe('Emails go out through Craft’s mailer as **Shop** (shop@example.test). Emails for carts from German go out as **Boutique** (boutique@example.test).')
        ->and($step['ok'])->toBeTrue()
        ->and($step['text'])->toEndWith('Emails for carts from German go out as **Boutique** (boutique@example.test).')
        ->and($broken['status'])->toBe(SystemStatusController::STATUS_PROBLEM)
        ->and($broken['message'])->toBe('Craft’s email settings have no valid sender for German, so emails for carts from that site can’t go out.')
        ->and($broken['issue'])->toBe('Craft’s email settings have no valid sender for German, so emails for carts from that site can’t go out.')
        ->and($brokenStep['ok'])->toBeFalse()
        ->and($brokenStep['text'])->toBe('Craft’s email settings have no valid sender for German, so emails for carts from that site can’t go out.')
        ->and($unused['status'])->toBe(SystemStatusController::STATUS_READY)
        ->and($unused['message'])->toBe('Emails go out through Craft’s mailer as **Shop** (shop@example.test).');
});
