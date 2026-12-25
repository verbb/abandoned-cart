<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\RegisterAudiencesEvent;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Audiences;

use craft\base\ModelInterface;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

use yii\base\Model;
use yii\web\Response as YiiResponse;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Keeps the sequence that couldn't be saved, which Craft passes on to `actionEdit()`. The console test app has no session
 * for the notice that goes with it.
 */
class UnavailableAudienceController extends SequencesController
{
    public ?Model $failed = null;

    public function asModelFailure(Model|ModelInterface $model, ?string $message = null, ?string $modelName = null, array $data = [], array $routeParams = []): ?YiiResponse
    {
        $this->failed = $model;

        return null;
    }
}

/**
 * Runs `$callback` with a sequences controller, as a control panel request from a new user. Anyone but an admin is a user
 * without the Manage sequences permission. Posts `$body` when there is one.
 */
function withUnavailableAudienceRequest(callable $callback, bool $admin = true, ?array $body = null): mixed
{
    $app = Craft::$app;
    $user = new User(['username' => 'audience-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => $admin]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->setHostInfo('https://shop.test');
    $request->setBaseUrl('');
    $request->setScriptUrl('/index.php');

    if ($body !== null) {
        $request->setBodyParams($body);
        $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');
    }

    $original = ['request' => $app->get('request'), 'response' => $app->get('response'), 'view' => $app->get('view')];
    $originalIdentity = $app->getUser()->getIdentity();

    // An earlier test can leave a site it rolled back in Craft's memory. The page would then show its Sites field, which needs
    // a web user on a control panel request.
    $app->getSites()->refreshSites();

    // Made before the request becomes a control panel one, which would look up the user's preferred locale in a session.
    $app->getFormattingLocale();

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);
    // A new view, so its Twig globals such as `currentUser` come from this request.
    $app->set('view', App::viewConfig());

    try {
        return $callback(new UnavailableAudienceController('sequences', AbandonedCart::$plugin));
    } finally {
        $app->getUser()->setIdentity($originalIdentity);

        foreach ($original as $id => $component) {
            $app->set($id, $component);
        }
    }
}

/**
 * Renders a sequence's page. Craft's control panel chrome needs a session, so only the page's own blocks are rendered.
 */
function unavailableAudiencePage(Sequence $sequence, bool $admin = true): string
{
    return withUnavailableAudienceRequest(function(SequencesController $controller) use ($sequence) {
        $page = $controller->actionEdit($sequence->id, $sequence)->getBehavior(TemplateResponseBehavior::NAME);
        $view = Craft::$app->getView();
        $layout = $view->getTwig()->createTemplate('{% block main %}{% endblock %}{% block details %}{% endblock %}');

        return $view->renderTemplate($page->template, ['parentLayout' => $layout] + $page->variables, View::TEMPLATE_MODE_CP);
    }, $admin);
}

it('says why a sequence can’t be saved once the plugin or module behind its audience is gone', function() {
    $plugin = AbandonedCart::$plugin;
    $original = $plugin->getAudiences();
    $registered = new Audiences();
    $registered->on(Audiences::EVENT_REGISTER_AUDIENCES, function(RegisterAudiencesEvent $event) {
        $event->audiences['wholesale'] = ['label' => 'Wholesale Customers', 'description' => 'Trade accounts'];
    });

    $warning = 'This sequence’s audience, “wholesale”, is no longer available';
    $advice = 'Choose another audience to save any changes, including switching the sequence off.';
    $stored = static fn(Sequence $sequence): array => (new Query())->select(['enabled', 'audienceType'])->from([Table::SEQUENCES])->where(['id' => $sequence->id])->one();

    try {
        $plugin->set('audiences', $registered);
        $sequence = new Sequence(['name' => 'Wholesale Follow-Up', 'audienceType' => 'wholesale', 'enabled' => true]);

        expect($plugin->getSequences()->saveSequence($sequence))->toBeTrue(implode(' ', $sequence->getFirstErrors()))
            ->and(unavailableAudiencePage($sequence))->toContain('Wholesale Customers')
            ->not->toContain('is no longer available');

        // The module is removed, so nothing registers the audience.
        $plugin->set('audiences', new Audiences());

        expect(unavailableAudiencePage($sequence))->toContain($warning)->toContain($advice)
            // Only staff who can choose another audience are asked to.
            ->and(unavailableAudiencePage($sequence, false))->toContain($warning)->not->toContain($advice);

        // Switching it off is refused, and the page that comes back says why.
        $failed = withUnavailableAudienceRequest(function(UnavailableAudienceController $controller) {
            $controller->actionSave();

            return $controller->failed;
        }, body: ['sequenceId' => $sequence->id, 'enabled' => '', 'audienceType' => 'wholesale']);

        expect($failed)->toBeInstanceOf(Sequence::class)
            ->and($failed->hasErrors('audienceType'))->toBeTrue()
            ->and((bool)$stored($sequence)['enabled'])->toBeTrue()
            ->and(unavailableAudiencePage($failed))->toContain($warning)->toContain($advice);

        // Following the advice works, and the warning goes.
        $failed = withUnavailableAudienceRequest(function(UnavailableAudienceController $controller) {
            $controller->actionSave();

            return $controller->failed;
        }, body: ['sequenceId' => $sequence->id, 'enabled' => '', 'audienceType' => Sequence::AUDIENCE_ALL]);

        expect($failed)->toBeNull()
            ->and((bool)$stored($sequence)['enabled'])->toBeFalse()
            ->and($stored($sequence)['audienceType'])->toBe(Sequence::AUDIENCE_ALL)
            ->and(unavailableAudiencePage($plugin->getSequences()->getSequenceById($sequence->id)))->not->toContain('is no longer available');
    } finally {
        $plugin->set('audiences', $original);
    }
});
