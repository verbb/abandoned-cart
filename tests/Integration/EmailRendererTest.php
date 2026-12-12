<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\events\ResolveLanguageEvent;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\services\EmailRenderer;

use yii\base\Event;

use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\console\Request;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

function renderEmail(array $attributes, ?CartSummary $cart = null): verbb\abandonedcart\models\RenderedEmail
{
    $email = new Email(array_merge([
        'sequenceId' => AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id,
        'subject' => 'Your cart is saved, {firstName}',
        'previewText' => 'We kept {itemCount} items for you.',
        'heading' => 'You left something behind',
        'message' => "Hi {firstName},\n\nYour cart is still waiting.",
        'buttonLabel' => 'Return to your cart',
    ], $attributes));

    return AbandonedCart::$plugin->getEmailRenderer()->render($email, $cart ?? CartSummary::sample(), null, ['recoverUrl' => 'https://shop.test/recover/abc', 'unsubscribeUrl' => 'https://shop.test/unsubscribe/xyz']);
}

it('renders the bundled design with tokens, cart items and links', function() {
    $rendered = renderEmail(['discountCode' => 'SAVE10']);

    expect($rendered->subject)->toBe('Your cart is saved, Amelia')
        ->and($rendered->previewText)->toBe('We kept 3 items for you.')
        ->and($rendered->html)->toContain('You left something behind')
        ->and($rendered->html)->toContain('<p>Hi Amelia,</p><p>Your cart is still waiting.</p>')
        ->and($rendered->html)->toContain('Leather Card Wallet')
        ->and($rendered->html)->toContain('SAVE10')
        ->and($rendered->html)->toContain('https://shop.test/recover/abc')
        ->and($rendered->html)->toContain('https://shop.test/unsubscribe/xyz')
        ->and($rendered->text)->toContain('Return to your cart: https://shop.test/recover/abc');
});

it('renders a site template, with the variables 4.x templates expect', function() {
    $path = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/legacy.twig';
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, '<p>{{ heading }}</p><a href="{{ checkoutLink }}">{{ discount ?: "none" }}</a>');

    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Legacy', 'handle' => 'legacy', 'htmlTemplate' => '_emails/legacy']);
    $templates->saveTemplate($template);

    try {
        $rendered = renderEmail(['emailTemplateId' => $template->id, 'discountCode' => 'FREESHIP']);

        expect($rendered->html)->toBe('<p>You left something behind</p><a href="https://shop.test/recover/abc">FREESHIP</a>')
            ->and($rendered->text)->toBe('You left something behind' . "\n\n" . 'FREESHIP (https://shop.test/recover/abc)');
    } finally {
        $templates->deleteTemplate($templates->getTemplateByHandle('legacy'));
        @unlink($path);
    }
});

it('renders site templates with the Twig globals of the cart’s own site, whichever site rendered first', function() {
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $omitScriptName = $generalConfig->omitScriptNameInUrls;
    // Console URLs otherwise include `index.php?p=`, which isn't how a store's links look.
    $generalConfig->omitScriptNameInUrls = true;
    $suffix = bin2hex(random_bytes(4));
    $second = new Site([
        'groupId' => $primary->groupId,
        'name' => 'Second Store',
        'handle' => 'second' . $suffix,
        'language' => $primary->language,
        'hasUrls' => true,
        'baseUrl' => 'https://second-' . $suffix . '.test/de/',
        'primary' => false,
    ]);

    if (!$sites->saveSite($second)) {
        $this->fail('Unable to save the second site: ' . json_encode($second->getErrors()));
    }

    $path = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/globals.twig';
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, '{{ siteName }}|{{ siteUrl ~ checkoutLink }}');

    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Globals', 'handle' => 'globals', 'htmlTemplate' => '_emails/globals']);
    $templates->saveTemplate($template);

    // Returns the rendered HTML and the expected one: the site's name, and `siteUrl ~ checkoutLink` rebuilding the
    // recovery link, built the way Recoveries builds real links for the cart's own site.
    $render = function(Site $site) use ($template): array {
        $email = new Email([
            'sequenceId' => AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id,
            'subject' => 'Your cart is saved',
            'emailTemplateId' => $template->id,
        ]);
        $urls = ['recoverUrl' => UrlHelper::siteUrl('abandoned-cart/recover/abc', null, null, $site->id), 'unsubscribeUrl' => UrlHelper::siteUrl('abandoned-cart/unsubscribe/xyz', null, null, $site->id)];
        $html = AbandonedCart::$plugin->getEmailRenderer()->render($email, CartSummary::sample($site->id), null, $urls)->html;

        return [$html, $site->getName() . '|' . $urls['recoverUrl']];
    };

    try {
        // The primary site renders first, so its globals are the ones a reused Twig environment would keep.
        [$primaryHtml, $primaryExpected] = $render($primary);
        [$secondHtml, $secondExpected] = $render($second);
        [$primaryAgainHtml] = $render($primary);

        expect($primaryHtml)->toBe($primaryExpected)
            ->and($secondHtml)->toBe($secondExpected)
            ->and($secondHtml)->toStartWith('Second Store|https://second-' . $suffix . '.test/de/')
            ->and($primaryAgainHtml)->toBe($primaryExpected)
            ->and($sites->getCurrentSite()->id)->toBe($primary->id);
    } finally {
        $templates->deleteTemplate($templates->getTemplateByHandle('globals'));
        @unlink($path);
        $sites->deleteSite($sites->getSiteById($second->id));
        $generalConfig->omitScriptNameInUrls = $omitScriptName;
    }
});

it('generates image transforms in a site template, so the email links to the transformed file', function() {
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $root = Craft::getAlias('@webroot') . '/email-images-' . bin2hex(random_bytes(4));
    $templatePath = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/thumbnail.twig';
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $fsService = Craft::$app->getFs();
    $volumes = Craft::$app->getVolumes();

    // Craft's default, where a transform that hasn't been generated yet gets a temporary action URL.
    expect($generalConfig->generateTransformsBeforePageLoad)->toBeFalse();

    $fs = $fsService->createFilesystem([
        'type' => craft\fs\Local::class,
        'name' => 'Email Images',
        'handle' => 'emailImages',
        'hasUrls' => true,
        'url' => 'https://shop.test/uploads',
        'settings' => ['path' => $root],
    ]);
    expect($fsService->saveFilesystem($fs))->toBeTrue();

    $volume = new craft\models\Volume(['name' => 'Email Images', 'handle' => 'emailImages', 'fsHandle' => 'emailImages', 'transformFsHandle' => 'emailImages']);
    expect($volumes->saveVolume($volume))->toBeTrue();

    try {
        $image = imagecreatetruecolor(600, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 140, 90, 50));
        $tempFile = Craft::$app->getPath()->getTempPath() . '/abandoned-cart-wallet.png';
        imagepng($image, $tempFile);

        $asset = new craft\elements\Asset();
        $asset->tempFilePath = $tempFile;
        $asset->filename = 'wallet.png';
        $asset->newFolderId = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id;
        $asset->volumeId = $volume->id;
        $asset->setScenario(craft\elements\Asset::SCENARIO_CREATE);
        expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();

        @mkdir(dirname($templatePath), 0775, true);
        file_put_contents($templatePath, '<img src="{{ craft.assets.id(' . $asset->id . ').one().getUrl({ width: 120, height: 120 }) }}">');
        $template = new EmailTemplate(['name' => 'Thumbnail', 'handle' => 'thumbnail', 'htmlTemplate' => '_emails/thumbnail']);
        $templates->saveTemplate($template);

        $rendered = renderEmail(['emailTemplateId' => $template->id]);

        expect($rendered->html)->toBe('<img src="https://shop.test/uploads/_120x120_crop_center-center_none/wallet.png">')
            ->and(is_file($root . '/_120x120_crop_center-center_none/wallet.png'))->toBeTrue()
            ->and($generalConfig->generateTransformsBeforePageLoad)->toBeFalse();
    } finally {
        if ($thumbnail = $templates->getTemplateByHandle('thumbnail')) {
            $templates->deleteTemplate($thumbnail);
        }

        $volumes->deleteVolume($volumes->getVolumeByHandle('emailImages'));
        $fsService->removeFilesystem($fsService->getFilesystemByHandle('emailImages'));
        @unlink($templatePath);
        craft\helpers\FileHelper::removeDirectory($root);
    }
});

it('renders Twig carried over in 4.x subjects inside the sandbox', function() {
    $rendered = renderEmail(['subject' => 'Still deciding, {{ "friend" | upper }}?']);

    expect($rendered->subject)->toBe('Still deciding, FRIEND?');
});

it('keeps Twig in a customer’s name as text in the subject and preview text', function(string $text, string $expected) {
    $cart = CartSummary::sample();
    $cart->firstName = '{{ "marker" | upper }}';
    $cart->lastName = '{% if true %}marker{% endif %}';

    $rendered = renderEmail(['subject' => $text, 'previewText' => $text], $cart);

    expect($rendered->subject)->toBe($expected)
        ->and($rendered->previewText)->toBe($expected);
})->with([
    'tokens only' => ['{firstName} {lastName}, your cart is saved', '{{ "marker" | upper }} {% if true %}marker{% endif %}, your cart is saved'],
    'tokens beside Twig' => ['{{ "still" | upper }} deciding, {firstName}?', 'STILL deciding, {{ "marker" | upper }}?'],
    'tokens inside a Twig block' => ['{% if true %}Hi {firstName}{% endif %}', 'Hi {{ "marker" | upper }}'],
]);

it('replaces tokens beside and between Twig tags, and leaves token-like text inside a tag as written', function() {
    $rendered = renderEmail([
        'subject' => '{% set greeting %}Hi {firstName}{% endset %}{{ greeting | upper }}, {itemCount} items{unknown}',
        'previewText' => '{{ "For {firstName}" }} at {storeName}',
    ]);

    expect($rendered->subject)->toBe('HI AMELIA, 3 items')
        ->and($rendered->previewText)->toStartWith('For {firstName} at ')
        ->and($rendered->previewText)->not->toContain('{storeName}');
});

it('encodes token values in a message that contains HTML', function() {
    $cart = CartSummary::sample();
    $cart->firstName = 'Siobhán <b>marker</b>';
    $cart->lastName = 'O’Neil & O\'Brien';

    $rendered = renderEmail(['message' => '<p>Hi <em>{firstName}</em> {lastName}, use {discountCode}.</p>', 'discountCode' => 'SAVE10'], $cart);

    expect($rendered->html)->toContain('<p>Hi <em>Siobhán &lt;b&gt;marker&lt;/b&gt;</em> O’Neil &amp; O&#039;Brien, use SAVE10.</p>')
        ->and($rendered->text)->toContain('Hi Siobhán <b>marker</b> O’Neil & O\'Brien, use SAVE10.');
});

it('keeps a plain message with a "<" as plain text, with its paragraphs', function() {
    $rendered = renderEmail(['message' => "We <3 our customers, {firstName}.\n\nOrders <\$50 ship free.\n\nQuestions? Email <help@shop.test>.\nThanks"]);

    expect($rendered->html)->toContain('<p>We &lt;3 our customers, Amelia.</p><p>Orders &lt;$50 ship free.</p><p>Questions? Email &lt;help@shop.test&gt;.<br />' . "\n" . 'Thanks</p>')
        ->and($rendered->text)->toContain('3 our customers, Amelia.')
        ->and($rendered->text)->toContain('50 ship free.')
        ->and($rendered->text)->toContain('help@shop.test')
        ->and($rendered->text)->toContain('Return to your cart: https://shop.test/recover/abc');
});

it('decides whether a message is HTML before replacing its tokens', function() {
    $cart = CartSummary::sample();
    $cart->firstName = 'Amy <3';
    $rendered = renderEmail([], $cart);

    expect($rendered->html)->toContain('<p>Hi Amy &lt;3,</p><p>Your cart is still waiting.</p>');

    // A value that looks like a tag doesn't make the message HTML either.
    $cart->firstName = '<i>Amy</i>';
    $rendered = renderEmail([], $cart);

    expect($rendered->html)->toContain('<p>Hi &lt;i&gt;Amy&lt;/i&gt;,</p><p>Your cart is still waiting.</p>');
});

it('renders a message that holds markup as HTML', function() {
    $rendered = renderEmail(['message' => "<p>Hi {firstName},</p>\n<p>Your <strong>cart</strong> is still waiting.<br>See you soon.</p>"]);

    expect($rendered->html)->toContain("<p>Hi Amelia,</p>\n<p>Your <strong>cart</strong> is still waiting.<br>See you soon.</p>");
});

it('keeps the destination of an image button in plain text', function() {
    $renderer = AbandonedCart::$plugin->getEmailRenderer();
    $url = 'https://shop.test/recover/abc';
    expect($renderer->htmlToText('<a href="' . $url . '"><img src="button.png" alt="Return to cart"></a>'))->toBe($url)
        ->and($renderer->htmlToText('<a href="' . $url . '"><img src="button.png"></a>'))->toBe($url)
        ->and($renderer->htmlToText('<a href="#top"><img src="up.png" alt="Top"></a>'))->toBe('')
        ->and($renderer->htmlToText('<a href="' . $url . '">Return to cart</a>'))->toBe('Return to cart (' . $url . ')');
});

it('keeps text after a "<" when converting HTML to plain text', function() {
    $path = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/html-only.twig';
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, '<h1>{{ heading }}</h1>{{ message }}<p><a href="{{ recoverUrl }}">{{ buttonLabel }}</a></p>');

    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'HTML only', 'handle' => 'htmlOnly', 'htmlTemplate' => '_emails/html-only']);
    $templates->saveTemplate($template);

    try {
        $rendered = renderEmail(['emailTemplateId' => $template->id, 'message' => "We <3 our customers, {firstName}.\n\nYour cart is saved for you."]);

        expect($rendered->text)->toBe("You left something behind\n\nWe <3 our customers, Amelia.\n\nYour cart is saved for you.\n\nReturn to your cart (https://shop.test/recover/abc)");

        $rendered = renderEmail(['emailTemplateId' => $template->id, 'message' => '<p><strong>Sale!</strong> Orders <$50 ship free.</p>']);

        expect($rendered->text)->toBe("You left something behind\n\nSale! Orders <\$50 ship free.\n\nReturn to your cart (https://shop.test/recover/abc)");
    } finally {
        $templates->deleteTemplate($templates->getTemplateByHandle('htmlOnly'));
        @unlink($path);
    }
});

it('formats money in each email’s own language and restores the app formatter afterwards', function() {
    // A cron run or Run Now has usually created the app formatter before the first email renders.
    $formatter = Craft::$app->getFormatter();
    $language = Craft::$app->language;
    $cart = new CartSummary([
        'email' => 'kunde@example.test',
        'currency' => 'EUR',
        'total' => 1234.5,
        'subtotal' => 1234.5,
        'itemCount' => 1,
        'items' => [['title' => 'Leather Jacket', 'description' => null, 'qty' => 1, 'price' => 1234.5, 'subtotal' => 1234.5, 'url' => null, 'purchasableId' => null]],
    ]);
    $emailLanguage = null;
    $handler = static function(ResolveLanguageEvent $event) use (&$emailLanguage): void {
        $event->language = $emailLanguage;
    };
    Event::on(EmailRenderer::class, EmailRenderer::EVENT_RESOLVE_LANGUAGE, $handler);

    try {
        $emailLanguage = 'de-DE';
        $german = renderEmail(['subject' => 'Total {cartTotal}'], $cart);
        $emailLanguage = 'en-US';
        $english = renderEmail(['subject' => 'Total {cartTotal}'], $cart);
    } finally {
        Event::off(EmailRenderer::class, EmailRenderer::EVENT_RESOLVE_LANGUAGE, $handler);
    }

    expect($german->subject)->toContain('1.234,50')
        ->and($german->html)->toContain('1.234,50')
        ->and($german->text)->toContain('1.234,50')
        ->and($german->html)->not->toContain('€1,234.50')
        ->and($english->subject)->toContain('€1,234.50')
        ->and($english->html)->toContain('€1,234.50')
        ->and($english->text)->toContain('€1,234.50')
        ->and(Craft::$app->getFormatter())->toBe($formatter)
        ->and(Craft::$app->language)->toBe($language);
});

it('gives the plain text version the message as typed, without HTML entities', function() {
    $cart = CartSummary::sample();
    $cart->firstName = "O'Brien";
    $rendered = renderEmail(['message' => "Don't forget your cart, {firstName} & we've saved it for you. \"Smith & Co\"\n\nThanks,\nThe team"], $cart);

    expect($rendered->html)->toContain('<p>Don&#039;t forget your cart, O&#039;Brien &amp; we&#039;ve saved it for you. &quot;Smith &amp; Co&quot;</p>')
        ->and($rendered->text)->toContain("Don't forget your cart, O'Brien & we've saved it for you. \"Smith & Co\"\n\nThanks,\nThe team\n")
        ->and($rendered->text)->not->toContain('&#039;')
        ->and($rendered->text)->not->toContain('&amp;');

    // A message that already holds markup is converted the same way as a template without a plain text template.
    $rendered = renderEmail(['message' => '<p>Tom &amp; Jerry&#039;s <a href="https://shop.test/sale">sale</a></p><p>See you soon</p>']);

    expect($rendered->text)->toContain("Tom & Jerry's sale (https://shop.test/sale)\n\nSee you soon\n");
});

it('renders the plain text template from the custom email templates guide without HTML entities', function() {
    $directory = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/guide';
    @mkdir($directory, 0775, true);
    file_put_contents($directory . '/html.twig', '<h1>{{ heading }}</h1>{{ message }}');
    file_put_contents($directory . '/text.twig', <<<'TWIG'
{% autoescape false %}
{{ heading }}

{{ messageText }}

{% for item in cart.items %}
- {{ item.title }} × {{ item.qty }}: {{ cart.formatMoney(item.subtotal) }}
{% endfor %}

{{ buttonLabel }}: {{ recoverUrl }}

{{ 'Unsubscribe from cart reminders' | t }}: {{ unsubscribeUrl }}
{% endautoescape %}
TWIG);

    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Guide', 'handle' => 'guide', 'htmlTemplate' => '_emails/guide/html', 'textTemplate' => '_emails/guide/text']);
    $templates->saveTemplate($template);

    try {
        $rendered = renderEmail(['emailTemplateId' => $template->id, 'message' => "Don't forget your cart, {firstName} & we've saved it.\n\nThanks,\nThe team"]);

        expect($rendered->text)->toContain("Don't forget your cart, Amelia & we've saved it.\n\nThanks,\nThe team\n");
    } finally {
        $templates->deleteTemplate($templates->getTemplateByHandle('guide'));
        @unlink($directory . '/html.twig');
        @unlink($directory . '/text.twig');
        @rmdir($directory);
    }
});

it('keeps a message changed by a defineVariables listener in the plain text version', function() {
    $handler = function(verbb\abandonedcart\events\DefineEmailVariablesEvent $event) {
        $event->variables['message'] = craft\helpers\Template::raw($event->variables['message'] . '<p>Free returns &amp; exchanges.</p>');
    };

    yii\base\Event::on(verbb\abandonedcart\services\EmailRenderer::class, verbb\abandonedcart\services\EmailRenderer::EVENT_DEFINE_VARIABLES, $handler);

    try {
        $rendered = renderEmail([]);

        expect($rendered->text)->toContain("Hi Amelia,\n\nYour cart is still waiting.\n\nFree returns & exchanges.\n");
    } finally {
        yii\base\Event::off(verbb\abandonedcart\services\EmailRenderer::class, verbb\abandonedcart\services\EmailRenderer::EVENT_DEFINE_VARIABLES, $handler);
    }
});

it('keeps the resolved language when a site request renders the email', function() {
    // A queue run started by a visitor's page view renders in a site request, where switching the current site also
    // switches the app language to that site's.
    $request = Craft::$app->getRequest();
    Craft::$app->set('request', new class() extends Request {
        public function getIsSiteRequest(): bool
        {
            return true;
        }
    });
    $handler = static function($event): void {
        $event->language = 'de';
    };
    Event::on(EmailRenderer::class, EmailRenderer::EVENT_RESOLVE_LANGUAGE, $handler);
    $language = Craft::$app->language;

    try {
        $rendered = renderEmail([], CartSummary::sample(Craft::$app->getSites()->getPrimarySite()->id));
    } finally {
        Event::off(EmailRenderer::class, EmailRenderer::EVENT_RESOLVE_LANGUAGE, $handler);
        Craft::$app->set('request', $request);
    }

    expect(Craft::$app->getSites()->getPrimarySite()->language)->not->toBe('de')
        ->and($rendered->html)->toContain('<html lang="de">')
        ->and(Craft::$app->language)->toBe($language);
});

it('sends a template’s own plain text version with the bundled HTML when its HTML Template is blank', function() {
    $directory = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/plain-text-only';
    @mkdir($directory, 0775, true);
    file_put_contents($directory . '/text.twig', '{% autoescape false %}CUSTOM TEXT {{ heading }}{% endautoescape %}');

    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Plain Text Only', 'handle' => 'plainTextOnly', 'textTemplate' => '_emails/plain-text-only/text']);

    expect($templates->saveTemplate($template))->toBeTrue();

    try {
        $rendered = renderEmail(['emailTemplateId' => $template->id]);

        expect($template->getUsesBundledDesign())->toBeTrue()
            ->and($rendered->text)->toBe('CUSTOM TEXT You left something behind')
            ->and($rendered->html)->toContain('Leather Card Wallet')
            ->and($rendered->html)->toContain('https://shop.test/recover/abc');

        // Send Test renders the same way.
        $email = new Email([
            'sequenceId' => AbandonedCart::$plugin->getSequences()->getFallbackSequence()->id,
            'subject' => 'Your cart is saved',
            'heading' => 'You left something behind',
            'emailTemplateId' => $template->id,
        ]);
        $mailFolder = Craft::$app->getPath()->getRuntimePath() . '/mail';
        $before = glob($mailFolder . '/*.eml') ?: [];

        expect(AbandonedCart::$plugin->getAttempts()->sendTest($email, 'plain-text-only@example.test'))->toBeTrue();

        $sent = array_values(array_diff(glob($mailFolder . '/*.eml') ?: [], $before));

        expect($sent)->toHaveCount(1)
            ->and(file_get_contents($sent[0]))->toContain('CUSTOM TEXT You left something behind');
    } finally {
        if ($saved = $templates->getTemplateByHandle('plainTextOnly')) {
            $templates->deleteTemplate($saved);
        }

        @unlink($directory . '/text.twig');
        @rmdir($directory);
    }
});

it('sends the bundled plain text version when a template’s plain text file can’t be found and its HTML Template is blank', function() {
    $directory = Craft::$app->getPath()->getSiteTemplatesPath() . '/_emails/plain-text-missing';
    $templates = AbandonedCart::$plugin->getEmailTemplates();
    $template = new EmailTemplate(['name' => 'Plain Text Missing', 'handle' => 'plainTextMissing', 'textTemplate' => '_emails/plain-text-missing/text']);

    expect($templates->saveTemplate($template))->toBeTrue();

    try {
        // Before the plain text path was used with the bundled design, these templates sent the bundled plain text
        // version whether or not the file existed, so a missing file keeps doing that rather than failing the email.
        $bundled = renderEmail([]);
        $rendered = renderEmail(['emailTemplateId' => $template->id]);

        expect($rendered->text)->toBe($bundled->text)
            ->and($rendered->text)->toContain('Return to your cart: https://shop.test/recover/abc')
            ->and($rendered->html)->toBe($bundled->html)
            ->and($rendered->html)->toContain('Leather Card Wallet');

        // A file that exists but can't render still fails, as a site HTML template does.
        @mkdir($directory, 0775, true);
        file_put_contents($directory . '/text.twig', '{% include "_emails/plain-text-missing/partial" %}');

        expect(fn() => renderEmail(['emailTemplateId' => $template->id]))->toThrow(Twig\Error\Error::class);
    } finally {
        if ($saved = $templates->getTemplateByHandle('plainTextMissing')) {
            $templates->deleteTemplate($saved);
        }

        @unlink($directory . '/text.twig');
        @rmdir($directory);
    }
});
