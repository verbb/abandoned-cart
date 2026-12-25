<?php
namespace verbb\abandonedcart\models;

use verbb\abandonedcart\helpers\LineItems;

use Craft;
use craft\base\Model;

use craft\commerce\base\PurchasableInterface;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin as Commerce;

/**
 * The cart as email templates see it: plain values, so a custom template works the same for a real cart, a preview
 * and a test send. The Commerce order is also available to templates as `order` when there is one.
 */
class CartSummary extends Model
{
    // Properties
    // =========================================================================

    public ?string $email = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public ?string $number = null;
    public ?int $siteId = null;
    public ?int $storeId = null;
    public ?string $currency = null;
    public float $total = 0;
    public float $subtotal = 0;
    public int $itemCount = 0;

    /** @var array<int, array{title: string, description: ?string, qty: int, price: float, subtotal: float, url: ?string, purchasableId?: ?int}> */
    public array $items = [];

    public bool $isSample = false;

    private ?string $_fullName = null;


    // Public Methods
    // =========================================================================

    public static function fromOrder(Order $order): self
    {
        $customer = $order->getCustomer();
        $address = $order->getBillingAddress() ?? $order->getShippingAddress();

        return new self([
            'email' => $order->getEmail(),
            'firstName' => $address?->firstName ?: $customer?->firstName,
            'lastName' => $address?->lastName ?: $customer?->lastName,
            'fullName' => $address?->fullName ?: $customer?->fullName,
            'number' => $order->number,
            'siteId' => $order->orderSiteId,
            'storeId' => $order->storeId,
            'currency' => $order->currency,
            'total' => (float)$order->getTotal(),
            'subtotal' => (float)$order->getItemSubtotal(),
            'itemCount' => (int)$order->getTotalQty(),
            'items' => array_map(static function(LineItem $item) use ($order): array {
                $purchasable = self::_purchasable($item, $order->orderSiteId);

                return [
                    'title' => self::_title($item, $purchasable),
                    'description' => self::_variant($purchasable) ?? self::_describeOptions($item->getOptions()),
                    'qty' => (int)$item->qty,
                    'price' => (float)$item->getSalePrice(),
                    'subtotal' => (float)$item->getSubtotal(),
                    'url' => $purchasable?->getUrl(),
                    'purchasableId' => $item->purchasableId,
                ];
            }, $order->getLineItems()),
        ]);
    }

    public static function sample(?int $siteId = null): self
    {
        // The sample belongs to the site's store, or else the primary store, so it shows that store's name and
        // prices in its currency, as a real cart from that store would.
        $stores = Commerce::getInstance()?->getStores();
        $store = ($siteId ? $stores?->getStoreBySiteId($siteId) : null) ?? $stores?->getPrimaryStore();

        return new self([
            'email' => 'amelia.hart@example.test',
            'firstName' => 'Amelia',
            'lastName' => 'Hart',
            'number' => 'sample',
            'siteId' => $siteId,
            'storeId' => $store?->id,
            'currency' => $store?->getCurrency()?->getCode() ?? 'USD',
            'total' => 238,
            'subtotal' => 238,
            'itemCount' => 3,
            'items' => [
                ['title' => Craft::t('abandoned-cart', 'Leather Card Wallet'), 'description' => Craft::t('abandoned-cart', 'Tan'), 'qty' => 2, 'price' => 69, 'subtotal' => 138, 'url' => null, 'purchasableId' => null],
                ['title' => Craft::t('abandoned-cart', 'Canvas Weekender'), 'description' => Craft::t('abandoned-cart', 'Slate'), 'qty' => 1, 'price' => 100, 'subtotal' => 100, 'url' => null, 'purchasableId' => null],
            ],
            'isSample' => true,
        ]);
    }

    /**
     * Control panel thumbnail HTML for one of `items`: the purchasable's thumbnail, or else its product's, from the
     * field in its field layout set to "Use for element thumbnails". Null when neither has one.
     */
    public function getItemThumbHtml(array $item, int $size = 44): ?string
    {
        if (empty($item['purchasableId'])) {
            return null;
        }

        $purchasable = Craft::$app->getElements()->getElementById((int)$item['purchasableId'], null, $this->siteId);

        if (!$purchasable) {
            return null;
        }

        $html = $purchasable->getThumbHtml($size);

        if (!$html && $purchasable instanceof Variant) {
            $html = $purchasable->getOwner()?->getThumbHtml($size);
        }

        return $html ?: null;
    }

    /**
     * The customer's name as it was entered. Craft leaves out parts such as middle names when it splits a Full Name into
     * `firstName` and `lastName`, so they're only joined for a cart without a full name, such as the sample.
     */
    public function getFullName(): string
    {
        return $this->_fullName ?: trim($this->firstName . ' ' . $this->lastName);
    }

    /**
     * A setter rather than a public property, because Twig would read the property for `cart.fullName` and never reach
     * the fallback above.
     */
    public function setFullName(?string $fullName): void
    {
        $this->_fullName = $fullName;
    }

    public function formatMoney(float $amount): string
    {
        return Craft::$app->getFormatter()->asCurrency($amount, $this->currency ?: 'USD');
    }


    // Private Methods
    // =========================================================================

    /**
     * The line item's purchasable in the cart's site. Commerce memoizes purchasables by ID alone for the rest of the
     * request, so when one run sends carts from several sites, `getPurchasable()` can return the copy loaded for an
     * earlier cart's site, with that site's titles and URLs, or `null` if the purchasable isn't in that site. Either is
     * swapped for the cart's own site's. A purchasable that isn't localized is the same in every site, so it's kept.
     */
    private static function _purchasable(LineItem $item, ?int $siteId): ?PurchasableInterface
    {
        $purchasable = LineItems::getPurchasable($item);

        if (!$siteId || !$item->purchasableId) {
            return $purchasable;
        }

        if ($purchasable && (!$purchasable::isLocalized() || $purchasable->siteId === $siteId)) {
            return $purchasable;
        }

        return Craft::$app->getElements()->getElementById($item->purchasableId, $purchasable ? $purchasable::class : null, $siteId);
    }

    private static function _title(LineItem $item, ?PurchasableInterface $purchasable): string
    {
        return $purchasable instanceof Variant ? (string)($purchasable->getOwner()?->title ?? $purchasable->title) : (string)$item->getDescription();
    }

    /**
     * A variant's own title when it says something the product title doesn't, such as a size or colour.
     */
    private static function _variant(?PurchasableInterface $purchasable): ?string
    {
        if (!$purchasable instanceof Variant || $purchasable->title === ($purchasable->getOwner()?->title)) {
            return null;
        }

        return $purchasable->title ?: null;
    }

    private static function _describeOptions(array $options): ?string
    {
        $values = array_map('strval', array_filter($options, 'is_scalar'));

        return $values ? implode(' · ', $values) : null;
    }
}
