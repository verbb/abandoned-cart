<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\events\SendEvent;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\services\Attempts;

use craft\models\Site;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function deletedSiteRecovery(string $email): Recovery
{
    $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($email);

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId($customer->id)[0];
}

it('sends the rest of a cart’s emails once its site is deleted, with links on the site a cart picked up later gets', function() {
    $sites = Craft::$app->getSites();
    $suffix = bin2hex(random_bytes(4));
    [$german, $french] = array_map(static fn(string $language): Site => new Site([
        'groupId' => $sites->getPrimarySite()->groupId,
        'name' => 'Shop ' . $language,
        'handle' => $language . $suffix,
        'language' => $language,
        'hasUrls' => true,
        'baseUrl' => 'https://shop-' . $suffix . '.test/' . $language . '/',
        'primary' => false,
    ]), ['de', 'fr']);

    expect($sites->saveSite($german))->toBeTrue(json_encode($german->getErrors()))
        ->and($sites->saveSite($french))->toBeTrue(json_encode($french->getErrors()));

    $germanCart = function(string $email) use ($german): void {
        $order = $this->createCart($email, idleMinutes: 90);
        $order->orderSiteId = $german->id;
        $order->orderLanguage = 'de';
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        Craft::$app->getElements()->saveElement($order, false);
        $this->backdateCart($order, 90);
    };

    // Each email's cart, the start of its two links, and the language it's written in.
    $sent = [];
    $capture = function(SendEvent $event) use (&$sent): void {
        $sent[] = [
            array_key_first($event->message->getTo()),
            strstr($event->rendered->recoverUrl, 'recover/', true),
            strstr($event->rendered->unsubscribeUrl, 'unsubscribe/', true),
            preg_match('/<html[^>]* lang="([^"]+)"/', $event->rendered->html, $matches) ? $matches[1] : null,
        ];
    };
    $attempts = AbandonedCart::$plugin->getAttempts();
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $omitScriptName = $generalConfig->omitScriptNameInUrls;
    // Console URLs otherwise include `index.php?p=`, which isn't how a store's links look.
    $generalConfig->omitScriptNameInUrls = true;
    $attempts->on(Attempts::EVENT_BEFORE_SEND, $capture);

    try {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $germanCart('waiting@example.test');
        AbandonedCart::$plugin->getRecoveries()->run();
        $germanCart('later@example.test');

        // Craft puts the site in the trash, so the waiting recovery keeps its ID.
        expect($sites->deleteSite($sites->getSiteById($german->id)))->toBeTrue()
            ->and($sites->getSiteById($german->id, true))->toBeNull();

        AbandonedCart::$plugin->getRecoveries()->run();
        $results = [$attempts->sendNow(deletedSiteRecovery('waiting@example.test'))];

        // The links use the current site, which isn't the primary one when another site's visitor starts a run.
        $sites->setCurrentSite($french);
        $results[] = $attempts->sendNow(deletedSiteRecovery('waiting@example.test'));
    } finally {
        $sites->setCurrentSite($sites->getPrimarySite());
        $sites->deleteSite($sites->getSiteById($french->id));
        $attempts->off(Attempts::EVENT_BEFORE_SEND, $capture);
        $generalConfig->omitScriptNameInUrls = $omitScriptName;
    }

    $waiting = deletedSiteRecovery('waiting@example.test');
    $germanUrl = 'https://shop-' . $suffix . '.test/de/abandoned-cart/';
    $frenchUrl = 'https://shop-' . $suffix . '.test/fr/abandoned-cart/';
    $primaryUrl = rtrim($sites->getPrimarySite()->getBaseUrl(), '/') . '/abandoned-cart/';

    expect($waiting->getAttempts()[1]->failureReason)->toBeNull()
        ->and($results)->toBe(['sent', 'sent'])
        ->and($sent)->toBe([
            ['waiting@example.test', $germanUrl, $germanUrl, 'de'],
            ['later@example.test', $primaryUrl, $primaryUrl, 'de'],
            ['waiting@example.test', $primaryUrl, $primaryUrl, 'de'],
            ['waiting@example.test', $frenchUrl, $frenchUrl, 'de'],
        ])
        // The site stays on the recovery, so its links go back there if the site is restored.
        ->and($waiting->siteId)->toBe($german->id)
        ->and(deletedSiteRecovery('later@example.test')->siteId)->toBeNull();
});
