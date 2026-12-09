<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\events\ResolveLanguageEvent;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\services\EmailRenderer;

use yii\base\Event;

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

it('renders Twig carried over in 4.x subjects inside the sandbox', function() {
    $rendered = renderEmail(['subject' => 'Still deciding, {{ "friend" | upper }}?']);

    expect($rendered->subject)->toBe('Still deciding, FRIEND?');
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
