<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\EmailTemplatesController;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;

use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\web\View;

// Project config keeps its own copy of what it has applied, so these tests clean up through the service instead of a
// rolled-back transaction, which would leave the two out of step.

function restoreDefaultTemplate(): void
{
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $default = $templates->getTemplateByHandle('default');
    $default->isDefault = true;
    $templates->saveTemplate($default);

    foreach ($templates->getAllTemplates() as $template) {
        if ($template->handle !== 'default') {
            $templates->deleteTemplate($template);
        }
    }
}

it('saves a template to project config and its table', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial', 'htmlTemplate' => '_emails/abandoned-cart/editorial']);

    try {
        expect($templates->saveTemplate($template))->toBeTrue()
            ->and($template->id)->not->toBeNull()
            ->and($templates->getTemplateByHandle('editorial')?->htmlTemplate)->toBe('_emails/abandoned-cart/editorial')
            ->and(Craft::$app->getProjectConfig()->get('abandoned-cart.emailTemplates.' . $template->uid . '.handle'))->toBe('editorial')
            ->and($templates->saveTemplate(new EmailTemplate(['name' => 'Copy', 'handle' => 'editorial'])))->toBeFalse();
    } finally {
        restoreDefaultTemplate();
    }
});

it('checks handles that differ only in case the way the database compares them', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();

    // MySQL's default collations treat `blackFriday` and `blackfriday` as the same handle, like its unique index does.
    // PostgreSQL compares them case-sensitively, as it does for Craft's own handles.
    $caseInsensitive = Craft::$app->getDb()->getIsMysql();

    $storedDefaults = fn() => (new \craft\db\Query())
        ->select(['handle'])
        ->from([\verbb\abandonedcart\db\Table::EMAIL_TEMPLATES])
        ->where(['isDefault' => true])
        ->column();

    try {
        $blackFriday = new EmailTemplate(['name' => 'Black Friday', 'handle' => 'blackFriday']);
        $winBack = new EmailTemplate(['name' => 'Win Back', 'handle' => 'winBack']);

        expect($templates->saveTemplate($blackFriday))->toBeTrue()
            ->and($templates->saveTemplate($winBack))->toBeTrue();

        // A template can always change the case of its own handle.
        $blackFriday = $templates->getTemplateByHandle('blackFriday');
        $blackFriday->handle = 'BlackFriday';

        expect($templates->saveTemplate($blackFriday))->toBeTrue();

        // A new template that's also the default, so a save that fails part way would show up as a lost default.
        $clash = new EmailTemplate(['name' => 'Blackfriday', 'handle' => 'blackfriday', 'isDefault' => true]);

        // An existing template renamed to the same handle in a different case.
        $renamed = $templates->getTemplateByHandle('winBack');
        $renamed->handle = 'BLACKFRIDAY';

        if ($caseInsensitive) {
            expect($templates->saveTemplate($clash))->toBeFalse()
                ->and($clash->getFirstError('handle'))->toBe('This handle is already in use.')
                ->and($templates->saveTemplate($renamed))->toBeFalse()
                ->and($renamed->getFirstError('handle'))->toBe('This handle is already in use.')
                ->and($storedDefaults())->toBe(['default'])
                ->and($templates->getDefaultTemplate()?->handle)->toBe('default')
                ->and(Craft::$app->getProjectConfig()->get('abandoned-cart.emailTemplates.' . $templates->getTemplateByHandle('default')->uid . '.isDefault'))->toBeTrue()
                ->and($templates->getTemplateByHandle('winBack'))->not->toBeNull();
        } else {
            expect($templates->saveTemplate($clash))->toBeTrue()
                ->and($templates->saveTemplate($renamed))->toBeTrue()
                ->and($storedDefaults())->toBe(['blackfriday'])
                ->and($templates->getTemplateByHandle('BLACKFRIDAY'))->not->toBeNull();
        }
    } finally {
        restoreDefaultTemplate();
    }
});

/**
 * Saves the email template editor with `$fields`, as an admin. Returns null once it saves. When it doesn't, the editor is
 * rendered again with what was posted, as Craft does, and this returns the fields a browser would post from that page.
 * Browsers leave out disabled fields.
 */
function postEmailTemplateForm(array $fields): ?array
{
    $app = Craft::$app;
    $user = new craft\elements\User(['username' => 'template-form-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $request = new craft\web\Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams($fields);
    // A JSON request, because the console test app has no session for the flash message.
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    try {
        $app->set('request', $request);
        $app->set('response', new craft\web\Response());
        $app->getUser()->setIdentity($user);

        // Keeps the template that couldn't be saved, which Craft passes on to `actionEdit()`.
        $app->controller = new class('email-templates', AbandonedCart::$plugin) extends EmailTemplatesController {
            public ?EmailTemplate $failed = null;

            public function asModelFailure(yii\base\Model|craft\base\ModelInterface $model, ?string $message = null, ?string $modelName = null, array $data = [], array $routeParams = []): ?yii\web\Response
            {
                $this->failed = $model;

                return null;
            }
        };

        if ($app->controller->actionSave()) {
            return null;
        }

        $response = $app->controller->actionEdit($app->controller->failed->id, $app->controller->failed);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $page = $response->getBehavior(craft\web\TemplateResponseBehavior::NAME);
        // A console request can't render the full control panel layout, so the page renders inside a bare one.
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');
        $html = $view->renderTemplate($page->template, ['parentLayout' => $layout, 'currentUser' => $user] + $page->variables);
    } finally {
        $view->setTemplateMode($originalMode);
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
        $app->getElements()->deleteElement($user, true);
    }

    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $posted = [];

    foreach ((new DOMXPath($dom))->query('//input[@name][not(@disabled)]') as $input) {
        $posted[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    return array_intersect_key($posted, array_flip(['templateId', 'name', 'handle', 'isDefault']));
}

it('makes a template the default when that was chosen in a save that failed', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $existing = new EmailTemplate(['name' => 'Autumn', 'handle' => 'autumn']);

    try {
        // A new template, whose handle is already in use.
        $page = postEmailTemplateForm(['name' => 'Winter', 'handle' => 'default', 'isDefault' => '1']);

        expect($page)->toMatchArray(['name' => 'Winter', 'handle' => 'default'])
            ->and($templates->getDefaultTemplate()?->handle)->toBe('default')
            ->and(postEmailTemplateForm(array_merge($page, ['handle' => 'winter'])))->toBeNull()
            ->and($templates->getDefaultTemplate()?->handle)->toBe('winter');

        // A saved template that isn't the default.
        expect($templates->saveTemplate($existing))->toBeTrue();
        $page = postEmailTemplateForm(['templateId' => $existing->id, 'name' => 'Autumn', 'handle' => 'not a handle', 'isDefault' => '1']);

        expect($page)->toMatchArray(['templateId' => (string)$existing->id, 'handle' => 'not a handle'])
            ->and($templates->getDefaultTemplate()?->handle)->toBe('winter')
            ->and(postEmailTemplateForm(array_merge($page, ['handle' => 'autumn'])))->toBeNull()
            ->and($templates->getDefaultTemplate()?->handle)->toBe('autumn');
    } finally {
        restoreDefaultTemplate();
    }
});

it('keeps Default Template locked on the current default after a save that failed', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $default = $templates->getTemplateByHandle('default');

    try {
        // The switch is locked on the page, so it isn't posted the first time either.
        $page = postEmailTemplateForm(['templateId' => $default->id, 'name' => $default->name, 'handle' => 'not a handle']);

        expect($page)->toHaveKey('handle', 'not a handle')
            ->and($page)->not->toHaveKey('isDefault')
            ->and(postEmailTemplateForm(array_merge($page, ['handle' => 'default'])))->toBeNull()
            ->and($templates->getDefaultTemplate()?->id)->toBe($default->id);
    } finally {
        restoreDefaultTemplate();
    }
});

it('keeps exactly one default template', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $editorial = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial', 'isDefault' => true]);

    try {
        $templates->saveTemplate($editorial);
        $original = $templates->getTemplateByHandle('default');

        expect($templates->getDefaultTemplate()?->handle)->toBe('editorial')
            ->and($original->isDefault)->toBeFalse();

        // The default can only move to another template, never be switched off or deleted.
        $editorial = $templates->getTemplateByHandle('editorial');
        $editorial->isDefault = false;

        expect($templates->saveTemplate($editorial))->toBeFalse()
            ->and($templates->deleteTemplate($templates->getTemplateByHandle('editorial')))->toBeFalse()
            ->and(array_filter($templates->getAllTemplates(), fn(EmailTemplate $template) => $template->isDefault))->toHaveCount(1);
    } finally {
        restoreDefaultTemplate();
    }
});

it('falls back to the default template when an email’s template is deleted', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $editorial = new EmailTemplate(['name' => 'Editorial', 'handle' => 'editorial']);
    $email = null;

    try {
        $templates->saveTemplate($editorial);
        $email = AbandonedCart::$plugin->getSequences()->getFallbackSequence()->getEmails()[0];
        $email->emailTemplateId = $editorial->id;
        AbandonedCart::$plugin->getEmails()->saveEmail($email);

        expect(AbandonedCart::$plugin->getEmails()->getEmailById($email->id)->getEmailTemplate()?->handle)->toBe('editorial')
            ->and($templates->deleteTemplate($templates->getTemplateByHandle('editorial')))->toBeTrue();

        $reloaded = AbandonedCart::$plugin->getEmails()->getEmailById($email->id);

        expect($reloaded->emailTemplateId)->toBeNull()
            ->and($reloaded->getEmailTemplate()?->handle)->toBe('default');
    } finally {
        if ($email) {
            $email->emailTemplateId = null;
            AbandonedCart::$plugin->getEmails()->saveEmail($email);
        }

        restoreDefaultTemplate();
    }
});

it('saves an email that still names a deleted template with the default template', function() {
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $emails = AbandonedCart::$plugin->getEmails();
    $sequence = AbandonedCart::$plugin->getSequences()->getFallbackSequence();
    $holiday = new EmailTemplate(['name' => 'Holiday', 'handle' => 'holiday']);
    $email = null;
    $subject = null;
    $added = null;

    try {
        $templates->saveTemplate($holiday);
        $email = $sequence->getEmails()[0];
        $subject = $email->subject;
        $email->emailTemplateId = $holiday->id;
        $emails->saveEmail($email);

        // A control panel page loaded before the deletion still posts the deleted template's ID.
        expect($templates->deleteTemplate($templates->getTemplateByHandle('holiday')))->toBeTrue();

        $email->subject = 'Changed subject';
        $added = new Email(['sequenceId' => $sequence->id, 'subject' => 'Added', 'emailTemplateId' => $holiday->id]);

        expect($emails->saveEmail($email))->toBeTrue()
            ->and($email->emailTemplateId)->toBeNull()
            ->and($emails->getEmailById($email->id)->subject)->toBe('Changed subject')
            ->and($emails->getEmailById($email->id)->emailTemplateId)->toBeNull()
            ->and($emails->saveEmail($added))->toBeTrue()
            ->and($emails->getEmailById($added->id)->emailTemplateId)->toBeNull()
            ->and($emails->getEmailById($added->id)->getEmailTemplate()?->handle)->toBe('default');
    } finally {
        if ($added?->id) {
            $emails->deleteEmail($added);
        }

        if ($email) {
            $email = $emails->getEmailById($email->id);
            $email->subject = $subject;
            $email->emailTemplateId = null;
            $emails->saveEmail($email);
        }

        restoreDefaultTemplate();
    }
});

/**
 * Makes a folder of the site's templates that only this test uses. Returns it relative to the templates folder and as a
 * full path.
 */
function copyTestFolder(): array
{
    $folder = '_emails/copy-' . StringHelper::randomString(8);
    $dir = Craft::$app->getPath()->getSiteTemplatesPath() . '/' . $folder;
    FileHelper::createDirectory($dir);

    return [$folder, $dir];
}

/**
 * Runs Copy Templates for a new template's paths. It's called directly because the console test app has no session for
 * the flash message actionSave() sets.
 */
function copyBundledTemplates(array $paths): void
{
    $template = new EmailTemplate(array_merge(['name' => 'Copied', 'handle' => 'copied'], $paths));
    $copy = new ReflectionMethod(EmailTemplatesController::class, '_copyBundledTemplates');
    $copy->invoke(new EmailTemplatesController('email-templates', AbandonedCart::$plugin), $template);
}

it('doesn’t hide an existing .html template behind a copied .twig file', function() {
    [$folder, $dir] = copyTestFolder();

    try {
        // A 4.x site's own email template, written as .html like 4.x's bundled ones were.
        file_put_contents($dir . '/first.html', '<h1>MY OWN TEMPLATE</h1>');

        copyBundledTemplates(['htmlTemplate' => $folder . '/first', 'textTemplate' => $folder . '/text']);

        expect(is_file($dir . '/first.twig'))->toBeFalse()
            ->and(file_get_contents($dir . '/first.html'))->toBe('<h1>MY OWN TEMPLATE</h1>')
            ->and(Craft::$app->getView()->resolveTemplate($folder . '/first', View::TEMPLATE_MODE_SITE))->toBe($dir . '/first.html')
            // A path with no file of its own still gets the bundled design.
            ->and(is_file($dir . '/text.twig'))->toBeTrue();
    } finally {
        FileHelper::removeDirectory($dir);
    }
});

it('reads a template path the way Craft does when copying', function() {
    [$folder, $dir] = copyTestFolder();

    try {
        file_put_contents($dir . '/first.html', '<h1>MY OWN TEMPLATE</h1>');
        FileHelper::createDirectory($dir . '/landing');
        file_put_contents($dir . '/landing/index.html', '<h1>MY OWN INDEX</h1>');

        // A path with its extension, as the template autosuggest offers it, and a folder with an index template.
        copyBundledTemplates(['htmlTemplate' => $folder . '/first.html', 'textTemplate' => $folder . '/landing']);
        // A trailing slash, which Craft ignores.
        copyBundledTemplates(['htmlTemplate' => $folder . '/branded/']);

        expect(is_file($dir . '/first.html.twig'))->toBeFalse()
            ->and(file_get_contents($dir . '/first.html'))->toBe('<h1>MY OWN TEMPLATE</h1>')
            ->and(is_file($dir . '/landing.twig'))->toBeFalse()
            ->and(is_file($dir . '/branded.twig'))->toBeTrue()
            ->and(is_file($dir . '/branded/.twig'))->toBeFalse();
    } finally {
        FileHelper::removeDirectory($dir);
    }
});

it('copies to the root templates folder when only a site’s own folder has the template', function() {
    // Craft looks in the current site's folder before the root, so the root copy can't hide this file, and other sites
    // still need the copy.
    $siteDir = Craft::$app->getPath()->getSiteTemplatesPath() . '/' . Craft::$app->getSites()->getPrimarySite()->handle;
    $hadSiteDir = is_dir($siteDir);
    [$folder, $dir] = copyTestFolder();

    try {
        FileHelper::createDirectory($siteDir . '/' . $folder);
        file_put_contents($siteDir . '/' . $folder . '/html.twig', '<h1>MY SITE TEMPLATE</h1>');

        copyBundledTemplates(['htmlTemplate' => $folder . '/html']);

        expect(is_file($dir . '/html.twig'))->toBeTrue()
            ->and(file_get_contents($siteDir . '/' . $folder . '/html.twig'))->toBe('<h1>MY SITE TEMPLATE</h1>')
            ->and(Craft::$app->getView()->resolveTemplate($folder . '/html', View::TEMPLATE_MODE_SITE))->toBe($siteDir . '/' . $folder . '/html.twig');
    } finally {
        FileHelper::removeDirectory($dir);
        FileHelper::removeDirectory($hadSiteDir ? $siteDir . '/' . $folder : $siteDir);
    }
});

it('copies templates where a site that leaves out .twig can find them', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $extensions = $general->defaultTemplateExtensions;
    [$folder, $dir] = copyTestFolder();

    try {
        $general->defaultTemplateExtensions = ['html'];
        copyBundledTemplates(['htmlTemplate' => $folder . '/html', 'textTemplate' => $folder . '/text.twig']);

        $view = Craft::$app->getView();

        expect($view->resolveTemplate($folder . '/html', View::TEMPLATE_MODE_SITE))->toBe($dir . '/html.html')
            // An extension in the path is kept, since Craft finds a template by its exact name first.
            ->and($view->resolveTemplate($folder . '/text.twig', View::TEMPLATE_MODE_SITE))->toBe($dir . '/text.twig')
            ->and(is_file($dir . '/html.twig'))->toBeFalse();

        // With no extensions, Craft only tries the exact name, so the copy goes there.
        $general->defaultTemplateExtensions = [];
        copyBundledTemplates(['htmlTemplate' => $folder . '/plain']);

        expect($view->resolveTemplate($folder . '/plain', View::TEMPLATE_MODE_SITE))->toBe($dir . '/plain');
    } finally {
        $general->defaultTemplateExtensions = $extensions;
        FileHelper::removeDirectory($dir);
    }
});

it('copies the bundled plain text template for a new template with only a plain text path', function() {
    [$folder, $dir] = copyTestFolder();
    $app = Craft::$app;
    $request = new craft\web\Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]);
    $request->setBodyParams([
        'name' => 'Plain Text Only',
        'handle' => 'plainTextOnly',
        'htmlTemplate' => '',
        'textTemplate' => $folder . '/text',
        'copyTemplates' => '1',
    ]);
    $request->getHeaders()->set('Accept', 'application/json')->set('X-Http-Method-Override', 'POST');
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');

    try {
        $app->set('request', $request);
        $app->set('response', new craft\web\Response());
        // A JSON request, because the console test app has no session for the flash message.
        $response = (new EmailTemplatesController('email-templates', AbandonedCart::$plugin))->actionSave();

        expect($response->statusCode)->toBe(200)
            ->and(AbandonedCart::$plugin->getEmailTemplates()->getTemplateByHandle('plainTextOnly')?->getUsesBundledDesign())->toBeTrue()
            ->and(is_file($dir . '/text.twig'))->toBeTrue()
            ->and(file_get_contents($dir . '/text.twig'))->toBe(file_get_contents(Craft::getAlias('@verbb/abandonedcart/templates/_special/email/text.twig')));
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
        FileHelper::removeDirectory($dir);
        restoreDefaultTemplate();
    }
});

it('shows a template’s plain text path next to the bundled design in the Email Templates list', function() {
    $app = Craft::$app;
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Plain Text Only', 'handle' => 'plainTextOnly', 'textTemplate' => '_emails/plain-text-only/text']);

    expect($templates->saveTemplate($template))->toBeTrue();

    $user = new craft\elements\User(['username' => 'templates-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;
    $view = $app->getView();
    $originalMode = $view->getTemplateMode();

    try {
        $app->set('request', new craft\web\Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
        $app->set('response', new craft\web\Response());
        $app->getUser()->setIdentity($user);
        // The template's `{% requireAdmin %}` tag checks the current controller.
        $app->controller = new EmailTemplatesController('email-templates', AbandonedCart::$plugin);
        $response = $app->controller->actionIndex();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $page = $response->getBehavior(craft\web\TemplateResponseBehavior::NAME);
        // A console request can't render the full control panel layout, so the page renders inside a bare one.
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');
        $html = $view->renderTemplate($page->template, ['parentLayout' => $layout, 'currentUser' => $user] + $page->variables);

        expect(preg_match('/<tr data-id="' . $template->id . '".*?<\/tr>/s', $html, $row))->toBe(1)
            ->and($row[0])->toContain('Bundled design with plain text from <code>_emails/plain-text-only/text</code>')
            ->and(preg_match('/<tr data-id="' . $templates->getTemplateByHandle('default')->id . '".*?<\/tr>/s', $html, $defaultRow))->toBe(1)
            ->and($defaultRow[0])->toContain('Bundled design</span>')
            ->and($defaultRow[0])->not->toContain('plain text from');
    } finally {
        $view->setTemplateMode($originalMode);
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
        $app->getElements()->deleteElement($user, true);
        restoreDefaultTemplate();
    }
});
