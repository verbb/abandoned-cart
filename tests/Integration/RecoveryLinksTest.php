<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\RecoveryController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Recovery;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;

use craft\commerce\elements\Order;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Gives the cart's customer an active account, then enrols the cart and sends email 1.
 */
function accountHolderRecovery(Order $order): Recovery
{
    giveAccount($order->getCustomer());
    AbandonedCart::$plugin->getRecoveries()->run();

    return AbandonedCart::$plugin->getRecoveries()->getRecoveriesByCustomerId(AbandonedCart::$plugin->getCustomers()->getCustomerByEmail($order->getEmail())->id)[0];
}

function recoverTokenFor(Recovery $recovery): string
{
    $url = AbandonedCart::$plugin->getRecoveries()->getUrls($recovery, $recovery->getAttempts()[0])['recoverUrl'];

    return preg_match('#/recover/([A-Za-z0-9_-]+)#', urldecode($url), $matches) ? $matches[1] : '';
}

/**
 * Turns a customer's inactive user into an account they can sign in to.
 */
function giveAccount(User $user): User
{
    Db::update('{{%users}}', ['active' => true, 'pending' => false], ['id' => $user->id], [], false);

    return User::find()->id($user->id)->status(null)->one();
}

function signedInUser(string $email): User
{
    return giveAccount(Craft::$app->getUsers()->ensureUserByEmail($email));
}

/**
 * Runs a recovery link's action as a web request from a visitor who is signed in as `$identity`, or signed out.
 * Returns the response and the return URL the visitor's session would keep.
 */
function followRecoveryLink(string $path, array $query, ?User $identity, callable $action): array
{
    $app = Craft::$app;
    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'user' => $app->get('user')];
    $user = new class() extends craft\console\User {
        public ?string $returnUrl = null;

        public function setReturnUrl($url): void
        {
            $this->returnUrl = $url;
        }
    };
    $user->setIdentity($identity);

    $app->set('request', new craft\web\Request([
        'cookieValidationKey' => 'abandoned-cart-tests',
        'hostInfo' => 'https://shop.test',
        'baseUrl' => '',
        'scriptUrl' => '/index.php',
        'url' => '/' . $path . ($query ? '?' . http_build_query($query) : ''),
        'queryParams' => $query,
    ]));
    $app->set('response', new craft\web\Response());
    $app->set('user', $user);

    try {
        $response = $action(new RecoveryController('recovery', AbandonedCart::$plugin));
    } finally {
        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }

    return [$response, $user->returnUrl];
}

function visitResults(Recovery $recovery): array
{
    return (new Query())->select(['result'])->from([Table::VISITS])->where(['recoveryId' => $recovery->id])->column();
}

it('tells a visitor signed in to another account whose cart a recovery link is for, instead of looping through the login page', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('cart.owner@example.test', idleMinutes: 90));
    $other = signedInUser('someone.else@example.test');
    $token = recoverTokenFor($recovery);

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart/recover/' . $token, [], $other, fn(RecoveryController $controller) => $controller->actionRestore($token));

    // Craft's login page sends a signed-in visitor straight back to the stored return URL, so a redirect there loops.
    expect($response->getHeaders()->get('Location'))->toBeNull()
        ->and($response->getStatusCode())->toBe(403)
        ->and((string)$response->data)->toContain('data-page="otherAccount"')
        ->and($returnUrl)->toBeNull()
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});

it('tells a visitor signed in to another account about the cart from a 4.x recovery link too', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('legacy.owner@example.test', idleMinutes: 90));
    $other = signedInUser('legacy.other@example.test');
    $query = ['number' => $recovery->getOrder()->number];

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart-restore', $query, $other, fn(RecoveryController $controller) => $controller->actionRestoreLegacy());

    expect($response->getHeaders()->get('Location'))->toBeNull()
        ->and($response->getStatusCode())->toBe(403)
        ->and((string)$response->data)->toContain('data-page="otherAccount"')
        ->and($returnUrl)->toBeNull()
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});

it('still sends a signed-out visitor to the login page and back to an account holder’s recovery link', function() {
    $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $recovery = accountHolderRecovery($this->createCart('signed.out.owner@example.test', idleMinutes: 90));
    $token = recoverTokenFor($recovery);

    [$response, $returnUrl] = followRecoveryLink('abandoned-cart/recover/' . $token, [], null, fn(RecoveryController $controller) => $controller->actionRestore($token));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaders()->get('Location'))->toContain('login')
        ->and($returnUrl)->toBe('https://shop.test/abandoned-cart/recover/' . $token)
        ->and(visitResults($recovery))->toBe(['signInRequired']);
});
