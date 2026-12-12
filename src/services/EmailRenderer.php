<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\events\DefineEmailVariablesEvent;
use verbb\abandonedcart\events\ResolveLanguageEvent;
use verbb\abandonedcart\models\CartSummary;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\RenderedEmail;

use Craft;
use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\helpers\Template;
use craft\mail\Message;
use craft\web\View;

use Throwable;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

class EmailRenderer extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_DEFINE_VARIABLES = 'defineVariables';
    public const EVENT_RESOLVE_LANGUAGE = 'resolveLanguage';

    public const BUNDLED_HTML_TEMPLATE = 'abandoned-cart/_special/email/html';
    public const BUNDLED_TEXT_TEMPLATE = 'abandoned-cart/_special/email/text';

    // App components that format numbers, money and dates. Craft creates them once per request from the language at
    // the time, so changing the language alone leaves them formatting in the run's original locale.
    private const LOCALE_COMPONENTS = ['locale', 'formattingLocale', 'formatter'];


    // Public Methods
    // =========================================================================

    /**
     * Renders an email for a cart. `$urls` holds `recoverUrl` and `unsubscribeUrl`; previews and tests pass placeholders.
     */
    public function render(Email $email, CartSummary $cart, ?Order $order = null, array $urls = [], bool $isTest = false): RenderedEmail
    {
        $view = Craft::$app->getView();
        $originalMode = $view->getTemplateMode();
        $originalLanguage = Craft::$app->language;
        $originalLocale = $this->_getLocaleComponents();
        $language = $this->_resolveLanguage($cart, $order);
        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $cartSite = $cart->siteId ? $sites->getSiteById($cart->siteId) : null;
        $originalSiteTwig = null;
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $originalGenerateTransforms = $generalConfig->generateTransformsBeforePageLoad;

        try {
            // Generate image transforms now, as Craft and Commerce do for their emails. Otherwise a transform that doesn't
            // exist yet gets a temporary action URL, which breaks in the sent email once Craft's transform index is cleared.
            $generalConfig->generateTransformsBeforePageLoad = true;

            // Templates see the cart's own site, so `siteUrl`, `currentSite` and site-specific content are right.
            if ($cartSite) {
                $sites->setCurrentSite($cartSite);
            }

            // Set after the site switch, which resets the language to the site's own in a site request, such as a
            // queue run started by a visitor's page view.
            Craft::$app->language = $language;
            $this->_switchLocale($language);

            $tokens = $this->getTokens($email, $cart);
            $subject = $this->_renderText((string)$email->subject, $tokens, $order);
            $previewText = $this->_renderText((string)$email->previewText, $tokens, $order);
            $variables = $this->_getVariables($email, $cart, $order, $urls, $tokens, $isTest, $subject, $previewText);
            $template = $email->getEmailTemplate();
            $usesBundledDesign = !$template || $template->getUsesBundledDesign();
            $textTemplate = $template?->textTemplate;

            // The bundled design used to ignore the plain text path, so a template saved with a path whose file was
            // never created sent the bundled plain text version. Keep sending it rather than failing every email.
            // Checked with the cart's site current, so site-specific template folders resolve as they will for the
            // render. A file that exists but can't render still fails, and System Status reports the missing file.
            if ($usesBundledDesign && $textTemplate && !$view->doesTemplateExist($textTemplate, View::TEMPLATE_MODE_SITE)) {
                Craft::warning('Abandoned Cart couldn’t find the plain text template “' . $textTemplate . '”, so the bundled one was used.', __METHOD__);
                $textTemplate = null;
            }

            if ($usesBundledDesign) {
                $view->setTemplateMode(View::TEMPLATE_MODE_CP);
                $html = $view->renderTemplate(self::BUNDLED_HTML_TEMPLATE, $variables);

                // A template with only a plain text path sends the bundled HTML with its own plain text version.
                if (!$textTemplate) {
                    $text = $view->renderTemplate(self::BUNDLED_TEXT_TEMPLATE, $variables);
                }
            }

            if (!$usesBundledDesign || $textTemplate) {
                $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

                // Twig works out globals such as `siteUrl`, `siteName` and global sets once per environment, so the
                // cached one keeps the site it first rendered for. Render another site's cart with a fresh one, as
                // Craft's mailer does when it sends a message for another site.
                if ($cartSite && $cartSite->id !== $originalSite->id) {
                    $originalSiteTwig = $view->getTwig();
                    $view->setTwig($view->createTwig());
                }

                if (!$usesBundledDesign) {
                    $html = $view->renderTemplate($template->htmlTemplate, $variables);
                }

                $text = $textTemplate ? $view->renderTemplate($textTemplate, $variables) : $this->htmlToText($html);
            }
        } finally {
            // `setTwig()` replaces the environment for the current mode, so put the site one back in site mode.
            if ($originalSiteTwig) {
                $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
                $view->setTwig($originalSiteTwig);
            }

            $view->setTemplateMode($originalMode);
            $sites->setCurrentSite($originalSite);
            Craft::$app->language = $originalLanguage;
            $this->_restoreLocaleComponents($originalLocale);
            $generalConfig->generateTransformsBeforePageLoad = $originalGenerateTransforms;
        }

        return new RenderedEmail([
            'subject' => $subject,
            'previewText' => $previewText,
            'html' => $html,
            'text' => trim($text),
            'recoverUrl' => $urls['recoverUrl'] ?? '',
            'unsubscribeUrl' => $urls['unsubscribeUrl'] ?? '',
        ]);
    }

    /**
     * The values staff can put in a subject or message, written as `{firstName}`.
     */
    public function getTokens(Email $email, CartSummary $cart): array
    {
        $site = $cart->siteId ? Craft::$app->getSites()->getSiteById($cart->siteId) : Craft::$app->getSites()->getPrimarySite();

        return [
            'firstName' => $cart->firstName ?: Craft::t('abandoned-cart', 'there'),
            'lastName' => (string)$cart->lastName,
            'fullName' => $cart->getFullName(),
            'email' => (string)$cart->email,
            'storeName' => $this->getStoreName($cart),
            'siteName' => (string)$site?->getName(),
            'cartTotal' => $cart->formatMoney($cart->total),
            'itemCount' => (string)$cart->itemCount,
            'discountCode' => (string)$email->discountCode,
        ];
    }

    public static function tokenLabels(): array
    {
        return [
            'firstName' => Craft::t('abandoned-cart', 'First name'),
            'lastName' => Craft::t('abandoned-cart', 'Last name'),
            'fullName' => Craft::t('abandoned-cart', 'Full name'),
            'email' => Craft::t('app', 'Email'),
            'storeName' => Craft::t('abandoned-cart', 'Store name'),
            'siteName' => Craft::t('abandoned-cart', 'Site name'),
            'cartTotal' => Craft::t('abandoned-cart', 'Cart total'),
            'itemCount' => Craft::t('abandoned-cart', 'Item count'),
            'discountCode' => Craft::t('abandoned-cart', 'Discount code'),
        ];
    }

    public function getStoreName(CartSummary $cart): string
    {
        if ($cart->storeId && ($store = Commerce::getInstance()?->getStores()->getStoreById($cart->storeId))) {
            return (string)$store->getName();
        }

        $site = $cart->siteId ? Craft::$app->getSites()->getSiteById($cart->siteId) : Craft::$app->getSites()->getPrimarySite();

        return (string)$site?->getName();
    }

    public function getStoreAddress(CartSummary $cart): ?string
    {
        try {
            $storeId = $cart->storeId ?? Commerce::getInstance()?->getStores()->getPrimaryStore()?->id;
            $address = $storeId ? Commerce::getInstance()->getStoreSettings()->getStoreSettingsById($storeId)->getLocationAddress() : null;
        } catch (Throwable) {
            $address = null;
        }

        if (!$address) {
            return null;
        }

        $lines = array_filter([
            $address->organization,
            $address->addressLine1,
            $address->addressLine2,
            trim(implode(' ', array_filter([$address->locality, $address->administrativeArea, $address->postalCode]))),
        ]);

        // Commerce saves a placeholder location with only a country ("US") for every store until its address is
        // filled in, so a country on its own means there's no address to show.
        if (!$lines) {
            return null;
        }

        $lines[] = $address->countryCode;

        return implode(', ', array_filter($lines));
    }

    public function applyHeaders(Message $message, RenderedEmail $rendered): void
    {
        if ($rendered->unsubscribeUrl) {
            // Gmail and Yahoo unsubscribe in one click from the inbox, without opening the confirm page.
            $message->setHeader('List-Unsubscribe', '<' . $rendered->unsubscribeUrl . '>');
            $message->setHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
    }

    public function htmlToText(string $html): string
    {
        $html = preg_replace('#<(head|style|script)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        // A `<` that can't start a tag, as in "Orders <$50 ship free", is text in a browser. Encode it so
        // `strip_tags()` keeps it rather than removing everything up to the next `>`, and the entity decode below
        // restores it.
        $html = preg_replace('#<(?![a-z/!?])#i', '&lt;', $html) ?? $html;
        $html = preg_replace_callback('#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', static function(array $match): string {
            $label = trim(strip_tags($match[3]));
            $url = html_entity_decode($match[2]);

            // An image button has no text after its markup is stripped. Keep its destination in the plain text email.
            if ($label === '' && !str_starts_with($url, '#') && preg_match('/<img\b/i', $match[3])) {
                return $url;
            }

            return $label && $label !== $url && !str_starts_with($url, '#') ? "{$label} ({$url})" : $label;
        }, $html) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|h[1-6]|tr|li|table)>#i', "\n\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }


    // Private Methods
    // =========================================================================

    private function _getVariables(Email $email, CartSummary $cart, ?Order $order, array $urls, array $tokens, bool $isTest, string $subject, string $previewText): array
    {
        $templates = AbandonedCart::$plugin->getTemplates();
        $hasMarkup = $this->_hasMarkup((string)$email->message);

        // Token values are plain text, so encode them for a message written as HTML. A plain message is encoded below.
        $message = $templates->renderTokens((string)$email->message, $hasMarkup ? array_map(static fn(string $value): string => Html::encode($value), $tokens) : $tokens);

        // A message without markup is plain text from the editor or the 4.x upgrade, so keep its paragraphs. Check the
        // message as written, before tokens are replaced, so a customer's name or another value can't change how it
        // renders. Plain text templates get `messageText` as well, because Twig can strip the HTML version's tags but
        // can't decode the entities that encoding leaves, such as `&#039;` for an apostrophe.
        if ($message !== '' && !$hasMarkup) {
            $paragraphs = array_map('trim', preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $message))) ?: []);
            $messageText = implode("\n\n", $paragraphs);
            $message = implode('', array_map(static fn(string $paragraph): string => '<p>' . nl2br(Html::encode($paragraph)) . '</p>', $paragraphs));
        } else {
            $messageText = $this->htmlToText($message);
        }

        $recoverUrl = $urls['recoverUrl'] ?? '#';
        $site = $cart->siteId ? Craft::$app->getSites()->getSiteById($cart->siteId) : Craft::$app->getSites()->getPrimarySite();

        $variables = [
            'email' => $email,
            'subject' => $subject,
            'previewText' => $previewText,
            'heading' => $templates->renderTokens((string)$email->heading, $tokens),
            'message' => Template::raw($message),
            'messageText' => $messageText,
            'buttonLabel' => $templates->renderTokens((string)($email->buttonLabel ?: Craft::t('abandoned-cart', 'Return to your cart')), $tokens),
            'discountCode' => $email->discountCode,
            'cart' => $cart,
            'order' => $order,
            'site' => $site,
            'storeName' => $tokens['storeName'],
            'storeAddress' => $this->getStoreAddress($cart),
            'recoverUrl' => $recoverUrl,
            'unsubscribeUrl' => $urls['unsubscribeUrl'] ?? '#',
            'isTest' => $isTest,
        ];

        // Templates written for 4.x read these names, so upgraded stores keep working while they update.
        if (AbandonedCart::$plugin->getSettings()->compatibilityMode) {
            $variables['discount'] = $email->discountCode ?: false;
            // 4.x templates write `siteUrl ~ checkoutLink`, so the link is relative to the site URL.
            $siteUrl = UrlHelper::siteUrl();
            $variables['checkoutLink'] = str_starts_with($recoverUrl, $siteUrl) ? substr($recoverUrl, strlen($siteUrl)) : $recoverUrl;
            $variables['currentSite'] = $site;
        }

        if ($this->hasEventHandlers(self::EVENT_DEFINE_VARIABLES)) {
            $event = new DefineEmailVariablesEvent(['email' => $email, 'cart' => $cart, 'order' => $order, 'variables' => $variables]);
            $this->trigger(self::EVENT_DEFINE_VARIABLES, $event);
            $variables = $event->variables;

            // A listener that changes only `message` still sees its change in the plain text version.
            if ((string)($variables['message'] ?? '') !== $message && ($variables['messageText'] ?? null) === $messageText) {
                $variables['messageText'] = $this->htmlToText((string)($variables['message'] ?? ''));
            }
        }

        return $variables;
    }

    /**
     * Whether a message holds HTML tags or comments. A `<` only counts as a tag when a tag name and a closing `>`
     * follow it, so text such as "We <3 our customers", "Orders <$50 ship free" or an address in angle brackets stays
     * plain. `strip_tags()` treats every one of those as a tag.
     */
    private function _hasMarkup(string $message): bool
    {
        return (bool)preg_match('#</?[a-z][a-z0-9-]*(?:[\s/][^>]*)?>|<!--#i', $message);
    }

    private function _renderText(string $text, array $tokens, ?Order $order): string
    {
        $templates = AbandonedCart::$plugin->getTemplates();

        // Subjects carried over from 4.x can contain Twig, which renders sandboxed. Check the text as written, and pass
        // token values to Twig as variables, so only the text staff wrote is ever rendered.
        if (str_contains($text, '{{') || str_contains($text, '{%')) {
            $references = [];

            foreach (array_keys($tokens) as $token) {
                $references[$token] = '{{ _tokens.' . $token . ' }}';
            }

            $text = $templates->renderSandboxedString($templates->renderTokens($text, $references), ['order' => $order, '_tokens' => $tokens]);
        } else {
            $text = $templates->renderTokens($text, $tokens);
        }

        return trim(StringHelper::collapseWhitespace($text));
    }

    /**
     * Switches the locale components to the email's language, so money, numbers and dates format the way the customer
     * reads them, as in Commerce's own order emails.
     */
    private function _switchLocale(string $language): void
    {
        $locale = Craft::$app->getI18n()->getLocaleById($language);

        Craft::$app->set('locale', $locale);
        Craft::$app->set('formattingLocale', $locale);
        Craft::$app->set('formatter', $locale->getFormatter());
    }

    /**
     * The locale components as they are now: the instance when one has been created, or else its definition, so
     * restoring them leaves anything not yet created to be created later as usual.
     */
    private function _getLocaleComponents(): array
    {
        $definitions = Craft::$app->getComponents();
        $components = [];

        foreach (self::LOCALE_COMPONENTS as $id) {
            $components[$id] = Craft::$app->has($id, true) ? Craft::$app->get($id) : ($definitions[$id] ?? null);
        }

        return $components;
    }

    private function _restoreLocaleComponents(array $components): void
    {
        foreach ($components as $id => $component) {
            Craft::$app->set($id, $component);
        }
    }

    private function _resolveLanguage(CartSummary $cart, ?Order $order): string
    {
        $site = $cart->siteId ? Craft::$app->getSites()->getSiteById($cart->siteId) : null;
        $language = $order?->orderLanguage ?: $site?->language ?: Craft::$app->language;

        if ($this->hasEventHandlers(self::EVENT_RESOLVE_LANGUAGE)) {
            $event = new ResolveLanguageEvent(['cart' => $cart, 'order' => $order, 'language' => $language]);
            $this->trigger(self::EVENT_RESOLVE_LANGUAGE, $event);
            $language = $event->language;
        }

        return $language;
    }
}
