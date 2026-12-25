<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;

use Craft;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use craft\web\View;

use DateTime;
use yii\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

/**
 * The customer-facing side: recovery links and unsubscribing.
 */
class RecoveryController extends Controller
{
    // Constants
    // =========================================================================

    // What a 4.x link needs to restore its cart, along with `recovery`, which is added for a customer who has to sign in.
    private const LEGACY_LINK_PARAMS = ['number', 'couponCode', 'recovery'];


    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['restore', 'restore-legacy', 'unsubscribe'];


    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // The signed token authorises unsubscribing, and one-click mail clients post without a CSRF token.
        if ($action->id === 'unsubscribe') {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    public function actionRestore(string $token): Response
    {
        $resolved = AbandonedCart::$plugin->getRecoveries()->resolveRecoverToken($token);

        if (!$resolved) {
            return $this->_page('notFound', 404);
        }

        [$recovery, $attempt] = $resolved;

        return $this->_restore($recovery, $recovery->getOrder(), $attempt?->getDiscountCode(), $attempt, $this->request->getQueryParamsWithoutPath());
    }

    /**
     * Links in emails sent by 4.x keep working until their cart's recovery period would have ended.
     */
    public function actionRestoreLegacy(): Response
    {
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $security = Craft::$app->getSecurity();
        $number = (string)$this->request->getQueryParam('number');
        $order = $number ? Order::find()->number($number)->status(null)->one() : null;
        $recovery = null;

        // From Commerce 5.7.10, a cart can get a new number as its customer signs in, and then the number in the link
        // finds nothing. A customer this link sent to sign in comes back with its recovery, which still has the cart.
        if (!$order) {
            $uid = $security->validateData((string)$this->request->getQueryParam('recovery'));
            $recovery = $uid ? $recoveries->getRecoveryByUid($uid) : null;
            $order = $recovery?->getOrder();
        }

        if (!$order || $order->isCompleted) {
            return $this->_page($order ? 'alreadyCompleted' : 'notFound', $order ? 200 : 404);
        }

        $recovery ??= $this->_findRecoveryForOrder($order);

        if (!$recovery) {
            return $this->_page('expired', 410);
        }

        $returnParams = ['recovery' => $security->hashData($recovery->uid)];
        $addedParams = array_diff_key($this->request->getQueryParamsWithoutPath(), array_flip(self::LEGACY_LINK_PARAMS));

        return $this->_restore($recovery, $order, $this->request->getQueryParam('couponCode'), $this->_getLastLegacyAttempt($recovery), $addedParams, $returnParams);
    }

    public function actionUnsubscribe(string $token): Response
    {
        $recoveries = AbandonedCart::$plugin->getRecoveries();
        $customer = $recoveries->resolveUnsubscribeToken($token);

        if (!$customer) {
            return $this->_page('notFound', 404);
        }

        // A form in the Page Template's layout, such as a login form, posts to this URL with its own `action` param. When
        // that action fails, Craft carries on to this page with the same request, which isn't the customer confirming.
        // The param is checked rather than `getIsActionRequest()`, which Craft's set password action turns off first.
        $isOtherForm = $this->request->getParam('action') !== null;

        // Mail filters open every link in an email, so opening the link only asks; posting the form unsubscribes.
        if (!$this->request->getIsPost() || $isOtherForm) {
            // A customer on Do Not Email who has also unsubscribed sees the page they saw when they unsubscribed.
            $isUnsubscribedUnderDoNotEmail = $customer->status === Customer::STATUS_DO_NOT_EMAIL && ($customer->previousStatus['status'] ?? null) === Customer::STATUS_UNSUBSCRIBED;

            if ($customer->status === Customer::STATUS_UNSUBSCRIBED || $isUnsubscribedUnderDoNotEmail) {
                return $this->_page('unsubscribed', 200, ['customer' => $customer]);
            }

            return $this->_page('unsubscribe', 200, ['customer' => $customer, 'token' => $token]);
        }

        // A customer on Do Not Email can still unsubscribe, so they stay unsubscribed once Do Not Email is removed.
        if ($customer->status !== Customer::STATUS_UNSUBSCRIBED) {
            AbandonedCart::$plugin->getCustomers()->changeStatus($customer, Customer::STATUS_UNSUBSCRIBED, Customer::SOURCE_UNSUBSCRIBE);
        }

        // One-click unsubscribes from Gmail and Yahoo expect a plain success response.
        if ($this->request->getBodyParam('List-Unsubscribe') === 'One-Click') {
            return $this->asRaw('');
        }

        return $this->_page('unsubscribed', 200, ['customer' => $customer]);
    }


    // Private Methods
    // =========================================================================

    /**
     * `$addedParams` are the link's query params that aren't the plugin's own, such as campaign tracking a plugin or an
     * email service added, and go on to the Return Page. `$returnParams` are added to the link's URL for a customer who
     * has to sign in before they come back to it.
     */
    private function _restore(Recovery $recovery, ?Order $order, ?string $couponCode, mixed $attempt, array $addedParams = [], array $returnParams = []): Response
    {
        $recoveries = AbandonedCart::$plugin->getRecoveries();

        if (!$order) {
            $recoveries->recordVisit($recovery, $attempt, 'orderUnavailable');

            return $this->_page('notFound', 404);
        }

        // An order from a different cart also recovers this cart, but leaves it incomplete, so its links still restore it.
        if ($order->isCompleted) {
            $recoveries->recordVisit($recovery, $attempt, 'alreadyCompleted');

            return $this->_page('alreadyCompleted');
        }

        if ($recovery->expiresAt && $recovery->expiresAt < new DateTime()) {
            $recoveries->recordVisit($recovery, $attempt, 'expired');

            return $this->_page('expired', 410);
        }

        if (!$order->getLineItems()) {
            $recoveries->recordVisit($recovery, $attempt, 'cartEmpty');

            return $this->_page('cartEmpty');
        }

        // A newer cart from another store can take over the recovery, so a link in an email already sent can open on a
        // site of a different store. Commerce only finds carts in the current site's store, so the link is followed
        // again on a site of the cart's own store, with the cart's own site preferred.
        if ($order->storeId !== Commerce::getInstance()->getStores()->getCurrentStore()->id) {
            $site = $this->_getStoreSite($order);
            $baseUrl = rtrim((string)$site?->getBaseUrl(), '/') . '/';
            $url = $site ? UrlHelper::siteUrl($this->request->getPathInfo(), $this->request->getQueryParamsWithoutPath(), parse_url($baseUrl, PHP_URL_SCHEME) ?: null, $site->id) : null;

            // A URL outside that site's base URL, as Craft builds for a site with a base path when it adds the script
            // name to URLs, would open on this site again and loop, so the cart can't be reopened from here.
            if (!$url || !str_starts_with($url, $baseUrl)) {
                $recoveries->recordVisit($recovery, $attempt, 'orderUnavailable');

                return $this->_page('notFound', 404);
            }

            return $this->redirect($url);
        }

        // A cart that belongs to an account only reopens for that account, so a forwarded email can't expose it.
        $owner = $order->getCustomer();
        $user = Craft::$app->getUser();

        if ($owner && $owner->getIsCredentialed() && $user->getId() !== $owner->id) {
            $recoveries->recordVisit($recovery, $attempt, 'signInRequired');

            // Craft's login page sends a signed-in visitor straight back to the return URL, which would loop between
            // it and this link. Someone signed in to another account is asked to sign out and follow the link again.
            if (!$user->getIsGuest()) {
                return $this->_page('otherAccount', 403);
            }

            $user->setReturnUrl(UrlHelper::urlWithParams($this->request->getAbsoluteUrl(), $returnParams));

            return $this->redirect(UrlHelper::siteUrl(Craft::$app->getConfig()->getGeneral()->getLoginPath() ?: 'login'));
        }

        $itemsBefore = $this->_getCartItems($order);
        $recoveries->reopenCart($order, $couponCode);

        // Reopening saves the cart when it applies the discount code or brings the cart up to date for this visitor,
        // and Commerce removes items that can no longer be bought, such as a disabled or sold-out product, as it saves.
        if (!$order->getLineItems()) {
            $recoveries->recordVisit($recovery, $attempt, 'cartEmpty');

            return $this->_page('cartEmpty');
        }

        $recoveries->recordVisit($recovery, $attempt, 'restored');

        // Commerce also lowers quantities to what's in stock and updates prices as it saves, so the customer is only told
        // that nothing changed when the items, quantities and prices are the same. Commerce's own notices can't answer
        // this, because they stay on the cart until they're dismissed and may be about an earlier change.
        $notice = $this->_getCartItems($order) == $itemsBefore
            ? Craft::t('abandoned-cart', 'Welcome back. Your cart is just as you left it.')
            : Craft::t('abandoned-cart', 'Welcome back. Some items or prices in your cart have changed since you left.');
        Craft::$app->getSession()->setNotice($notice);

        return $this->redirect($this->_getReturnPageUrl($recovery, $addedParams));
    }

    /**
     * The Return Page's own params are kept when the link has one of the same name, because the page may rely on them.
     */
    private function _getReturnPageUrl(Recovery $recovery, array $addedParams): string
    {
        $returnUrl = $recovery->getSequence()?->getReturnUrl() ?? AbandonedCart::$plugin->getSettings()->getReturnUrl() ?? '';
        $url = UrlHelper::isFullUrl($returnUrl) ? $returnUrl : UrlHelper::siteUrl($returnUrl);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $ownParams);

        return UrlHelper::urlWithParams($url, array_diff_key($addedParams, $ownParams));
    }

    /**
     * How many of each item the cart has at each price, to tell whether Commerce changed them. Discounts, shipping and
     * tax aren't included, because Commerce adds them to the order as adjustments. Options aren't compared, because only
     * a plugin changes them when a cart is saved, which can also make Commerce merge two lines of the same item.
     */
    private function _getCartItems(Order $order): array
    {
        $items = [];

        foreach ($order->getLineItems() as $lineItem) {
            // Custom line items have no purchasable.
            $key = implode('|', [$lineItem->purchasableId ?? $lineItem->getSku(), $lineItem->getSalePrice()]);
            $items[$key] = ($items[$key] ?? 0) + $lineItem->qty;
        }

        return $items;
    }

    private function _findRecoveryForOrder(Order $order): ?Recovery
    {
        $id = (new Query())
            ->select(['id'])
            ->from([Table::RECOVERIES])
            ->where(['orderId' => $order->id])
            ->orderBy(['abandonedAt' => SORT_DESC])
            ->scalar();

        return $id ? AbandonedCart::$plugin->getRecoveries()->getRecoveryById((int)$id) : null;
    }

    /**
     * Finds the last reminder 4.x sent the cart. A 4.x link can only have come from a 4.x reminder, and both of its
     * reminders carried the same link, so following it counts as a click on the later one, as the upgrade does for
     * clicks made before it. Emails 5.x sent after the upgrade have their own links. Without a 4.x email, the click
     * goes uncredited.
     */
    private function _getLastLegacyAttempt(Recovery $recovery): ?Attempt
    {
        // The upgrade imported the emails 4.x sent, all dated before it ran. A fresh 5.x install records the upgrade as
        // applied when it installs, so none of its emails predates it.
        $upgradedAt = DateTimeHelper::toDateTime((new Query())
            ->select(['applyTime'])
            ->from([CraftTable::MIGRATIONS])
            ->where(['track' => 'plugin:abandoned-cart', 'name' => 'm261106_000000_upgrade_to_5'])
            ->scalar());

        if (!$upgradedAt) {
            return null;
        }

        $sent = array_filter($recovery->getAttempts(), static fn(Attempt $attempt): bool => $attempt->status === Attempt::STATUS_SENT && $attempt->sentAt && $attempt->sentAt < $upgradedAt);

        return $sent ? end($sent) : null;
    }

    /**
     * Returns an enabled site with URLs that belongs to the order's store, preferring the site the cart was made on.
     */
    private function _getStoreSite(Order $order): ?Site
    {
        $stores = Commerce::getInstance()->getStores();
        $sites = array_filter(Craft::$app->getSites()->getAllSites(false), fn(Site $site) => $site->hasUrls && $stores->getStoreBySiteId($site->id)?->id === $order->storeId);

        return ArrayHelper::firstWhere($sites, 'id', $order->orderSiteId) ?? ArrayHelper::firstValue($sites);
    }

    private function _page(string $page, int $status = 200, array $variables = []): Response
    {
        $this->response->setStatusCode($status);

        $site = Craft::$app->getSites()->getCurrentSite();
        $variables += [
            'page' => $page,
            'siteName' => $site->getName(),
            'homeUrl' => $site->getBaseUrl() ?: UrlHelper::siteUrl(),
            'actionUrl' => $this->request->getAbsoluteUrl(),
        ];

        $view = Craft::$app->getView();
        $body = $view->renderTemplate('abandoned-cart/_special/customer/content', $variables, View::TEMPLATE_MODE_CP);
        $layout = AbandonedCart::$plugin->getSettings()->customerPageTemplate;

        // Inside the site's own layout when one is set, so these pages look like the rest of the store. It's rendered as
        // a page, like the site's own pages, because only then does Craft output the CSS, JS and head tags the layout
        // registers. The wrapper template isn't registered for control panel requests (see AbandonedCart::init()). Its
        // name includes `.twig`, because site pages only try the extensions in `defaultTemplateExtensions`, which can leave it out.
        $wrapper = 'abandoned-cart/_customer-page.twig';

        if ($layout && $view->doesTemplateExist($layout, View::TEMPLATE_MODE_SITE) && $view->doesTemplateExist($wrapper, View::TEMPLATE_MODE_SITE)) {
            $html = $view->renderPageTemplate($wrapper, ['layout' => $layout, 'body' => $body], View::TEMPLATE_MODE_SITE);
        } else {
            $html = $view->renderTemplate('abandoned-cart/_special/customer/page', $variables + ['body' => $body], View::TEMPLATE_MODE_CP);
        }

        return $this->asRaw($html);
    }
}
