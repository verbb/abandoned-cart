<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\controllers\SystemStatusController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\RegisterAudiencesEvent;
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Audiences;
use verbb\abandonedcart\services\Presets;
use verbb\abandonedcart\services\Sequences;

use craft\base\Field;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\LightswitchFieldConditionRule;
use craft\fields\conditions\OptionsFieldConditionRule;
use craft\fields\conditions\RelationalFieldConditionRule;
use craft\fields\Dropdown;
use craft\fields\Lightswitch;
use craft\fields\Users;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

use craft\commerce\elements\conditions\orders\ContainsPurchasablesConditionRule;
use craft\commerce\elements\conditions\orders\CustomerConditionRule;
use craft\commerce\elements\conditions\orders\OrderSiteConditionRule;
use craft\commerce\elements\conditions\orders\PaymentGatewayConditionRule;
use craft\commerce\elements\conditions\orders\ShippingMethodConditionRule;
use craft\commerce\elements\conditions\orders\TotalPriceConditionRule;
use craft\commerce\elements\Order;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\models\ShippingMethod;
use craft\commerce\Plugin as Commerce;

use yii\web\NotFoundHttpException;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function saveSequence(array $attributes = []): Sequence
{
    $sequence = new Sequence(array_merge(['name' => 'High-Value Carts', 'audienceType' => Sequence::AUDIENCE_CART_VALUE, 'audienceSettings' => ['operator' => 'atLeast', 'amount' => 200]], $attributes));

    expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue(implode(' ', $sequence->getFirstErrors()));

    return $sequence;
}

/**
 * Posts the sequence edit form as a control panel user with the Manage sequences permission.
 */
function postSequenceForm(Sequence $sequence, array $body, bool $admin = false): Response
{
    $app = Craft::$app;
    $user = new User(['username' => 'sequences-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => $admin]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    // Granted directly, because `saveUserPermissions()` lists a permission twice once other tests have reloaded the plugin.
    $permission = strtolower(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);
    $permissionId = fn() => (new Query())->select(['id'])->from(CraftTable::USERPERMISSIONS)->where(['name' => $permission])->scalar();

    if (!$permissionId()) {
        Db::insert(CraftTable::USERPERMISSIONS, ['name' => $permission]);
    }

    Db::insert(CraftTable::USERPERMISSIONS_USERS, ['permissionId' => $permissionId(), 'userId' => $user->id]);

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams(['sequenceId' => $sequence->id] + $body);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        return (new SequencesController('sequences', AbandonedCart::$plugin))->actionSave();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Renders a sequence's edit page, as the control panel shows it after a failed save. Anyone but an admin is a user
 * without the Manage sequences permission. `$scripts` is set to the inline JavaScript registered for the page.
 */
function renderSequenceEditPage(Sequence $sequence, bool $admin = true, ?string &$scripts = null): string
{
    $app = Craft::$app;
    $user = new User(['username' => 'sequences-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => $admin]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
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
    // A new view, so its Twig globals such as `currentUser` come from this request.
    $app->set('view', App::viewConfig());

    try {
        $page = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id, $sequence)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();

        // Craft's control panel chrome needs a session, which the console test app doesn't have, so only the page's own blocks are rendered.
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}{% block details %}{% endblock %}');

        $html = $view->renderTemplate($page->template, ['parentLayout' => $layout] + $page->variables, View::TEMPLATE_MODE_CP);
        $scripts = implode("\n", array_merge(...array_values($view->js ?? [])));

        return $html;
    } finally {
        $app->set('view', $originalView);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Renders a sequence's page as an admin and returns what each email card's stats say, keyed by email ID.
 */
function sequencePageEmailStats(Sequence $sequence): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'sequence-page-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $response = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id);
        $template = $response->getBehavior(TemplateResponseBehavior::NAME);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);

        // A bare parent layout stands in for the control panel's, which needs a full web request. Twig's globals were set
        // before this user signed in, so `currentUser` is passed too.
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');
        $html = $view->renderTemplate($template->template, $template->variables + ['parentLayout' => $layout, 'currentUser' => $user]);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    preg_match_all('/data-ac-email-row="(\d+)".*?<span class="ac-email-card__stats">(.*?)<\/span>\s*<span class="ac-email-card__meta">/s', $html, $matches, PREG_SET_ORDER);
    $stats = [];

    foreach ($matches as [, $emailId, $card]) {
        $stats[(int)$emailId] = trim(preg_replace('/\s+/', ' ', strip_tags($card)));
    }

    return $stats;
}

/**
 * Renders the Sequences list as an admin and returns what each sequence's figures say, keyed by sequence ID. With
 * `$switched`, it returns what they'll say once the sequence's switch is changed there.
 */
function sequenceListStats(bool $switched = false): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'sequence-list-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $page = (new SequencesController('sequences', AbandonedCart::$plugin))->actionIndex()->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}');
        $html = $view->renderTemplate($page->template, ['parentLayout' => $layout, 'currentUser' => $user] + $page->variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    preg_match_all('/<div class="ac-seq[^"]*" data-id="(\d+)">.*?<div class="ac-seq__stats">(.*?)<\/div>/s', $html, $matches, PREG_SET_ORDER);
    $stats = [];

    foreach ($matches as [, $sequenceId, $figures]) {
        if ($switched) {
            preg_match('/data-ac-switched="([^"]*)"/', $figures, $match);
            $figures = $match[1] ?? '';
        }

        $stats[(int)$sequenceId] = trim(preg_replace('/\s+/', ' ', strip_tags($figures)));
    }

    return $stats;
}

/**
 * Posts the New Sequence dialog the way a browser does: a plain form, so a failure would set a flash and return null
 * rather than JSON. The console test app has no session, so the flash is kept on the controller.
 */
function postNewSequenceDialog(array $body): array
{
    $app = Craft::$app;
    $user = new User(['username' => 'new-sequence-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($body);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        $controller = new class('sequences', AbandonedCart::$plugin) extends SequencesController {
            public ?string $failFlash = null;

            public function setFailFlash(?string $default = null, array $settings = []): void
            {
                $this->failFlash = $default;
            }
        };

        return [$controller->actionCreate(), $controller->failFlash];
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Runs Try It With a Real Cart for a sequence and returns the JSON the sequence page shows.
 */
function tryRealCart(Sequence $sequence, Order $cart): array
{
    $app = Craft::$app;
    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setQueryParams(['sequenceId' => $sequence->id, 'orderId' => $cart->id]);
    $request->getHeaders()->set('Accept', 'application/json');

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    $app->set('request', $request);
    $app->set('response', new Response());

    try {
        return (new SequencesController('sequences', AbandonedCart::$plugin))->actionTestCart()->data;
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

function versionCount(Sequence $sequence): int
{
    return (int)(new Query())->from(Table::SEQUENCE_VERSIONS)->where(['sequenceId' => $sequence->id])->count();
}

it('only tries a sequence with a cart the picker offers', function() {
    $sequence = saveSequence();
    $cart = $this->createCart('browsing@example.test');

    expect(tryRealCart($sequence, $cart))->toHaveKey('matches');

    $completed = $this->completeOrder($cart);

    expect(fn() => tryRealCart($sequence, $completed))->toThrow(NotFoundHttpException::class);
});

it('generates a unique hidden handle and places new sequences above the default sequence', function() {
    $first = saveSequence();
    $second = saveSequence();
    $order = array_map(fn(Sequence $sequence) => $sequence->handle, AbandonedCart::$plugin->getSequences()->getAllSequences());

    expect($first->handle)->toBe('highValueCarts')
        ->and($second->handle)->toBe('highValueCarts2')
        ->and($order)->toBe(['highValueCarts', 'highValueCarts2', 'everyoneElse'])
        ->and(AbandonedCart::$plugin->getSequences()->getSequenceById($first->id)->audienceSettings)->toBe(['operator' => 'atLeast', 'amount' => 200]);
});

it('opens a new sequence from the Reminders, Then a Discount preset', function() {
    [$response, $failFlash] = postNewSequenceDialog(['preset' => Presets::PRESET_REMINDERS_THEN_DISCOUNT]);
    $sequence = AbandonedCart::$plugin->getSequences()->getSequenceByHandle('remindersThenADiscount');

    expect($failFlash)->toBeNull()
        ->and($sequence?->name)->toBe('Reminders, Then a Discount')
        ->and($sequence->enabled)->toBeFalse()
        ->and($sequence->getEmails())->toHaveCount(3)
        ->and($response)->toBeInstanceOf(Response::class)
        ->and($response->getStatusCode())->toBe(302)
        ->and($response->getHeaders()->get('location'))->toEndWith('abandoned-cart/sequences/' . $sequence->id);
});

it('makes a valid handle from a name with punctuation', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $names = [
        'Reminders, Then a Discount' => 'remindersThenADiscount',
        'Valentine’s Day' => 'valentinesDay',
        'Win-back (VIP)' => 'winBackVip',
        'Spring Sale!' => 'springSale',
        'Carts over $200' => 'cartsOver200',
        'Black Friday / Cyber Monday' => 'blackFridayCyberMonday',
        'Über Carts' => 'uberCarts',
        'High-Value Carts' => 'highValueCarts',
        '2024' => 'sequence',
    ];

    expect(array_map(fn(string $name) => $sequences->generateHandle($name), array_keys($names)))->toBe(array_values($names))
        ->and(saveSequence(['name' => 'Spring Sale!'])->handle)->toBe('springSale');
});

it('keeps the default sequence last whatever order is saved', function() {
    $first = saveSequence();
    $second = saveSequence(['name' => 'Returning Customers', 'audienceType' => Sequence::AUDIENCE_RETURNING]);
    $fallback = AbandonedCart::$plugin->getSequences()->getFallbackSequence();

    AbandonedCart::$plugin->getSequences()->reorderSequences([$fallback->id, $second->id, $first->id]);
    $order = array_map(fn(Sequence $sequence) => $sequence->id, AbandonedCart::$plugin->getSequences()->getAllSequences());

    expect($order)->toBe([$second->id, $first->id, $fallback->id]);
});

it('leaves Last Changed alone for sequences a reorder doesn’t move', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $deleted = saveSequence(['name' => 'Deleted']);
    $first = saveSequence(['name' => 'First']);
    $second = saveSequence(['name' => 'Second']);
    $third = saveSequence(['name' => 'Third']);
    $ids = [$first->id, $second->id, $third->id];
    // Deleting the sequence above the rest leaves First at the top of the list, but not at the first `sortOrder`.
    $sequences->deleteSequence($deleted);
    $yesterday = Db::prepareDateForDb(new DateTime('-1 day'));
    Db::update('{{%abandonedcart_sequences}}', ['dateUpdated' => $yesterday], ['id' => $ids], [], false);

    // Third is dragged above Second, so First keeps its place.
    $sequences->reorderSequences([$first->id, $third->id, $second->id]);
    $dates = (new Query())->select(['id', 'dateUpdated'])->from('{{%abandonedcart_sequences}}')->where(['id' => $ids])->pairs();

    expect(array_map(fn(Sequence $sequence) => $sequence->id, $sequences->getAllSequences()))->toBe([$first->id, $third->id, $second->id, $sequences->getFallbackSequence()->id])
        ->and($dates[$first->id])->toBe($yesterday)
        ->and($dates[$second->id])->not->toBe($yesterday)
        ->and($dates[$third->id])->not->toBe($yesterday);
});

it('updates Last Changed for the sequences a reorder moves when the page is out of date', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $first = saveSequence(['name' => 'First']);
    $deleted = saveSequence(['name' => 'Deleted']);
    $second = saveSequence(['name' => 'Second']);
    $third = saveSequence(['name' => 'Third']);
    $ids = [$first->id, $second->id, $third->id];
    $yesterday = Db::prepareDateForDb(new DateTime('-1 day'));
    $backdate = fn() => Db::update('{{%abandonedcart_sequences}}', ['dateUpdated' => $yesterday], ['id' => $ids], [], false);
    $changed = fn(): array => array_map('intval', (new Query())->select(['id'])->from('{{%abandonedcart_sequences}}')->where(['id' => $ids])->andWhere(['not', ['dateUpdated' => $yesterday]])->orderBy(['id' => SORT_ASC])->column());

    // Third is dragged above Second on a page that still lists a deleted sequence. It's third in both lists, but has
    // moved up.
    $sequences->deleteSequence($deleted);
    $backdate();
    $sequences->reorderSequences([$first->id, $deleted->id, $third->id, $second->id]);

    expect(array_map(fn(Sequence $sequence) => $sequence->id, $sequences->getAllSequences()))->toBe([$first->id, $third->id, $second->id, $sequences->getFallbackSequence()->id])
        ->and($changed())->toBe([$second->id, $third->id]);

    // Second is dragged back above Third on a page opened before a new sequence was added and moved above them both.
    // Third is third in both lists, but has moved down.
    $added = saveSequence(['name' => 'Added']);
    $sequences->reorderSequences([$first->id, $added->id, $third->id, $second->id]);
    $backdate();
    $sequences->reorderSequences([$first->id, $second->id, $third->id]);

    expect($changed())->toBe([$second->id, $third->id]);
});

it('sets the enrolment start only when a sequence is turned on', function() {
    $sequence = saveSequence();

    expect($sequence->enrollmentStartedAt)->toBeNull();

    $sequence->enabled = true;
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);
    $started = AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id)->enrollmentStartedAt;

    // Saving again while on leaves the start alone, so carts waiting on the scheduler aren't lost.
    $sequence->name = 'Big Carts';
    AbandonedCart::$plugin->getSequences()->saveSequence($sequence);

    expect($started)->not->toBeNull()
        ->and(AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id)->enrollmentStartedAt)->toEqual($started);
});

it('remembers the Abandoned After a sequence was switched on with', function() {
    AbandonedCart::$plugin->getSettings()->abandonedAfterMinutes = 90;
    $sequences = AbandonedCart::$plugin->getSequences();
    $remembered = fn(Sequence $sequence): ?int => $sequences->getSequenceById($sequence->id)->enrollmentAbandonedAfterMinutes;
    $sequence = saveSequence();

    expect($remembered($sequence))->toBeNull()
        // One that's saved as on from the start.
        ->and($remembered(saveSequence(['enabled' => true])))->toBe(90);

    // A new time saved together with the switch counts.
    $sequence->enabled = true;
    $sequence->abandonedAfterMinutes = 180;
    $sequences->saveSequence($sequence);

    expect($remembered($sequence))->toBe(180);

    // One saved while the sequence is on, or once it's off, doesn't.
    $sequence->abandonedAfterMinutes = 1440;
    $sequences->saveSequence($sequence);
    $whileOn = $remembered($sequence);
    $sequence->enabled = false;
    $sequences->saveSequence($sequence);

    expect($whileOn)->toBe(180)
        ->and($remembered($sequence))->toBe(180);

    $sequence->enabled = true;
    $sequences->saveSequence($sequence);

    expect($remembered($sequence))->toBe(1440);
});

it('protects the default sequence', function() {
    $fallback = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $second = new Sequence(['name' => 'Another Fallback', 'isFallback' => true]);

    $fallback->audienceType = Sequence::AUDIENCE_RETURNING;

    expect(AbandonedCart::$plugin->getSequences()->saveSequence($fallback))->toBeFalse()
        ->and($fallback->getErrors('audienceType'))->not->toBeEmpty()
        ->and(AbandonedCart::$plugin->getSequences()->saveSequence($second))->toBeFalse()
        ->and($second->getErrors('isFallback'))->not->toBeEmpty()
        ->and(AbandonedCart::$plugin->getSequences()->deleteSequence(AbandonedCart::$plugin->getSequences()->getFallbackSequence()))->toBeFalse();
});

it('gives entering carts a new version only when timing, audience or the schedule has changed', function() {
    $sequence = saveSequence();
    $sequences = AbandonedCart::$plugin->getSequences();
    $first = $sequences->getCurrentVersionId($sequence);

    $sequence->name = 'Renamed';
    $sequences->saveSequence($sequence);
    $afterRename = $sequences->getCurrentVersionId($sequence);

    $sequence->attributionWindowMinutes = 1440;
    $sequences->saveSequence($sequence);
    $afterTiming = $sequences->getCurrentVersionId($sequence);

    $email = new Email(['sequenceId' => $sequence->id, 'subject' => 'Your cart is saved']);
    AbandonedCart::$plugin->getEmails()->saveEmail($email);
    $afterEmail = $sequences->getCurrentVersionId($sequence);

    // Wording is read live, so a new subject reaches unsent emails without a new version.
    $email->subject = 'A new subject';
    AbandonedCart::$plugin->getEmails()->saveEmail($email);
    $afterWording = $sequences->getCurrentVersionId($sequence);

    expect($afterRename)->toBe($first)
        ->and($afterTiming)->not->toBe($first)
        ->and($afterEmail)->not->toBe($afterTiming)
        ->and($afterWording)->toBe($afterEmail)
        ->and(versionCount($sequence))->toBe(3);
});

it('deletes a sequence with its emails but keeps its versions', function() {
    $sequence = saveSequence();
    AbandonedCart::$plugin->getEmails()->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Hello']));
    AbandonedCart::$plugin->getSequences()->getCurrentVersionId($sequence);

    expect(AbandonedCart::$plugin->getSequences()->deleteSequence($sequence))->toBeTrue()
        ->and(AbandonedCart::$plugin->getEmails()->getEmailsBySequenceId($sequence->id))->toBe([])
        ->and((int)(new Query())->from(Table::SEQUENCE_VERSIONS)->where(['sequenceId' => null])->count())->toBeGreaterThan(0);
});

it('lets a handler cancel a save and see it afterwards', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $seen = [];
    $cancel = function(SequenceEvent $event) {
        $event->isValid = $event->sequence->name !== 'Blocked';
    };
    $after = function(SequenceEvent $event) use (&$seen) {
        $seen[] = [$event->sequence->name, $event->isNew];
    };
    $sequences->on(Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $cancel);
    $sequences->on(Sequences::EVENT_AFTER_SAVE_SEQUENCE, $after);

    try {
        $blocked = new Sequence(['name' => 'Blocked']);

        expect($sequences->saveSequence($blocked))->toBeFalse()
            ->and($blocked->id)->toBeNull();

        saveSequence(['name' => 'Allowed']);
    } finally {
        $sequences->off(Sequences::EVENT_BEFORE_SAVE_SEQUENCE, $cancel);
        $sequences->off(Sequences::EVENT_AFTER_SAVE_SEQUENCE, $after);
    }

    expect($seen)->toBe([['Allowed', true]]);
});

it('renames the default sequence to All Other Carts unless the store has renamed it', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $db = Craft::$app->getDb();
    $id = $sequences->getFallbackSequence()->id;
    $migration = new verbb\abandonedcart\migrations\m261107_010000_rename_default_sequence();
    $name = fn() => (new craft\db\Query())->select(['name'])->from([verbb\abandonedcart\db\Table::SEQUENCES])->where(['id' => $id])->scalar();

    $db->createCommand()->update(verbb\abandonedcart\db\Table::SEQUENCES, ['name' => 'Everyone Else'], ['id' => $id])->execute();
    $migration->safeUp();
    expect($name())->toBe('All Other Carts');

    $db->createCommand()->update(verbb\abandonedcart\db\Table::SEQUENCES, ['name' => 'Our Usual Emails'], ['id' => $id])->execute();
    $migration->safeUp();
    expect($name())->toBe('Our Usual Emails');
});

it('matches the Products audience on the products chosen, and nothing else', function() {
    $audiences = AbandonedCart::$plugin->getAudiences();
    $wallet = $this->createVariant();
    $bag = $this->createVariant();
    $cart = $this->createCart('products@example.test', $wallet);
    $sequence = saveSequence(['audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'any', 'productIds' => [$wallet->primaryOwnerId]]]);

    expect($audiences->matches($sequence, $cart))->toBeTrue();

    $sequence->audienceSettings = ['match' => 'all', 'productIds' => [$wallet->primaryOwnerId, $bag->primaryOwnerId]];
    expect($audiences->matches($sequence, $cart))->toBeFalse();

    // There's no category setting. One left in a sequence's settings is ignored.
    $sequence->audienceSettings = ['match' => 'any', 'productIds' => [], 'categoryIds' => [123]];
    expect($audiences->matches($sequence, $cart))->toBeFalse();
});

it('shows every chosen product in the sequence editor, whichever site it’s in and once it’s deleted, so saving keeps them', function() {
    $sites = Craft::$app->getSites();
    $suffix = strtolower(StringHelper::randomString(6));
    $siteUid = StringHelper::UUID();

    // A second site, inserted directly so no project config or propagation runs. It's removed again before the
    // rollback, so later tests don't find it in the sites cache.
    Db::insert(CraftTable::SITES, [
        'groupId' => $sites->getPrimarySite()->groupId,
        'primary' => false,
        'enabled' => 'true',
        'name' => 'Second ' . $suffix,
        'handle' => 'second' . $suffix,
        'language' => 'en-US',
        'hasUrls' => false,
        'sortOrder' => 99,
        'uid' => $siteUid,
    ]);
    $siteId = (int)Db::idByUid(CraftTable::SITES, $siteUid);
    $sites->refreshSites();

    try {
        // A product that only exists in the second site, as with a product type that isn't set up for the primary site.
        $type = new ProductType(['name' => 'Second Site Range ' . $suffix, 'handle' => 'secondSiteRange' . $suffix, 'maxVariants' => 1, 'hasProductTitleField' => true, 'hasVariantTitleField' => true, 'propagationMethod' => PropagationMethod::All]);
        $type->setSiteSettings([$siteId => new ProductTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => true])]);
        $type->getBehavior('productFieldLayout')->setFieldLayout(new FieldLayout(['type' => Product::class]));
        $type->getBehavior('variantFieldLayout')->setFieldLayout(new FieldLayout(['type' => Variant::class]));
        expect(Commerce::getInstance()->getProductTypes()->saveProductType($type))->toBeTrue();

        $elsewhere = new Product(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Bravo ' . $suffix, 'slug' => 'bravo-' . $suffix, 'postDate' => new DateTime(), 'enabled' => true]);
        expect(Craft::$app->getElements()->saveElement($elsewhere))->toBeTrue();

        $live = $this->createVariant()->primaryOwnerId;
        $deleted = $this->createVariant()->primaryOwnerId;
        expect(Craft::$app->getElements()->deleteElementById($deleted, Product::class))->toBeTrue();

        $chosen = [$elsewhere->id, $live, $deleted];
        $sequence = saveSequence(['audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'all', 'productIds' => $chosen]]);

        $controller = new SequencesController('sequences', AbandonedCart::$plugin);
        $products = (fn(Sequence $sequence): array => $this->_chosenProducts($sequence))->call($controller, $sequence);

        expect(array_map(static fn(Product $product): int => $product->id, $products))->toBe($chosen)
            ->and(array_map(static fn(Product $product): bool => (bool)$product->trashed, $products))->toBe([false, false, true]);

        // The field posts the products it shows, so a rename-only save keeps the audience as it was.
        $response = postSequenceForm($sequence, ['name' => 'Renamed', 'audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'all', 'productIds' => array_map(static fn(Product $product): int => $product->id, $products)]]);

        expect($response->getStatusCode())->toBe(200)
            ->and(AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id)->audienceSettings['productIds'])->toBe($chosen);
    } finally {
        Db::delete(CraftTable::SITES, ['id' => $siteId]);
        $sites->refreshSites();
    }
});

it('counts chosen products that were deleted permanently, so the sequence editor can say the next save drops them', function() {
    $live = $this->createVariant()->primaryOwnerId;
    $trashed = $this->createVariant()->primaryOwnerId;
    $purged = $this->createVariant()->primaryOwnerId;
    expect(Craft::$app->getElements()->deleteElementById($trashed, Product::class))->toBeTrue()
        ->and(Craft::$app->getElements()->deleteElementById($purged, Product::class, hardDelete: true))->toBeTrue();

    $sequence = saveSequence(['audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'all', 'productIds' => [$live, $purged, $trashed]]]);

    $controller = new SequencesController('sequences', AbandonedCart::$plugin);
    [$products, $missing] = (function(Sequence $sequence): array {
        $products = $this->_chosenProducts($sequence);

        return [$products, $this->_missingProductCount($sequence, $products)];
    })->call($controller, $sequence);

    // The purged product can't be loaded, so it has no chip, and the editor shows a count in its place.
    expect(array_map(static fn(Product $product): int => $product->id, $products))->toBe([$live, $trashed])
        ->and($missing)->toBe(1);

    // Nothing chosen, or everything still loadable, means nothing to warn about.
    $loadable = saveSequence(['audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'any', 'productIds' => [$live, $trashed]]]);
    $empty = saveSequence(['audienceType' => Sequence::AUDIENCE_PRODUCTS, 'audienceSettings' => ['match' => 'any', 'productIds' => []]]);
    $count = fn(Sequence $sequence): int => (fn(Sequence $sequence): int => $this->_missingProductCount($sequence, $this->_chosenProducts($sequence)))->call($controller, $sequence);

    expect($count($loadable))->toBe(0)
        ->and($count($empty))->toBe(0);
});

it('tries a real cart against a switched-off sequence as if it were on in its place in the list', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $fallback = $this->turnOn($sequences->getFallbackSequence());
    $cart = $this->createCart('high-value@example.test', $this->createVariant(250));

    // New sequences start off, above the default sequence. Nothing higher would take the cart.
    $sequence = saveSequence();
    $result = tryRealCart($sequence, $cart);

    expect($sequence->enabled)->toBeFalse()
        ->and($result['matches'])->toBeTrue()
        ->and($result['message'])->toBe('Matches: cart total is 200.00 or more.');

    // A sequence that's on but lower in the list doesn't take the cart first, and nor does one that's off above it.
    $above = saveSequence(['name' => 'Everyone', 'audienceType' => Sequence::AUDIENCE_ALL, 'audienceSettings' => []]);
    $below = $this->turnOn(saveSequence(['name' => 'Big Spenders']));
    $sequences->reorderSequences([$above->id, $sequence->id, $below->id]);

    expect(tryRealCart($sequence, $cart)['message'])->toBe('Matches: cart total is 200.00 or more.');

    // A sequence that's on and higher in the list still takes it first.
    $this->turnOn($sequences->getSequenceById($above->id));

    expect(tryRealCart($sequence, $cart)['message'])->toBe('Matches, but “Everyone” is higher in the list and would take it first.')
        ->and(tryRealCart($sequences->getSequenceById($fallback->id), $cart)['message'])->toBe('Matches, but “Everyone” is higher in the list and would take it first.');
});

it('refuses a zero recovery period override, but lets a blank one use the Recovery Default', function() {
    $sequence = saveSequence();
    $sequences = AbandonedCart::$plugin->getSequences();

    $zero = postSequenceForm($sequence, ['overrideDefaults' => '1', 'recoveryWindowMinutes' => ['value' => '0', 'unit' => 'days']]);
    $afterZero = $sequences->getSequenceById($sequence->id)->recoveryWindowMinutes;

    $blank = postSequenceForm($sequence, ['overrideDefaults' => '1', 'recoveryWindowMinutes' => ['value' => '', 'unit' => 'days']]);

    expect($zero->getStatusCode())->toBe(400)
        ->and($zero->data['errors']['recoveryWindowMinutes'] ?? [])->not->toBeEmpty()
        ->and($afterZero)->toBeNull()
        ->and($blank->getStatusCode())->toBe(200)
        ->and($sequences->getSequenceById($sequence->id)->getRecoveryWindowMinutes())->toBe(AbandonedCart::$plugin->getSettings()->recoveryWindowMinutes);

    // The edit page shows the refused value's error on its own field.
    $failed = $sequences->getSequenceById($sequence->id);
    $failed->recoveryWindowMinutes = 0;

    expect($sequences->saveSequence($failed))->toBeFalse();

    expect($failed->getFirstError('recoveryWindowMinutes'))->not->toBeNull()
        ->and(renderSequenceEditPage($failed))->toMatch('/<ul id="recoveryWindowMinutes-errors" class="errors">\s*<li>.*?' . preg_quote($failed->getFirstError('recoveryWindowMinutes'), '/') . '\s*<\/li>/s');
});

/**
 * The Returning Customers menu on a sequence's page, as its options' values and labels, and the value it has selected.
 */
function returningMinOrdersMenu(string $html): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $options = [];
    $selected = null;

    foreach ((new DOMXPath($doc))->query('//select[@name="audienceSettings[minOrders]"]/option') as $option) {
        $options[$option->getAttribute('value')] = trim($option->textContent);

        if ($option->hasAttribute('selected')) {
            $selected = $option->getAttribute('value');
        }
    }

    return ['options' => $options, 'selected' => $selected];
}

it('saves the number of orders chosen for Returning Customers, and shows it when the page opens again', function() {
    // Loaded under the console request, as rendering the page swaps in a web request.
    Craft::$app->getFormatter();

    $sequence = saveSequence(['name' => 'Returning Customers', 'audienceType' => Sequence::AUDIENCE_RETURNING, 'audienceSettings' => ['minOrders' => 1]]);
    $sequences = AbandonedCart::$plugin->getSequences();

    // A sequence switched to Returning Customers has no number yet, and opens on 1, as matching counts it.
    $blank = saveSequence(['name' => 'Returning Customers Blank', 'audienceType' => Sequence::AUDIENCE_RETURNING, 'audienceSettings' => []]);

    expect(returningMinOrdersMenu(renderSequenceEditPage($blank)))->toBe(['options' => ['1' => '1', '2' => '2', '3' => '3', '5' => '5', '10' => '10'], 'selected' => '1'])
        ->and(returningMinOrdersMenu(renderSequenceEditPage($sequence))['selected'])->toBe('1');

    foreach (['2', '3', '5', '10', '1'] as $label) {
        $menu = returningMinOrdersMenu(renderSequenceEditPage($sequences->getSequenceById($sequence->id)));
        $value = array_search($label, $menu['options'], true);
        postSequenceForm($sequence, ['audienceType' => Sequence::AUDIENCE_RETURNING, 'audienceSettings' => ['minOrders' => $value]]);
        $saved = $sequences->getSequenceById($sequence->id);

        expect($saved->audienceSettings)->toBe(['minOrders' => (int)$label])
            ->and(returningMinOrdersMenu(renderSequenceEditPage($saved))['selected'])->toBe($label);
    }
});

it('keeps a Returning Customers number the menu doesn’t list when the page is saved', function() {
    Craft::$app->getFormatter();

    $sequence = saveSequence(['name' => 'Loyal Customers', 'audienceType' => Sequence::AUDIENCE_RETURNING, 'audienceSettings' => ['minOrders' => 4]]);
    $menu = returningMinOrdersMenu(renderSequenceEditPage($sequence));

    // Renaming the sequence leaves the menu as it is, so the browser posts the option the page selected.
    postSequenceForm($sequence, ['name' => 'Loyal Customers Renamed', 'audienceType' => Sequence::AUDIENCE_RETURNING, 'audienceSettings' => ['minOrders' => $menu['selected'] ?? array_key_first($menu['options'])]]);

    expect($menu)->toBe(['options' => ['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '10' => '10'], 'selected' => '4'])
        ->and(AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id)->audienceSettings)->toBe(['minOrders' => 4]);
});

/**
 * Reads the Override Recovery Defaults durations from a rendered sequence page, as a browser would post them.
 */
function overrideDurationFields(string $html): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($doc);
    $fields = [];

    foreach (['abandonedAfterMinutes', 'recoveryWindowMinutes', 'attributionWindowMinutes', 'contactLimitMinutes'] as $name) {
        $input = $xpath->query('//div[@id="ac-overrides"]//input[@name="' . $name . '[value]"]')->item(0);
        $select = $xpath->query('//div[@id="ac-overrides"]//select[@name="' . $name . '[unit]"]')->item(0);
        $selected = $select ? $xpath->query('.//option[@selected]', $select)->item(0) ?? $xpath->query('.//option', $select)->item(0) : null;

        $fields[$name] = [
            'value' => $input?->getAttribute('value') ?? '',
            'placeholder' => $input?->getAttribute('placeholder') ?? '',
            'unit' => $selected?->getAttribute('value') ?? '',
        ];
    }

    return $fields;
}

it('keeps the durations a sequence doesn’t override following the Recovery Defaults', function() {
    // Loaded under the console request, as rendering the page swaps in a web request.
    Craft::$app->getFormatter();

    $settings = AbandonedCart::$plugin->getSettings();
    $settings->abandonedAfterMinutes = 60;
    $settings->recoveryWindowMinutes = 10080;
    $settings->attributionWindowMinutes = 7200;
    $settings->contactLimitMinutes = 10080;

    $sequence = saveSequence();
    $sequences = AbandonedCart::$plugin->getSequences();

    // The durations start blank, with each Recovery Default as the placeholder in its own unit.
    $fields = overrideDurationFields(renderSequenceEditPage($sequence));

    expect($fields)->toBe([
        'abandonedAfterMinutes' => ['value' => '', 'placeholder' => '1', 'unit' => 'hours'],
        'recoveryWindowMinutes' => ['value' => '', 'placeholder' => '7', 'unit' => 'days'],
        'attributionWindowMinutes' => ['value' => '', 'placeholder' => '5', 'unit' => 'days'],
        'contactLimitMinutes' => ['value' => '', 'placeholder' => '7', 'unit' => 'days'],
    ]);

    // Switching on the override to change only the Return Page posts the durations as the page shows them.
    $body = ['overrideDefaults' => '1', 'returnUrl' => 'shop/vip-cart'];

    foreach ($fields as $name => $field) {
        $body[$name] = ['value' => $field['value'], 'unit' => $field['unit']];
    }

    expect(postSequenceForm($sequence, $body)->getStatusCode())->toBe(200);

    $saved = $sequences->getSequenceById($sequence->id);

    expect($saved->returnUrl)->toBe('shop/vip-cart')
        ->and($saved->abandonedAfterMinutes)->toBeNull()
        ->and($saved->recoveryWindowMinutes)->toBeNull()
        ->and($saved->attributionWindowMinutes)->toBeNull()
        ->and($saved->contactLimitMinutes)->toBeNull();

    // Later changes to General Settings still reach the sequence.
    $settings->abandonedAfterMinutes = 180;
    $settings->recoveryWindowMinutes = 20160;

    expect($saved->getAbandonedAfterMinutes())->toBe(180)
        ->and($saved->getRecoveryWindowMinutes())->toBe(20160);

    // A value the admin enters becomes an override, and the other durations stay blank.
    $body['recoveryWindowMinutes'] = ['value' => '10', 'unit' => 'days'];

    expect(postSequenceForm($saved, $body)->getStatusCode())->toBe(200);

    $saved = $sequences->getSequenceById($sequence->id);
    $fields = overrideDurationFields(renderSequenceEditPage($saved));

    expect($saved->recoveryWindowMinutes)->toBe(14400)
        ->and($saved->abandonedAfterMinutes)->toBeNull()
        ->and($fields['recoveryWindowMinutes'])->toBe(['value' => '10', 'placeholder' => '', 'unit' => 'days'])
        ->and($fields['abandonedAfterMinutes'])->toBe(['value' => '', 'placeholder' => '3', 'unit' => 'hours']);
});

it('keeps duration overrides a sequence already stored', function() {
    Craft::$app->getFormatter();

    $sequence = saveSequence(['abandonedAfterMinutes' => 60, 'recoveryWindowMinutes' => 10080, 'attributionWindowMinutes' => 7200, 'contactLimitMinutes' => 10080]);
    $fields = overrideDurationFields(renderSequenceEditPage($sequence));

    expect($fields['abandonedAfterMinutes'])->toMatchArray(['value' => '1', 'unit' => 'hours'])
        ->and($fields['recoveryWindowMinutes'])->toMatchArray(['value' => '7', 'unit' => 'days'])
        ->and($fields['attributionWindowMinutes'])->toMatchArray(['value' => '5', 'unit' => 'days'])
        ->and($fields['contactLimitMinutes'])->toMatchArray(['value' => '7', 'unit' => 'days']);

    $body = ['overrideDefaults' => '1'];

    foreach ($fields as $name => $field) {
        $body[$name] = ['value' => $field['value'], 'unit' => $field['unit']];
    }

    expect(postSequenceForm($sequence, $body)->getStatusCode())->toBe(200);

    $saved = AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id);

    expect([$saved->abandonedAfterMinutes, $saved->recoveryWindowMinutes, $saved->attributionWindowMinutes, $saved->contactLimitMinutes])->toBe([60, 10080, 7200, 10080]);
});

it('only lets admins point a sequence’s return page at an environment variable', function() {
    $sequence = saveSequence(['returnUrl' => 'shop/cart']);
    $sequences = AbandonedCart::$plugin->getSequences();

    foreach (['$CRAFT_DB_PASSWORD', '${CRAFT_SECURITY_KEY}', 'https://example.test/$CRAFT_SECURITY_KEY'] as $returnUrl) {
        $response = postSequenceForm($sequence, ['overrideDefaults' => '1', 'returnUrl' => $returnUrl]);

        expect($response->getStatusCode())->toBe(400)
            ->and($response->data['errors']['returnUrl'] ?? [])->not->toBeEmpty()
            ->and($sequences->getSequenceById($sequence->id)->returnUrl)->toBe('shop/cart');
    }

    $response = postSequenceForm($sequence, ['overrideDefaults' => '1', 'returnUrl' => '$PRIMARY_SITE_URL/thanks'], true);

    expect($response->getStatusCode())->toBe(200)
        ->and($sequences->getSequenceById($sequence->id)->returnUrl)->toBe('$PRIMARY_SITE_URL/thanks');
});

it('lets sequence managers keep, replace or clear a return page an admin set to an environment variable', function() {
    $sequence = saveSequence(['returnUrl' => '$PRIMARY_SITE_URL/thanks']);
    $sequences = AbandonedCart::$plugin->getSequences();

    $kept = postSequenceForm($sequence, ['name' => 'Renamed', 'overrideDefaults' => '1', 'returnUrl' => '$PRIMARY_SITE_URL/thanks']);
    $afterKeep = $sequences->getSequenceById($sequence->id);

    $replaced = postSequenceForm($sequence, ['overrideDefaults' => '1', 'returnUrl' => 'shop/thanks']);
    $afterReplace = $sequences->getSequenceById($sequence->id)->returnUrl;

    $cleared = postSequenceForm($sequence, ['overrideDefaults' => '']);

    expect($kept->getStatusCode())->toBe(200)
        ->and($afterKeep->name)->toBe('Renamed')
        ->and($afterKeep->returnUrl)->toBe('$PRIMARY_SITE_URL/thanks')
        ->and($replaced->getStatusCode())->toBe(200)
        ->and($afterReplace)->toBe('shop/thanks')
        ->and($cleared->getStatusCode())->toBe(200)
        ->and($sequences->getSequenceById($sequence->id)->returnUrl)->toBeNull();
});

/**
 * The settings a sequence's page hands to the email editor.
 */
function sequenceEditorConfig(string $page): array
{
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8"?>' . $page, LIBXML_NOERROR);

    return json_decode((new DOMXPath($document))->evaluate('string(//@data-ac-sequence-editor)'), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The Discount Code menu's options, as the sequence page hands them to the email editor.
 */
function editorDiscountCodes(Sequence $sequence): array
{
    return sequenceEditorConfig(renderSequenceEditPage($sequence))['discountCodes'];
}

it('only registers the Custom Rules builder’s scripts on sequence pages that show the builder', function() {
    // Loaded under the console request, as rendering the page swaps in a web request.
    Craft::$app->getFormatter();

    $sequences = AbandonedCart::$plugin->getSequences();
    $default = $sequences->getFallbackSequence();
    $highValue = saveSequence();
    $failed = [];

    // A failed save shows the page again with the posted values.
    foreach ([$default, $highValue] as $sequence) {
        $posted = $sequences->getSequenceById($sequence->id);
        $posted->recoveryWindowMinutes = 0;

        expect($sequences->saveSequence($posted))->toBeFalse();

        $failed[] = $posted;
    }

    // As an admin, as staff who can only view sequences, and after a failed save.
    foreach ([[$default, true], [$default, false], [$failed[0], true]] as [$sequence, $admin]) {
        expect(renderSequenceEditPage($sequence, $admin, $scripts))->not->toContain('condition-container')
            ->and($scripts)->not->toContain('htmx.')
            ->and($scripts)->not->toContain('menubtn');
    }

    // The builder is on every other sequence's page, hidden until Custom Rules is chosen, so it still needs its scripts.
    foreach ([[$highValue, true], [$highValue, false], [$failed[1], true]] as [$sequence, $admin]) {
        expect(renderSequenceEditPage($sequence, $admin, $scripts))->toContain('condition-container')
            ->and($scripts)->toContain('htmx.process')
            ->and($scripts)->toContain('menubtn');
    }
});

it('only hands the email editor’s preset wording and discount codes to staff who can manage sequences', function() {
    $this->saveCouponDiscount('Staff Only', ['PRIVATE50']);

    $sequence = saveSequence();
    $preset = AbandonedCart::$plugin->getPresets()->getAllPresets()[0];
    $managerPage = renderSequenceEditPage($sequence);
    $readOnlyPage = renderSequenceEditPage($sequence, false);
    $managerConfig = sequenceEditorConfig($managerPage);

    expect(array_column($managerConfig['discountCodes'], 'code'))->toContain('PRIVATE50')
        ->and($managerConfig['starts'])->toHaveKeys(['blank', $preset->handle . ':0'])
        ->and($managerConfig)->toHaveKeys(['testEmail', 'templates'])
        // The page still needs its editor element, which Try It With a Real Cart starts from.
        ->and(sequenceEditorConfig($readOnlyPage))->toHaveKeys(['sequenceId', 'maxEmails', 'abandonedAfter'])
        ->not->toHaveKey('starts')
        ->not->toHaveKey('discountCodes')
        ->not->toHaveKey('templates')
        ->not->toHaveKey('testEmail')
        ->and($readOnlyPage)->toContain('data-ac-cart-tester')
        ->not->toContain('PRIVATE50');
});

it('shows each email’s saved Commerce code with its discount when it’s past the first 500 codes or in different letter case', function() {
    // A generated batch that sorts first fills the menu up to `SAVE10`, so `COMEBACK10` is the 501st code.
    $this->saveCouponDiscount('Black Friday', array_map(fn(int $number) => sprintf('BF%04d', $number), range(1, 499)));
    $this->saveCouponDiscount('Save Ten', ['SAVE10']);
    $this->saveCouponDiscount('Win Back 10%', ['COMEBACK10']);

    // `save10` is how a 4.x upgrade or a preset can store it. Commerce applies it to the `SAVE10` coupon.
    $sequence = saveSequence();

    foreach (['COMEBACK10', 'save10', 'FROM-ANOTHER-PLUGIN', null] as $code) {
        expect(AbandonedCart::$plugin->getEmails()->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Your cart is saved', 'discountCode' => $code])))->toBeTrue();
    }

    $codes = editorDiscountCodes($sequence);
    $positions = array_flip(array_column($codes, 'code'));
    $byCode = array_column($codes, null, 'code');

    expect(craft\commerce\Plugin::getInstance()->getDiscounts()->getDiscountByCode('save10')?->name)->toBe('Save Ten')
        ->and($byCode['COMEBACK10'] ?? null)->toBe(['code' => 'COMEBACK10', 'discount' => 'Win Back 10%', 'enabled' => true])
        ->and($byCode['save10'] ?? null)->toBe(['code' => 'save10', 'discount' => 'Save Ten', 'enabled' => true])
        ->and($byCode['SAVE10'] ?? null)->toBe(['code' => 'SAVE10', 'discount' => 'Save Ten', 'enabled' => true])
        // Typing `SAVE10` in any email commits the first option that matches in any case, so Commerce's spelling comes first.
        ->and($positions['SAVE10'])->toBeLessThan($positions['save10'])
        // A code Commerce doesn't have is left for the editor to label as not found.
        ->and($byCode)->not->toHaveKey('FROM-ANOTHER-PLUGIN')
        ->and($codes)->toHaveCount(502);
});

it('lists Commerce’s spelling of a saved code before its letter case variant when neither is in the first 500 codes', function() {
    $this->saveCouponDiscount('Black Friday', array_map(fn(int $number) => sprintf('BF%04d', $number), range(1, 500)));
    $this->saveCouponDiscount('Win Back 10%', ['COMEBACK10']);

    $sequence = saveSequence();

    expect(AbandonedCart::$plugin->getEmails()->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Your cart is saved', 'discountCode' => 'comeback10'])))->toBeTrue();

    $codes = editorDiscountCodes($sequence);

    expect($codes[0])->toBe(['code' => 'COMEBACK10', 'discount' => 'Win Back 10%', 'enabled' => true])
        ->and(end($codes))->toBe(['code' => 'comeback10', 'discount' => 'Win Back 10%', 'enabled' => true])
        ->and($codes)->toHaveCount(502);
});

it('shows a saved code past the first 500 with the coupon in the same letter case when Commerce also has a case-only duplicate', function() {
    // Commerce's validation refuses a case-only duplicate on MySQL, but a PostgreSQL database can hold one.
    $this->saveCouponDiscount('Save Ten', ['SAVE10']);
    $this->saveCouponDiscount('Autumn Sale', ['AUTUMN-PLACEHOLDER']);
    Db::update(craft\commerce\db\Table::COUPONS, ['code' => 'save10'], ['code' => 'AUTUMN-PLACEHOLDER']);
    $this->saveCouponDiscount('Black Friday', array_map(fn(int $number) => sprintf('BF%04d', $number), range(1, 499)));

    $sequence = saveSequence();

    expect(AbandonedCart::$plugin->getEmails()->saveEmail(new Email(['sequenceId' => $sequence->id, 'subject' => 'Your cart is saved', 'discountCode' => 'SAVE10'])))->toBeTrue();

    $codes = editorDiscountCodes($sequence);

    expect($codes[0])->toBe(['code' => 'SAVE10', 'discount' => 'Save Ten', 'enabled' => true])
        ->and($codes)->toHaveCount(501);
});

it('says a cart from another site doesn’t match because of Sites when trying a real cart', function() {
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();

    // Sites are added as rows and removed afterwards, so the rest of the suite keeps a single-site install.
    $addSite = function(string $name) use ($sites, $primary): int {
        $handle = StringHelper::toCamelCase($name) . StringHelper::randomString(4);

        Db::insert(CraftTable::SITES, [
            'groupId' => $primary->groupId,
            'primary' => false,
            'enabled' => 'true',
            'name' => $name,
            'handle' => $handle,
            'language' => 'fr-FR',
            'hasUrls' => false,
            'sortOrder' => 99,
        ]);

        $sites->refreshSites();

        return (int)(new Query())->select(['id'])->from(CraftTable::SITES)->where(['handle' => $handle])->scalar();
    };

    // Runs Try It With a Real Cart as the sequence page does.
    $tryCart = function(Sequence $sequence, $cart): array {
        $app = Craft::$app;
        $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
        $request->setQueryParams(['sequenceId' => $sequence->id, 'orderId' => $cart->id]);
        $request->getHeaders()->set('Accept', 'application/json');

        $originalRequest = $app->get('request');
        $originalResponse = $app->get('response');

        $app->set('request', $request);
        $app->set('response', new Response());

        try {
            return (new SequencesController('sequences', AbandonedCart::$plugin))->actionTestCart()->data;
        } finally {
            $app->set('request', $originalRequest);
            $app->set('response', $originalResponse);
        }
    };

    $frenchId = $addSite('French');
    $germanId = $addSite('German');

    try {
        $sequences = AbandonedCart::$plugin->getSequences();

        // A $300 cart from the primary site.
        $cart = $this->createCart('english@example.test', $this->createVariant(300));
        $wrongSite = 'Doesn’t match: the cart is from ' . $primary->getName() . ', and this sequence is only for French.';

        $paniers = saveSequence(['name' => 'Paniers FR', 'siteIds' => [$frenchId]]);
        $everyone = saveSequence(['name' => 'Tous les paniers', 'audienceType' => Sequence::AUDIENCE_ALL, 'audienceSettings' => [], 'siteIds' => [$frenchId, $germanId]]);
        $gone = saveSequence(['name' => 'Gone', 'siteIds' => [$germanId + 1000]]);
        $bigger = saveSequence(['name' => 'Bigger', 'audienceSettings' => ['operator' => 'atLeast', 'amount' => 500], 'siteIds' => [$primary->id]]);
        $both = saveSequence(['name' => 'Both', 'siteIds' => [$primary->id, $frenchId]]);

        $fallback = $sequences->getFallbackSequence();
        $fallback->siteIds = [$frenchId];

        expect($sequences->saveSequence($fallback))->toBeTrue();

        expect($tryCart($paniers, $cart))->toBe(['matches' => false, 'message' => $wrongSite])
            ->and($tryCart($everyone, $cart))->toBe(['matches' => false, 'message' => 'Doesn’t match: the cart is from ' . $primary->getName() . ', and this sequence is only for French and German.'])
            ->and($tryCart($fallback, $cart))->toBe(['matches' => false, 'message' => $wrongSite])
            ->and($tryCart($gone, $cart))->toBe(['matches' => false, 'message' => 'Doesn’t match: the cart isn’t from one of the sites this sequence is limited to.'])
            // A cart from one of the sequence's sites is still judged on the audience.
            ->and($tryCart($bigger, $cart))->toBe(['matches' => false, 'message' => 'Doesn’t match: cart total is 500.00 or more.'])
            ->and($tryCart($both, $cart))->toBe(['matches' => true, 'message' => 'Matches: cart total is 200.00 or more.']);
    } finally {
        Db::delete(CraftTable::SITES, ['id' => [$frenchId, $germanId]]);
        $sites->refreshSites();
    }
});

it('doesn’t call an email sent more than 30 days ago “Not sent yet” on the sequence page', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $this->createCart('quiet.sequence@example.test', idleMinutes: 90);

    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);

    [$first, $second] = $sequence->getEmails();
    $before = sequencePageEmailStats($sequence);

    // The sequence has since gone quiet: its only send is now older than the page's 30-day window.
    Db::update(Table::ATTEMPTS, ['sentAt' => Db::prepareDateForDb(new DateTime('-31 days'))], ['emailId' => $first->id, 'status' => 'sent'], [], false);

    $after = sequencePageEmailStats($sequence);

    expect($before[$first->id])->toEndWith('clicked')
        ->and($before[$second->id])->toBe('Not sent yet')
        ->and($after[$first->id])->toBe('None sent in the last 30 days')
        ->and($after[$second->id])->toBe('Not sent yet');
});

it('only says “No carts yet” in the Sequences list for a sequence that has never had a cart', function() {
    $quiet = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
    $unused = $this->turnOn(saveSequence());
    $off = saveSequence(['name' => 'Winter Sale Follow-Up']);
    $this->createCart('quiet.list@example.test', idleMinutes: 90);

    expect(AbandonedCart::$plugin->getRecoveries()->run())->toMatchArray(['enrolled' => 1, 'sent' => 1]);

    $before = sequenceListStats();

    // The sequence has since gone quiet: its only cart is now older than the list's 30-day window.
    Db::update(Table::RECOVERIES, ['abandonedAt' => Db::prepareDateForDb(new DateTime('-31 days'))], ['sequenceId' => $quiet->id], [], false);

    $after = sequenceListStats();

    expect($before[$quiet->id])->toEndWith('recovered')
        ->and($before[$unused->id])->toBe('No carts yet')
        ->and($before[$off->id])->toBe('Off')
        ->and($after[$quiet->id])->toBe('No carts in the last 30 days')
        ->and($after[$unused->id])->toBe('No carts yet')
        ->and($after[$off->id])->toBe('Off');

    // Once it's off, the row still has to know about the older cart, for when it's switched on again in the list.
    $quiet->enabled = false;
    expect(AbandonedCart::$plugin->getSequences()->saveSequence($quiet))->toBeTrue();
    $switched = sequenceListStats(true);

    expect($switched[$quiet->id])->toBe('No carts in the last 30 days')
        ->and($switched[$unused->id])->toBe('Off')
        ->and($switched[$off->id])->toBe('No carts yet');
});

/**
 * Saves Lightswitch fields in a tab of their own on the order field layout, as Commerce's Order Fields settings do,
 * so Custom Rules can use them.
 */
function orderLightswitchFields(array $names): array
{
    $fields = array_map(static function(string $name): Lightswitch {
        $field = new Lightswitch(['name' => $name, 'handle' => 'customRules' . StringHelper::randomString(6)]);
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

        return $field;
    }, $names);

    $layout = Craft::$app->getFields()->getLayoutByType(Order::class);
    $elements = array_map(static fn(Lightswitch $field): CustomField => new CustomField($field, ['uid' => StringHelper::UUID()]), $fields);
    $layout->setTabs(array_merge($layout->getTabs(), [new FieldLayoutTab(['name' => 'Custom Rules', 'layout' => $layout, 'elements' => $elements])]));
    expect(Craft::$app->getFields()->saveLayout($layout, false))->toBeTrue();

    return $fields;
}

/**
 * Takes a field off the order field layout, as saving Commerce's Order Fields settings without it does.
 */
function removeFromOrderLayout(Lightswitch $field): void
{
    $layout = Craft::$app->getFields()->getLayoutByType(Order::class);

    foreach ($layout->getTabs() as $tab) {
        $tab->setElements(array_values(array_filter($tab->getElements(), static fn($element): bool => !$element instanceof CustomField || $element->getFieldUid() !== $field->uid)));
    }

    expect(Craft::$app->getFields()->saveLayout($layout, false))->toBeTrue();
}

/**
 * A Custom Rules sequence with the rule "`$field` is on", saved as the sequence editor saves the rule builder. The
 * builder posts the field's layout element UID with the rule, while rules saved before Craft added it have only the
 * field UID. Craft looks a missing field up differently for each, so `$withLayoutElement` picks one.
 */
function tradeRulesSequence(Lightswitch $field, array $extraRules = [], bool $withLayoutElement = true, array $loadedRules = []): Sequence
{
    $rule = ['class' => LightswitchFieldConditionRule::class, 'uid' => StringHelper::UUID(), 'value' => true, 'fieldUid' => $field->uid];

    if ($withLayoutElement) {
        $layoutField = array_values(array_filter(Craft::$app->getFields()->getLayoutByType(Order::class)->getCustomFields(), static fn($layoutField): bool => $layoutField->uid === $field->uid))[0] ?? null;

        expect($layoutField)->not->toBeNull();

        $rule['layoutElementUid'] = $layoutField->layoutElement->uid;
    }

    $condition = AbandonedCart::$plugin->getAudiences()->createOrderCondition([
        'conditionRules' => array_merge([$rule], $loadedRules),
    ]);

    expect($condition->getConditionRules())->toHaveCount(1 + count($loadedRules));

    $config = $condition->getConfig();
    $config['conditionRules'] = array_merge($config['conditionRules'], $extraRules);

    if ($withLayoutElement) {
        expect($config['conditionRules'][0]['layoutElementUid'] ?? null)->toBe($rule['layoutElementUid']);
    }

    return saveSequence(['name' => 'Trade Customers', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $config]]);
}

/**
 * System Status's Custom Rules check as an admin sees it, or null when it isn't listed.
 */
function customRulesCheck(): ?array
{
    $app = Craft::$app;
    $user = new User(['username' => 'system-status-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalIdentity = $app->getUser()->getIdentity();
    $app->getUser()->setIdentity($user);

    try {
        $checks = (new SystemStatusController('system-status', AbandonedCart::$plugin))->getChecks();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
    }

    return array_values(array_filter($checks, static fn(array $check): bool => $check['label'] === 'Custom Rules'))[0] ?? null;
}

function enrolledSequenceId(Order $cart): ?int
{
    $sequenceId = (new Query())->from(Table::RECOVERIES)->select(['sequenceId'])->where(['orderId' => $cart->id])->scalar();

    return $sequenceId ? (int)$sequenceId : null;
}

it('matches no carts with a Custom Rules sequence whose order field was taken off the order field layout', function() {
    $this->forgetFieldLayouts();

    try {
        [$trade] = orderLightswitchFields(['Trade Account']);
        $sequence = $this->turnOn(tradeRulesSequence($trade));
        $fallback = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $audiences = AbandonedCart::$plugin->getAudiences();

        $ordinary = $this->createCart('ordinary.customer@example.test');
        $tradeCart = $this->createCart('trade.customer@example.test');
        $tradeCart->setFieldValue($trade->handle, true);
        expect(Craft::$app->getElements()->saveElement($tradeCart, false))->toBeTrue();
        $this->backdateCart($tradeCart, 120);

        // While the field is on the layout, the rule decides.
        expect($audiences->matches($sequence, $ordinary))->toBeFalse()
            ->and($audiences->matches($sequence, $tradeCart))->toBeTrue();

        removeFromOrderLayout($trade);
        $this->forgetFieldLayouts();

        // Craft no longer loads the rule. The sequence matches nothing rather than every cart, so carts go on to the
        // sequences below it.
        expect($audiences->matches($sequence, $ordinary))->toBeFalse()
            ->and($audiences->matches($sequence, Order::find()->id($tradeCart->id)->status(null)->one()))->toBeFalse()
            ->and(tryRealCart($sequence, $ordinary))->toBe(['matches' => false, 'message' => 'Doesn’t match: one of this sequence’s saved rules can’t be loaded, so it matches no carts.']);

        AbandonedCart::$plugin->getRecoveries()->run();

        expect(enrolledSequenceId($ordinary))->toBe($fallback->id)
            ->and(enrolledSequenceId($tradeCart))->toBe($fallback->id);

        // Staff can see why on the sequence page and in System Status.
        $check = customRulesCheck();

        expect($audiences->countUnloadableRules($sequence))->toBe(1)
            ->and(renderSequenceEditPage($sequence))->toContain('One of this sequence’s saved rules can’t be loaded')
            ->and($check)->not->toBeNull()
            ->and($check['status'])->toBe(SystemStatusController::STATUS_ATTENTION)
            ->and($check['message'])->toContain('Trade Customers has a rule that can’t be loaded, so it matches no carts.')
            ->and($check['action']['url'] ?? null)->toBe($sequence->getCpEditUrl());
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('matches no carts with a Custom Rules sequence whose order field is gone while another field of its type remains', function() {
    $this->forgetFieldLayouts();

    try {
        // Another Lightswitch field keeps the rule's type selectable, so Craft still loads the rule, and on its own
        // the rule would pass every order once its field is gone. Craft looks the field up by its layout element
        // when the rule has one, as the builder saves it, and by the field alone otherwise.
        [$trade] = orderLightswitchFields(['Trade Account', 'Gift Wrap']);
        $sequence = tradeRulesSequence($trade);
        $fieldOnly = tradeRulesSequence($trade, [], false);
        $audiences = AbandonedCart::$plugin->getAudiences();
        $ordinary = $this->createCart('ordinary.customer@example.test');

        expect($audiences->matches($sequence, $ordinary))->toBeFalse()
            ->and($audiences->matches($fieldOnly, $ordinary))->toBeFalse();

        removeFromOrderLayout($trade);
        $this->forgetFieldLayouts();

        expect($audiences->createOrderCondition($sequence->audienceSettings['condition'])->getConditionRules())->toHaveCount(1)
            ->and($audiences->matches($sequence, $ordinary))->toBeFalse()
            ->and($audiences->countUnloadableRules($sequence))->toBe(1)
            ->and($audiences->matches($fieldOnly, $ordinary))->toBeFalse()
            ->and($audiences->countUnloadableRules($fieldOnly))->toBe(1);
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('matches no carts with a Custom Rules sequence with a rule from a plugin that’s been removed', function() {
    $this->forgetFieldLayouts();

    try {
        [$trade] = orderLightswitchFields(['Trade Account']);
        $sequence = tradeRulesSequence($trade, [['class' => 'acme\\loyalty\\conditions\\LoyaltyTierConditionRule', 'uid' => StringHelper::UUID(), 'value' => 'gold']]);
        $audiences = AbandonedCart::$plugin->getAudiences();

        $tradeCart = $this->createCart('trade.customer@example.test');
        $tradeCart->setFieldValue($trade->handle, true);
        expect(Craft::$app->getElements()->saveElement($tradeCart, false))->toBeTrue();

        // The cart passes the rule that still loads, but the dropped rule would have narrowed the audience further.
        expect($audiences->matches($sequence, $tradeCart))->toBeFalse()
            ->and($audiences->countUnloadableRules($sequence))->toBe(1);
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('keeps Custom Rules sequences whose rules all load matching as before, with no warning', function() {
    $this->forgetFieldLayouts();

    try {
        // A field rule alongside a Commerce rule that isn't for a field, so the check is shown not to flag rules that
        // load fine.
        [$trade] = orderLightswitchFields(['Trade Account']);
        $tradeSequence = $this->turnOn(tradeRulesSequence($trade, [], true, [['class' => TotalPriceConditionRule::class, 'uid' => StringHelper::UUID(), 'operator' => '>=', 'value' => '40']]));
        $everyCart = $this->turnOn(saveSequence(['name' => 'No Rules Yet', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => AbandonedCart::$plugin->getAudiences()->createOrderCondition()->getConfig()]]));
        $audiences = AbandonedCart::$plugin->getAudiences();
        $ordinary = $this->createCart('ordinary.customer@example.test', qty: 2);

        $variant = $this->createVariant(25);
        $smallTrade = $this->createCart('small.trade@example.test', $variant);
        $bigTrade = $this->createCart('big.trade@example.test', $variant, 2);

        foreach ([$smallTrade, $bigTrade] as $cart) {
            $cart->setFieldValue($trade->handle, true);
            expect(Craft::$app->getElements()->saveElement($cart, false))->toBeTrue();
        }

        expect(array_map(static fn($rule): string => $rule::class, $audiences->createOrderCondition($tradeSequence->audienceSettings['condition'])->getConditionRules()))
            ->toBe([LightswitchFieldConditionRule::class, TotalPriceConditionRule::class]);

        // Both rules decide, and a rule set with no rules matches every cart, as documented.
        expect($audiences->matches($tradeSequence, $ordinary))->toBeFalse()
            ->and($audiences->matches($tradeSequence, $smallTrade))->toBeFalse()
            ->and($audiences->matches($tradeSequence, $bigTrade))->toBeTrue()
            ->and($audiences->matches($everyCart, $ordinary))->toBeTrue()
            ->and($audiences->countUnloadableRules($tradeSequence))->toBe(0)
            ->and($audiences->countUnloadableRules($everyCart))->toBe(0)
            ->and(renderSequenceEditPage($tradeSequence))->not->toContain('can’t be loaded')
            ->and(customRulesCheck())->toBeNull();
    } finally {
        $this->forgetFieldLayouts();
    }
});

/**
 * A Custom Rules sequence with the given rules, stored as its page stores them.
 */
function choiceRulesSequence(array ...$rules): Sequence
{
    $condition = AbandonedCart::$plugin->getAudiences()->createOrderCondition([
        'conditionRules' => array_map(static fn(array $rule): array => $rule + ['uid' => StringHelper::UUID()], $rules),
    ]);

    expect($condition->getConditionRules())->toHaveCount(count($rules));

    $sequence = saveSequence(['name' => 'Trade Customers', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $condition->getConfig()]]);

    return AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id);
}

/**
 * Saves a Custom Rules sequence with a new name, and returns the sequence as it's stored and the notice. `$fields` has
 * each rule still on the page, by position, with the fields staff see in it. The rest of a rule is posted as the
 * builder posts it, with the rule as it was in `type`. A field with nothing chosen posts an empty string.
 */
function renameWithRules(Sequence $sequence, array $fields): array
{
    $rules = $sequence->audienceSettings['condition']['conditionRules'];
    $posted = [];

    foreach ($fields as $index => $field) {
        $rule = $rules[$index];
        $posted[$index + 1] = $field + ['uid' => $rule['uid'], 'class' => $rule['class'], 'type' => Json::encode($rule), 'operator' => $rule['operator'] ?? ''];
    }

    $response = postSequenceForm($sequence, ['name' => 'Renamed', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => ['conditionRules' => $posted]]]);
    $saved = AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id);

    expect($response->getStatusCode())->toBe(200)
        ->and($saved->name)->toBe('Renamed');

    return [$saved, $response->data['message']];
}

function customerRule(User $customer, string $operator = 'in'): array
{
    return ['class' => CustomerConditionRule::class, 'operator' => $operator, 'values' => [(string)$customer->id]];
}

/**
 * Adds a field to the order field layout, and returns what a rule for it needs.
 */
function orderFieldForRule(Field $field): array
{
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));

    $layout = Craft::$app->getFields()->getLayoutByType(Order::class);
    $element = new CustomField($field, ['uid' => StringHelper::UUID()]);
    $layout->setTabs(array_merge($layout->getTabs(), [new FieldLayoutTab(['name' => 'Custom Rules', 'layout' => $layout, 'elements' => [$element]])]));

    expect(Craft::$app->getFields()->saveLayout($layout, false))->toBeTrue();

    return ['fieldUid' => $field->uid, 'layoutElementUid' => $element->uid];
}

it('keeps a Custom Rules rule whose choice is gone when the sequence is renamed, and says so', function(string $kind) {
    $this->forgetFieldLayouts();
    $commerce = Commerce::getInstance();
    $elements = Craft::$app->getElements();
    $suffix = strtolower(StringHelper::randomString(8));
    $customer = Craft::$app->getUsers()->ensureUserByEmail($suffix . '@example.test');

    // The Order Site rule lists Craft's sites, which reads this property in the control panel. The console test app's
    // user doesn't have it.
    $originalUser = Craft::$app->get('user');
    Craft::$app->set('user', new class() extends craft\console\User {
        public string $idParam = '__id';
    });

    try {
        // Each has a rule, its label, and the housekeeping that takes its choice away.
        [$rule, $label, $takeAway] = match ($kind) {
            'customer' => [customerRule($customer), 'Customer', fn(): bool => $elements->deleteElement($customer)],
            'deleted shipping method', 'shipping method with a new handle' => (function() use ($kind, $commerce, $suffix): array {
                $method = new ShippingMethod(['name' => 'Courier', 'handle' => 'courier' . $suffix, 'enabled' => true, 'storeId' => $commerce->getStores()->getPrimaryStore()->id]);
                expect($commerce->getShippingMethods()->saveShippingMethod($method))->toBeTrue(json_encode($method->getErrors()));

                return [['class' => ShippingMethodConditionRule::class, 'operator' => 'in', 'values' => [$method->handle]], 'Shipping Method', function() use ($kind, $commerce, $method): bool {
                    if ($kind === 'deleted shipping method') {
                        return $commerce->getShippingMethods()->deleteShippingMethodById($method->id);
                    }

                    $method = $commerce->getShippingMethods()->getShippingMethodById($method->id);
                    $method->handle .= 'New';

                    return $commerce->getShippingMethods()->saveShippingMethod($method);
                }];
            })(),
            'order site' => (function() use ($commerce, $suffix): array {
                $site = new Site(['groupId' => Craft::$app->getSites()->getPrimarySite()->groupId, 'name' => 'Outlet', 'handle' => 'outlet' . $suffix, 'language' => 'en-US', 'primary' => false, 'hasUrls' => true, 'baseUrl' => 'https://outlet.example.test/']);
                expect(Craft::$app->getSites()->saveSite($site))->toBeTrue(json_encode($site->getErrors()));

                // Commerce remembers which sites have a store from before this one was added, and Commerce 5.0.0 can’t delete a site
                // it doesn’t know.
                (new ReflectionProperty($commerce->getStores(), '_allSiteStores'))->setValue($commerce->getStores(), null);

                return [['class' => OrderSiteConditionRule::class, 'operator' => 'in', 'values' => [(string)$site->id]], 'Order Site', fn(): bool => Craft::$app->getSites()->deleteSiteById($site->id)];
            })(),
            'payment gateway' => (function() use ($commerce, $suffix): array {
                // Commerce added this rule in 5.3, at first with a single menu, which posts another gateway instead.
                if (!method_exists(PaymentGatewayConditionRule::class, 'getValues')) {
                    $this->markTestSkipped('This Commerce version has no list of gateways to choose from.');
                }

                $gateways = $commerce->getGateways();
                expect($gateways->saveGateway($gateways->createGateway(['type' => Dummy::class, 'name' => 'Invoice', 'handle' => 'invoice' . $suffix])))->toBeTrue();
                $gateway = $gateways->getGatewayByHandle('invoice' . $suffix);

                return [['class' => PaymentGatewayConditionRule::class, 'operator' => 'in', 'values' => [$gateway->uid]], 'Payment Gateway', fn(): bool => $gateways->archiveGatewayById($gateway->id)];
            })(),
            'contains all purchasables' => (function() use ($elements): array {
                if (!class_exists(ContainsPurchasablesConditionRule::class)) {
                    $this->markTestSkipped('This Commerce version doesn’t have the rule.');
                }

                $variant = $this->createVariant();

                return [['class' => ContainsPurchasablesConditionRule::class, 'elementIds' => [$variant->id], 'purchasableType' => Variant::class, 'match' => 'all'], 'Contains Purchasables', fn(): bool => $elements->deleteElement(Product::find()->id($variant->getPrimaryOwnerId())->status(null)->one())];
            })(),
            'dropdown option' => (function() use ($suffix): array {
                $retail = ['label' => 'Retail', 'value' => 'retail', 'default' => false];
                $field = new Dropdown(['name' => 'Account Type', 'handle' => 'accountType' . $suffix, 'options' => [$retail, ['label' => 'Trade', 'value' => 'trade', 'default' => false]]]);

                return [['class' => OptionsFieldConditionRule::class, 'operator' => 'in', 'values' => ['trade']] + orderFieldForRule($field), 'Account Type', function() use ($field, $retail): bool {
                    $field = Craft::$app->getFields()->getFieldById($field->id);
                    $field->options = [$retail];
                    $saved = Craft::$app->getFields()->saveField($field);
                    $this->forgetFieldLayouts();

                    return $saved;
                }];
            })(),
            'related element' => [['class' => RelationalFieldConditionRule::class, 'operator' => 'relatedTo', 'elementIds' => [$customer->id]] + orderFieldForRule(new Users(['name' => 'Sales Rep', 'handle' => 'salesRep' . $suffix])), 'Sales Rep', fn(): bool => $elements->deleteElement($customer)],
        };
        $audiences = AbandonedCart::$plugin->getAudiences();
        $sequence = choiceRulesSequence($rule);
        $cart = $this->createCart('browsing@example.test');
        $warning = 'The ' . $label . ' rule looks for something that’s been deleted or changed';

        expect($audiences->matches($sequence, $cart))->toBeFalse()
            ->and(renderSequenceEditPage($sequence))->not->toContain($warning)
            ->and($takeAway())->toBeTrue();

        [$saved, $message] = renameWithRules($sequence, [[isset($rule['values']) ? 'values' : 'elementIds' => '']]);

        expect($audiences->matches($saved, Order::find()->id($cart->id)->status(null)->one()))->toBeFalse()
            ->and($saved->audienceSettings)->toEqual($sequence->audienceSettings)
            ->and($message)->toBe('Sequence saved. The ' . $label . ' rule was kept as it was, because nothing was chosen for it. Remove it if you don’t need it.')
            ->and(renderSequenceEditPage($saved))->toContain($warning)->toContain('Saving keeps the rule as it was')
            ->and(renderSequenceEditPage($saved, false))->toContain($warning)->not->toContain('Saving keeps the rule as it was');
    } finally {
        Craft::$app->set('user', $originalUser);
        $this->forgetFieldLayouts();

        // Craft and Commerce would still have these in memory after the rollback, so later tests would find them.
        if ($site = Craft::$app->getSites()->getSiteByHandle('outlet' . $suffix, true)) {
            Craft::$app->getSites()->deleteSiteById($site->id);
        }

        (new ReflectionProperty($commerce->getStores(), '_allSiteStores'))->setValue($commerce->getStores(), null);

        if ($gateway = $commerce->getGateways()->getGatewayByHandle('invoice' . $suffix)) {
            $commerce->getGateways()->archiveGatewayById($gateway->id);
        }

        foreach ($commerce->getShippingMethods()->getAllShippingMethods()->whereIn('handle', ['courier' . $suffix, 'courier' . $suffix . 'New']) as $method) {
            $commerce->getShippingMethods()->deleteShippingMethodById($method->id);
        }
    }
})->with(['customer', 'deleted shipping method', 'shipping method with a new handle', 'order site', 'payment gateway', 'contains all purchasables', 'dropdown option', 'related element']);

it('keeps a Custom Rules rule whose choice staff cleared, along with a rule that can’t be loaded, and says so', function() {
    $this->forgetFieldLayouts();

    try {
        [$trade] = orderLightswitchFields(['Trade Account']);
        $sequence = choiceRulesSequence(
            customerRule(Craft::$app->getUsers()->ensureUserByEmail('trade@example.test')),
            ['class' => TotalPriceConditionRule::class, 'operator' => '>=', 'value' => '40'],
            ['class' => LightswitchFieldConditionRule::class, 'value' => true, 'fieldUid' => $trade->uid],
        );
        $stored = $sequence->audienceSettings['condition']['conditionRules'];

        removeFromOrderLayout($trade);
        $this->forgetFieldLayouts();

        // Changing "is one of" to "is not one of" as well still chooses nothing.
        foreach (['in', 'ni'] as $operator) {
            [$saved, $message] = renameWithRules($sequence, [['operator' => $operator, 'values' => ''], ['value' => '20']]);
            $rules = $saved->audienceSettings['condition']['conditionRules'];

            // The Total Price rule's change is still saved.
            expect($rules)->toHaveCount(3)
                ->and($rules[0])->toEqual($stored[0])
                ->and((float)$rules[1]['value'])->toBe(20.0)
                ->and($rules[2])->toEqual($stored[2])
                ->and($message)->toBe('Sequence saved, keeping the rule that can’t be loaded. The Customer rule was kept as it was, because nothing was chosen for it. Remove it if you don’t need it.');
        }
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('saves another choice for a Custom Rules rule, or its removal, once its choice is gone', function() {
    $users = Craft::$app->getUsers();
    $gone = $users->ensureUserByEmail('trade@example.test');
    $other = $users->ensureUserByEmail('second@example.test');
    $sequence = choiceRulesSequence(customerRule($gone));
    Craft::$app->getElements()->deleteElement($gone);

    [$changed, $message] = renameWithRules($sequence, [['values' => [(string)$other->id]]]);

    expect($changed->audienceSettings['condition']['conditionRules'][0]['values'])->toBe([(string)$other->id])
        ->and($message)->toBe('Sequence saved.');

    // Switching the rule to another type keeps its `uid`, so it mustn't bring the old rule back.
    [$switched, $message] = renameWithRules($sequence, [['type' => Json::encode(['class' => ShippingMethodConditionRule::class]), 'values' => '']]);

    expect($switched->audienceSettings['condition']['conditionRules'][0]['class'])->toBe(ShippingMethodConditionRule::class)
        ->and($message)->toBe('Sequence saved.');

    [$removed, $message] = renameWithRules($sequence, []);

    expect($removed->audienceSettings['condition']['conditionRules'])->toBe([])
        ->and($message)->toBe('Sequence saved.');
});

it('leaves an “is not one of” rule and a rule with nothing chosen matching the same carts', function(string $operator) {
    $gone = Craft::$app->getUsers()->ensureUserByEmail('trade@example.test');
    $sequence = choiceRulesSequence($operator === 'ni' ? customerRule($gone, 'ni') : ['values' => []] + customerRule($gone));
    $cart = $this->createCart('browsing@example.test');
    Craft::$app->getElements()->deleteElement($gone);

    expect(AbandonedCart::$plugin->getAudiences()->matches($sequence, $cart))->toBeTrue()
        ->and(renderSequenceEditPage($sequence))->not->toContain('looks for something that’s been deleted or changed');

    [$saved, $message] = renameWithRules($sequence, [['values' => '']]);

    expect(AbandonedCart::$plugin->getAudiences()->matches($saved, $cart))->toBeTrue()
        ->and($saved->audienceSettings['condition']['conditionRules'][0]['values'])->toBe([])
        ->and($message)->toBe('Sequence saved.');
})->with(['ni', 'in']);

it('keeps the saved rules that can’t be loaded when a Custom Rules sequence is saved from its page, and saves everything else', function() {
    $this->forgetFieldLayouts();

    try {
        [$trade, $giftWrap] = orderLightswitchFields(['Trade Account', 'Gift Wrap']);
        $sequence = $this->turnOn(tradeRulesSequence($trade));
        $sequences = AbandonedCart::$plugin->getSequences();
        $saved = $sequences->getSequenceById($sequence->id)->audienceSettings;
        $tradeRuleUid = $saved['condition']['conditionRules'][0]['uid'];
        $audiences = AbandonedCart::$plugin->getAudiences();
        $ordinary = $this->createCart('ordinary.customer@example.test');

        removeFromOrderLayout($trade);
        $this->forgetFieldLayouts();

        // The builder can't show the rule, so renaming the sequence and switching it off on its page posts no rules.
        $emptyRules = $audiences->createOrderCondition()->getConfig();
        $kept = postSequenceForm($sequence, ['name' => 'Trade Customers (renamed)', 'enabled' => '', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $emptyRules]]);
        $afterKeep = $sequences->getSequenceById($sequence->id);

        expect($kept->getStatusCode())->toBe(200)
            ->and($kept->data['message'] ?? null)->toBe('Sequence saved, keeping the rule that can’t be loaded.')
            ->and($afterKeep->name)->toBe('Trade Customers (renamed)')
            ->and($afterKeep->enabled)->toBeFalse()
            ->and($afterKeep->audienceType)->toBe(Sequence::AUDIENCE_CUSTOM)
            ->and($afterKeep->audienceSettings)->toBe($saved)
            ->and($audiences->countUnloadableRules($afterKeep))->toBe(1)
            ->and($audiences->matches($afterKeep, $ordinary))->toBeFalse();

        // The page still warns, and says saving keeps the rule.
        $page = renderSequenceEditPage($afterKeep);

        expect($page)->toContain('One of this sequence’s saved rules can’t be loaded')
            ->and($page)->toContain('Saving keeps it, along with any rules shown, so you can still change other settings, such as switching the sequence off.')
            ->and($page)->not->toContain('All Carts if');

        // Adding a rule that loads keeps the rule that can't be loaded with it, so the sequence still matches nothing.
        $giftWrapRules = $audiences->createOrderCondition(['conditionRules' => [['class' => LightswitchFieldConditionRule::class, 'uid' => StringHelper::UUID(), 'value' => true, 'fieldUid' => $giftWrap->uid]]])->getConfig();
        $added = postSequenceForm($sequence, ['audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $giftWrapRules]]);
        $afterAdd = $sequences->getSequenceById($sequence->id);
        $giftWrapCart = $this->createCart('gift.wrap@example.test');
        $giftWrapCart->setFieldValue($giftWrap->handle, true);
        expect(Craft::$app->getElements()->saveElement($giftWrapCart, false))->toBeTrue();

        expect($added->getStatusCode())->toBe(200)
            ->and($added->data['message'] ?? null)->toBe('Sequence saved, keeping the rule that can’t be loaded.')
            ->and(array_column($afterAdd->audienceSettings['condition']['conditionRules'] ?? [], 'fieldUid'))->toBe([$giftWrap->uid, $trade->uid])
            ->and(array_column($afterAdd->audienceSettings['condition']['conditionRules'] ?? [], 'uid'))->toContain($tradeRuleUid)
            ->and($audiences->countUnloadableRules($afterAdd))->toBe(1)
            ->and($audiences->matches($afterAdd, $giftWrapCart))->toBeFalse();

        // A sequence whose rules all load can still be saved with no rules, which matches every cart as documented,
        // and nothing is kept.
        $intact = saveSequence(['name' => 'Intact Rules', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $giftWrapRules]]);
        $cleared = postSequenceForm($intact, ['audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $emptyRules]]);

        expect($cleared->getStatusCode())->toBe(200)
            ->and($cleared->data['message'] ?? null)->toBe('Sequence saved.')
            ->and($sequences->getSequenceById($intact->id)->audienceSettings['condition']['conditionRules'] ?? [])->toBe([])
            ->and($audiences->matches($sequences->getSequenceById($intact->id), $ordinary))->toBeTrue();

        // Choosing another audience replaces every saved rule, as staff chose it. Custom Rules chosen again after
        // that starts from the rules posted.
        $allCarts = postSequenceForm($sequence, ['audienceType' => Sequence::AUDIENCE_ALL]);

        expect($allCarts->getStatusCode())->toBe(200)
            ->and($allCarts->data['message'] ?? null)->toBe('Sequence saved.')
            ->and($sequences->getSequenceById($sequence->id)->audienceType)->toBe(Sequence::AUDIENCE_ALL);

        $restarted = postSequenceForm($sequence, ['audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $giftWrapRules]]);
        $afterRestart = $sequences->getSequenceById($sequence->id);

        expect($restarted->data['message'] ?? null)->toBe('Sequence saved.')
            ->and(array_column($afterRestart->audienceSettings['condition']['conditionRules'] ?? [], 'fieldUid'))->toBe([$giftWrap->uid])
            ->and($audiences->countUnloadableRules($afterRestart))->toBe(0)
            ->and($audiences->matches($afterRestart, $giftWrapCart))->toBeTrue();
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('keeps a rule that can’t be loaded when a Custom Rules sequence is saved with only the rules its page shows', function() {
    $this->forgetFieldLayouts();

    try {
        // A Trade account rule alongside a Total price rule. Once the field is gone, the page shows only the Total
        // price rule, so saving it posts that rule alone, which on its own would let every cart of 40 or more in.
        [$trade] = orderLightswitchFields(['Trade Account']);
        $sequence = $this->turnOn(tradeRulesSequence($trade, [], true, [['class' => TotalPriceConditionRule::class, 'uid' => StringHelper::UUID(), 'operator' => '>=', 'value' => '40']]));
        $sequences = AbandonedCart::$plugin->getSequences();
        $audiences = AbandonedCart::$plugin->getAudiences();
        $storedUids = array_column($sequence->audienceSettings['condition']['conditionRules'], 'uid');
        $bigCart = $this->createCart('big.cart@example.test', $this->createVariant(25), 2);

        removeFromOrderLayout($trade);
        $this->forgetFieldLayouts();

        $shown = $audiences->createOrderCondition($sequence->audienceSettings['condition']);

        expect(array_map(static fn($rule): string => $rule::class, $shown->getConditionRules()))->toBe([TotalPriceConditionRule::class]);

        $response = postSequenceForm($sequence, ['name' => 'Trade Customers', 'audienceType' => Sequence::AUDIENCE_CUSTOM, 'audienceSettings' => ['condition' => $shown->getConfig()]]);
        $after = $sequences->getSequenceById($sequence->id);
        $check = customRulesCheck();

        expect($response->getStatusCode())->toBe(200)
            ->and($response->data['message'] ?? null)->toBe('Sequence saved, keeping the rule that can’t be loaded.')
            ->and(array_column($after->audienceSettings['condition']['conditionRules'] ?? [], 'uid'))->toEqualCanonicalizing($storedUids)
            ->and(array_column($after->audienceSettings['condition']['conditionRules'] ?? [], 'fieldUid'))->toContain($trade->uid)
            ->and($audiences->countUnloadableRules($after))->toBe(1)
            ->and($audiences->matches($after, $bigCart))->toBeFalse()
            ->and(renderSequenceEditPage($after))->toContain('One of this sequence’s saved rules can’t be loaded')
            ->and($check)->not->toBeNull()
            ->and($check['message'])->toContain('Trade Customers has a rule that can’t be loaded');
    } finally {
        $this->forgetFieldLayouts();
    }
});

it('keeps the settings of an audience a module registers when the sequence page is saved', function() {
    $audiences = new Audiences();
    $audiences->on(Audiences::EVENT_REGISTER_AUDIENCES, function(RegisterAudiencesEvent $event) {
        $event->audiences['userGroup'] = ['label' => 'User Group', 'description' => 'Customers in a group'];
    });
    $original = AbandonedCart::$plugin->getAudiences();
    AbandonedCart::$plugin->set('audiences', $audiences);
    $sequences = AbandonedCart::$plugin->getSequences();

    try {
        // As a preset would create it. The page posts the audience type but no settings for it.
        $wholesale = saveSequence(['name' => 'Wholesale', 'audienceType' => 'userGroup', 'audienceSettings' => ['group' => 'wholesale']]);
        $renamed = postSequenceForm($wholesale, ['name' => 'Wholesale Carts', 'enabled' => '1', 'audienceType' => 'userGroup']);
        $kept = $sequences->getSequenceById($wholesale->id);

        // Anything a plugin's own fields post goes over the saved settings.
        $trade = saveSequence(['name' => 'Trade', 'audienceType' => 'userGroup', 'audienceSettings' => ['group' => 'wholesale', 'minSpend' => 100]]);
        postSequenceForm($trade, ['audienceType' => 'userGroup', 'audienceSettings' => ['group' => 'trade']]);
        $merged = $sequences->getSequenceById($trade->id);

        // Choosing it in place of another audience doesn't carry the other audience's settings over.
        $cartValue = saveSequence(['name' => 'Was Cart Value']);
        $switched = postSequenceForm($cartValue, ['audienceType' => 'userGroup']);
        $chosen = $sequences->getSequenceById($cartValue->id);
    } finally {
        AbandonedCart::$plugin->set('audiences', $original);
    }

    expect($renamed->getStatusCode())->toBe(200)
        ->and($kept->name)->toBe('Wholesale Carts')
        ->and($kept->enabled)->toBeTrue()
        ->and($kept->audienceSettings)->toBe(['group' => 'wholesale'])
        ->and($merged->audienceSettings)->toBe(['group' => 'trade', 'minSpend' => 100])
        ->and($switched->getStatusCode())->toBe(200)
        ->and($chosen->audienceType)->toBe('userGroup')
        ->and($chosen->audienceSettings)->toBe([]);
});
