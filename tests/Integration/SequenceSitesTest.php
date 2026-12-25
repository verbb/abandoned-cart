<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\SequencesController;
use verbb\abandonedcart\models\Sequence;

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Adds a site row directly, soft-deleted when `$deleted` is true, as Settings → Sites → Delete leaves it.
 */
function addSiteRow(string $name, bool $deleted = false): int
{
    $sites = Craft::$app->getSites();
    $handle = StringHelper::toCamelCase($name) . StringHelper::randomString(4);

    Db::insert(CraftTable::SITES, [
        'groupId' => $sites->getPrimarySite()->groupId,
        'primary' => false,
        'enabled' => 'true',
        'name' => $name,
        'handle' => $handle,
        'language' => 'en-US',
        'hasUrls' => false,
        'sortOrder' => 99,
        'dateDeleted' => $deleted ? Db::prepareDateForDb(new DateTime()) : null,
    ]);

    $sites->refreshSites();

    return (int)(new Query())->select(['id'])->from(CraftTable::SITES)->where(['handle' => $handle])->scalar();
}

function removeSiteRows(array $siteIds): void
{
    Db::delete(CraftTable::SITES, ['id' => $siteIds]);
    Craft::$app->getSites()->refreshSites();
}

function sequenceManager(): User
{
    $user = new User(['username' => 'sites-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test']);

    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    $permission = strtolower(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);
    $permissionId = fn() => (new Query())->select(['id'])->from(CraftTable::USERPERMISSIONS)->where(['name' => $permission])->scalar();

    if (!$permissionId()) {
        Db::insert(CraftTable::USERPERMISSIONS, ['name' => $permission]);
    }

    Db::insert(CraftTable::USERPERMISSIONS_USERS, ['permissionId' => $permissionId(), 'userId' => $user->id]);

    return $user;
}

function asSequenceManager(User $user, array $body, callable $callback): mixed
{
    $app = Craft::$app;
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
        return $callback();
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

/**
 * Renders the sequence page's form with its real template. Only Craft's control panel chrome, which needs a session the
 * console test app doesn't have, is swapped for a bare form around the same blocks.
 */
function renderSequencePage(Sequence $sequence, User $user): string
{
    return asSequenceManager($user, [], function() use ($sequence, $user): string {
        $response = (new SequencesController('sequences', AbandonedCart::$plugin))->actionEdit($sequence->id);
        $behavior = $response->getBehavior(TemplateResponseBehavior::NAME);
        $view = Craft::$app->getView();
        $variables = $behavior->variables;
        $variables['currentUser'] = $user;
        $variables['parentLayout'] = $view->getTwig()->createTemplate('<form>{% block main %}{% block content %}{% endblock %}{% endblock %}<div id="details">{% block details %}{% endblock %}</div></form>');

        return $view->renderTemplate($behavior->template, $variables, View::TEMPLATE_MODE_CP);
    });
}

/**
 * The Sites field's inputs: what a browser posts for them on Save, and each option's label and whether it's ticked.
 */
function sitesField(string $html): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($doc);
    $posted = null;
    $options = [];

    foreach ($xpath->query('//input[@name="siteIds"]') as $node) {
        $posted = $node->getAttribute('value');
    }

    foreach ($xpath->query('//input[@name="siteIds[]"]') as $node) {
        $label = trim($xpath->query('//label[@for="' . $node->getAttribute('id') . '"]')->item(0)?->textContent ?? '');
        $options[(int)$node->getAttribute('value')] = ['label' => $label, 'ticked' => $node->hasAttribute('checked')];

        if ($node->hasAttribute('checked')) {
            $posted = is_array($posted) ? [...$posted, $node->getAttribute('value')] : [$node->getAttribute('value')];
        }
    }

    return ['posted' => $posted, 'options' => $options];
}

it('keeps a sequence limited to a deleted site on that site when its page is saved', function() {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $germanId = addSiteRow('German');
    $frenchId = addSiteRow('French', true);

    try {
        $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence());
        $sequence = new Sequence(['name' => 'Paniers abandonnés', 'siteIds' => [$frenchId]]);

        expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();

        $sequence = $this->turnOn($sequence);
        $manager = sequenceManager();
        $html = renderSequencePage($sequence, $manager);
        $field = sitesField($html);

        // Saving the page for another reason posts the Sites field as it was rendered.
        $response = asSequenceManager($manager, ['sequenceId' => $sequence->id, 'name' => 'Paniers abandonnés (archive)', 'siteIds' => $field['posted']], fn() => (new SequencesController('sequences', AbandonedCart::$plugin))->actionSave());
        $saved = AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id);

        expect($response->getStatusCode())->toBe(200)
            ->and($saved->name)->toBe('Paniers abandonnés (archive)')
            ->and($saved->siteIds)->toBe([$frenchId])
            ->and(AbandonedCart::$plugin->getAudiences()->matches($saved, $this->createCart('english@example.test')))->toBeFalse()
            ->and($field['options'][$primary->id]['ticked'] ?? null)->toBeFalse()
            ->and($field['options'][$germanId]['ticked'] ?? null)->toBeFalse()
            ->and($field['options'][$frenchId] ?? null)->toBe(['label' => 'French (deleted)', 'ticked' => true])
            ->and($html)->toContain('Only deleted sites are ticked, so this sequence won’t get any carts.');
    } finally {
        removeSiteRows([$germanId, $frenchId]);
    }
});

/**
 * What the Sequences list says each sequence is for, by sequence ID, from the variables its action passes to the template.
 */
function listedAudiences(User $user): array
{
    $variables = asSequenceManager($user, [], fn() => (new SequencesController('sequences', AbandonedCart::$plugin))->actionIndex()->getBehavior(TemplateResponseBehavior::NAME)->variables);
    $audiences = [];

    foreach ($variables['sequences'] as $item) {
        $audiences[$item['sequence']->id] = $item['audience'];
    }

    return $audiences;
}

it('says which site a sequence is limited to in the Sequences list and on its carts’ pages', function() {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $sequence = new Sequence(['name' => 'Primary Site', 'siteIds' => [$primary->id]]);

    expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();

    $sequence = $this->turnOn($sequence);
    $this->createCart('one.site@example.test', idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();

    $listed = listedAudiences(sequenceManager());
    $limited = 'Every abandoned cart · Sites: ' . $primary->getName();

    expect($listed[$sequence->id])->toBe($limited)
        ->and($listed[AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id])->toBe('Every cart that doesn’t match a sequence above')
        ->and(cartPageVariables(recoveryFor('one.site@example.test'))['audience'])->toBe($limited);
});

it('names a sequence’s sites in the Sequences list, and says when they’ve all been deleted', function() {
    $sites = [];

    try {
        foreach (['German' => false, 'French' => false, 'Italian' => false, 'Spanish' => false, 'Danish' => true] as $name => $deleted) {
            $sites[$name] = addSiteRow($name, $deleted);
        }

        $manager = sequenceManager();
        $sequence = new Sequence(['name' => 'Some Sites']);
        $listed = function(array $names, string $audienceType = Sequence::AUDIENCE_ALL) use ($sequence, $sites, $manager): string {
            $sequence->siteIds = array_map(fn(string $name): int => $sites[$name], $names);
            $sequence->audienceType = $audienceType;

            expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue();

            return listedAudiences($manager)[$sequence->id];
        };

        expect($listed([]))->toBe('Every abandoned cart')
            ->and($listed(['German', 'French', 'Italian']))->toBe('Every abandoned cart · Sites: German, French, Italian')
            ->and($listed(['German', 'French', 'Italian', 'Spanish']))->toBe('Every abandoned cart · Sites: German, French, Italian, Spanish')
            ->and($listed(['German', 'Danish']))->toBe('Every abandoned cart · Sites: German')
            ->and($listed(['Danish']))->toBe('Every abandoned cart · Its sites have been deleted')
            ->and($listed(['German'], Sequence::AUDIENCE_FIRST_TIME))->toBe('Customer hasn’t ordered yet · Sites: German');
    } finally {
        removeSiteRows(array_values($sites));
    }
});

it('shows a deleted site on a single-site install and lets it be unticked', function() {
    $frenchId = addSiteRow('French', true);
    $goneId = $frenchId + 1000;

    try {
        $sequence = new Sequence(['name' => 'Paniers abandonnés', 'siteIds' => [$frenchId, $goneId]]);

        expect(AbandonedCart::$plugin->getSequences()->saveSequence($sequence))->toBeTrue()
            ->and(Craft::$app->getIsMultiSite())->toBeFalse();

        $manager = sequenceManager();
        $html = renderSequencePage($sequence, $manager);
        $field = sitesField($html);

        $primaryId = Craft::$app->getSites()->getPrimarySite()->id;

        expect($field['options'])->toBe([
            $primaryId => ['label' => Craft::$app->getSites()->getPrimarySite()->getName(), 'ticked' => false],
            $frenchId => ['label' => 'French (deleted)', 'ticked' => true],
            $goneId => ['label' => 'Deleted site', 'ticked' => true],
        ])
            ->and($html)->toContain('Only deleted sites are ticked, so this sequence won’t get any carts.');

        // Unticking every site is still how a sequence is opened up to every site.
        asSequenceManager($manager, ['sequenceId' => $sequence->id, 'siteIds' => ''], fn() => (new SequencesController('sequences', AbandonedCart::$plugin))->actionSave());

        expect(AbandonedCart::$plugin->getSequences()->getSequenceById($sequence->id)->siteIds)->toBe([]);
    } finally {
        removeSiteRows([$frenchId]);
    }
});
