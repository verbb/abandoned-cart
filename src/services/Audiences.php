<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\events\MatchAudienceEvent;
use verbb\abandonedcart\events\RegisterAudiencesEvent;
use verbb\abandonedcart\helpers\LineItems;
use verbb\abandonedcart\models\Sequence;

use Craft;
use craft\base\Component;
use craft\base\conditions\ConditionRuleInterface;
use craft\elements\conditions\ElementConditionInterface;

use yii\base\InvalidConfigException;

use DateTime;
use Throwable;

use craft\commerce\elements\conditions\orders\OrderCondition;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;

class Audiences extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_AUDIENCES = 'registerAudiences';
    public const EVENT_MATCH_AUDIENCE = 'matchAudience';


    // Properties
    // =========================================================================

    private ?array $_audiences = null;


    // Public Methods
    // =========================================================================

    /**
     * Audience types keyed by handle, each with a label and description for the sequence editor.
     */
    public function getAllAudiences(): array
    {
        if ($this->_audiences === null) {
            $event = new RegisterAudiencesEvent(['audiences' => [
                Sequence::AUDIENCE_ALL => ['label' => Craft::t('abandoned-cart', 'All Carts'), 'description' => Craft::t('abandoned-cart', 'Every abandoned cart with an email address')],
                Sequence::AUDIENCE_CART_VALUE => ['label' => Craft::t('abandoned-cart', 'Cart Value'), 'description' => Craft::t('abandoned-cart', 'Carts above or below an amount')],
                Sequence::AUDIENCE_RETURNING => ['label' => Craft::t('abandoned-cart', 'Returning Customers'), 'description' => Craft::t('abandoned-cart', 'Customers who’ve ordered before')],
                Sequence::AUDIENCE_FIRST_TIME => ['label' => Craft::t('abandoned-cart', 'First-Time Customers'), 'description' => Craft::t('abandoned-cart', 'No completed orders yet')],
                Sequence::AUDIENCE_PRODUCTS => ['label' => Craft::t('abandoned-cart', 'Products'), 'description' => Craft::t('abandoned-cart', 'Carts with chosen products')],
                Sequence::AUDIENCE_CUSTOM => ['label' => Craft::t('abandoned-cart', 'Custom Rules'), 'description' => Craft::t('abandoned-cart', 'Any Commerce order condition')],
            ]]);
            $this->trigger(self::EVENT_REGISTER_AUDIENCES, $event);
            $this->_audiences = $event->audiences;
        }

        return $this->_audiences;
    }

    public function describe(Sequence $sequence): string
    {
        $settings = $sequence->audienceSettings;
        $amount = static fn(mixed $value): string => $value === null || $value === '' ? '…' : Craft::$app->getFormatter()->asDecimal((float)$value, 2);

        return match ($sequence->audienceType) {
            Sequence::AUDIENCE_ALL => $sequence->isFallback ? Craft::t('abandoned-cart', 'Every cart that doesn’t match a sequence above') : Craft::t('abandoned-cart', 'Every abandoned cart'),
            Sequence::AUDIENCE_CART_VALUE => match ($settings['operator'] ?? 'atLeast') {
                'lessThan' => Craft::t('abandoned-cart', 'Cart total is less than {amount}', ['amount' => $amount($settings['amount'] ?? null)]),
                'between' => Craft::t('abandoned-cart', 'Cart total is between {amount} and {max}', ['amount' => $amount($settings['amount'] ?? null), 'max' => $amount($settings['maxAmount'] ?? null)]),
                default => Craft::t('abandoned-cart', 'Cart total is {amount} or more', ['amount' => $amount($settings['amount'] ?? null)]),
            },
            Sequence::AUDIENCE_RETURNING => Craft::t('abandoned-cart', '{count, plural, =1{Customer has ordered before} other{Customer has # or more orders}}', ['count' => max(1, (int)($settings['minOrders'] ?? 1))]),
            Sequence::AUDIENCE_FIRST_TIME => Craft::t('abandoned-cart', 'Customer hasn’t ordered yet'),
            Sequence::AUDIENCE_PRODUCTS => Craft::t('abandoned-cart', 'Cart contains chosen products'),
            Sequence::AUDIENCE_CUSTOM => Craft::t('abandoned-cart', 'Custom rules'),
            default => $this->getAllAudiences()[$sequence->audienceType]['label'] ?? $sequence->audienceType,
        };
    }

    /**
     * The audience's description followed by the sites the sequence is limited to, for screens that don't show its Sites
     * field. On its own, "Every abandoned cart" isn't true of a sequence that only takes one site's carts.
     */
    public function describeWithSites(Sequence $sequence): string
    {
        $audience = $this->describe($sequence);

        if (!$sequence->siteIds) {
            return $audience;
        }

        // A deleted site has no name to show.
        $names = array_filter(array_map(static fn(int $siteId): ?string => Craft::$app->getSites()->getSiteById($siteId, true)?->getName(), $sequence->siteIds));

        return $names
            ? Craft::t('abandoned-cart', '{audience} · Sites: {sites}', ['audience' => $audience, 'sites' => implode(', ', $names)])
            : Craft::t('abandoned-cart', '{audience} · Its sites have been deleted', ['audience' => $audience]);
    }

    public function matches(Sequence $sequence, Order $order): bool
    {
        if (!$this->matchesSites($sequence, $order)) {
            return false;
        }

        $settings = $sequence->audienceSettings;

        $matches = match ($sequence->audienceType) {
            Sequence::AUDIENCE_ALL => true,
            Sequence::AUDIENCE_CART_VALUE => $this->_matchesCartValue($order, $settings),
            Sequence::AUDIENCE_RETURNING => $this->countPreviousOrders($order) >= max(1, (int)($settings['minOrders'] ?? 1)),
            Sequence::AUDIENCE_FIRST_TIME => $this->countPreviousOrders($order) === 0,
            Sequence::AUDIENCE_PRODUCTS => $this->_matchesProducts($order, $settings),
            Sequence::AUDIENCE_CUSTOM => $this->_matchesCondition($order, $settings['condition'] ?? []),
            default => null,
        };

        if ($this->hasEventHandlers(self::EVENT_MATCH_AUDIENCE)) {
            $event = new MatchAudienceEvent(['sequence' => $sequence, 'order' => $order, 'matches' => $matches]);
            $this->trigger(self::EVENT_MATCH_AUDIENCE, $event);
            $matches = $event->matches;
        }

        return (bool)$matches;
    }

    /**
     * Whether the cart is from one of the sites the sequence is limited to. A sequence with no sites ticked takes carts
     * from every site. This is checked before the audience, so a cart from another site never matches.
     */
    public function matchesSites(Sequence $sequence, Order $order): bool
    {
        return !$sequence->siteIds || in_array((int)$order->orderSiteId, array_map('intval', $sequence->siteIds), true);
    }

    /**
     * Counts the other orders completed under `$order`'s email. Pass `$before` to count only those completed before
     * that date, so a figure looked at later, such as on a cart's page, isn't changed by orders placed since.
     */
    public function countPreviousOrders(Order $order, ?DateTime $before = null): int
    {
        if (!$order->getEmail()) {
            return 0;
        }

        $query = Order::find()
            ->email($order->getEmail())
            ->isCompleted(true)
            ->id(['not', $order->id])
            ->status(null);

        if ($before) {
            $query->dateOrdered('< ' . $before->format(DateTime::ATOM));
        }

        return (int)$query->count();
    }

    /**
     * How many of a Custom Rules sequence's saved rules can't be used any more, such as a rule for an order field that's
     * been deleted or taken off the order field layout, or a rule from a plugin that's turned off or removed. Craft
     * leaves such rules out, which would widen the audience, so the sequence matches no carts while this isn't zero.
     */
    public function countUnloadableRules(Sequence $sequence): int
    {
        if ($sequence->audienceType !== Sequence::AUDIENCE_CUSTOM) {
            return 0;
        }

        $config = $sequence->audienceSettings['condition'] ?? [];

        if (!is_array($config)) {
            return 0;
        }

        try {
            return $this->_countUnloadableRules($this->createOrderCondition($config), $config);
        } catch (Throwable) {
            // Matching fails the same way and matches nothing, so none of the saved rules are in use.
            return $this->_countStoredRules($config);
        }
    }

    /**
     * The saved rules of a Custom Rules sequence that can't be used any more, as they're stored, found with the same
     * checks as `countUnloadableRules()`. The edit page can't show them, so a save from it keeps them alongside the
     * posted rules. Rules are told apart by `uid`, which the builder saves with every rule, so a stored rule without
     * one is left out rather than risk keeping a second copy of a rule the page did post.
     */
    public function getUnloadableRuleConfigs(Sequence $sequence): array
    {
        if ($sequence->audienceType !== Sequence::AUDIENCE_CUSTOM) {
            return [];
        }

        $config = $sequence->audienceSettings['condition'] ?? [];
        $stored = is_array($config) ? ($config['conditionRules'] ?? null) : null;

        if (!is_array($stored)) {
            return [];
        }

        try {
            $usableUids = array_map(static fn($rule): ?string => $rule->uid ?? null, array_filter($this->createOrderCondition($config)->getConditionRules(), fn($rule): bool => !$this->_isMisconfigured($rule)));
        } catch (Throwable) {
            // Matching fails the same way and matches nothing, so none of the saved rules are in use.
            $usableUids = [];
        }

        return array_values(array_filter($stored, static fn($rule): bool => is_array($rule) && is_string($rule['uid'] ?? null) && !in_array($rule['uid'], $usableUids, true)));
    }

    public function createOrderCondition(array $config = []): OrderCondition
    {
        $config['class'] = OrderCondition::class;
        // Commerce's order condition only sets its own element type from 5.1.1, and Craft leaves out the order's custom fields
        // without one. A condition saved on an earlier version can hold a null type, so this replaces what was saved.
        $config['elementType'] = Order::class;
        $condition = Craft::$app->getConditions()->createCondition($config);
        $condition->mainTag = 'div';
        $condition->name = 'audienceSettings[condition]';
        $condition->forProjectConfig = false;

        return $condition;
    }


    // Private Methods
    // =========================================================================

    private function _matchesCartValue(Order $order, array $settings): bool
    {
        $amount = isset($settings['amount']) && $settings['amount'] !== '' ? (float)$settings['amount'] : null;

        // A cart value rule without an amount yet can't match anything, so the sequence waits until it's set.
        if ($amount === null) {
            return false;
        }

        $total = (float)$order->getTotal();

        return match ($settings['operator'] ?? 'atLeast') {
            'lessThan' => $total < $amount,
            'between' => $total >= $amount && $total <= (float)($settings['maxAmount'] ?? PHP_FLOAT_MAX),
            default => $total >= $amount,
        };
    }

    private function _matchesProducts(Order $order, array $settings): bool
    {
        $productIds = array_map('intval', (array)($settings['productIds'] ?? []));

        if (!$productIds) {
            return false;
        }

        $cartProductIds = [];

        // A custom line item has no purchasable, so it doesn't count as any product.
        foreach ($order->getLineItems() as $lineItem) {
            $purchasable = LineItems::getPurchasable($lineItem);

            if ($purchasable instanceof Variant) {
                $cartProductIds[] = (int)$purchasable->primaryOwnerId;
            } elseif ($purchasable instanceof Product) {
                $cartProductIds[] = (int)$purchasable->id;
            }
        }

        $cartProductIds = array_values(array_unique(array_filter($cartProductIds)));

        if (($settings['match'] ?? 'any') === 'all') {
            return !array_diff($productIds, $cartProductIds);
        }

        return (bool)array_intersect($productIds, $cartProductIds);
    }

    private function _matchesCondition(Order $order, array $config): bool
    {
        try {
            $condition = $this->createOrderCondition($config);

            // A saved rule that can't be used any more would otherwise stop narrowing the audience, so the sequence
            // could take every cart. Matching nothing lets carts go on to the sequences below until it's fixed.
            if ($this->_countUnloadableRules($condition, $config)) {
                return false;
            }

            return !$condition->getConditionRules() || ($condition instanceof ElementConditionInterface && $condition->matchElement($order));
        } catch (Throwable $e) {
            Craft::warning('Abandoned Cart couldn’t evaluate a custom audience: ' . $e->getMessage(), __METHOD__);

            return false;
        }
    }

    private function _countUnloadableRules(OrderCondition $condition, array $config): int
    {
        $rules = $condition->getConditionRules();

        // Craft drops a saved rule whose class is gone or can no longer be chosen, such as a field rule once no field of
        // its type is in the order field layout. The builder saves only the rules it loaded, so any shortfall is a rule
        // that has stopped loading since.
        $count = max(0, $this->_countStoredRules($config) - count($rules));

        // A rule can also load but be misconfigured, such as a field rule whose own field is gone.
        return $count + count(array_filter($rules, fn($rule): bool => $this->_isMisconfigured($rule)));
    }

    /**
     * Whether a loaded rule can't be used. A field rule still loads while another field of its type is in the order
     * field layout, but passes every order once its own field is gone. Craft's builder treats any rule whose label
     * throws `InvalidConfigException` as misconfigured and leaves it out, so the same check covers field rules,
     * generated field rules and third-party rules built the same way. Other rules' labels are fixed strings.
     */
    private function _isMisconfigured(ConditionRuleInterface $rule): bool
    {
        try {
            $rule->getLabel();
        } catch (InvalidConfigException) {
            return true;
        }

        return false;
    }

    private function _countStoredRules(array $config): int
    {
        return is_array($config['conditionRules'] ?? null) ? count($config['conditionRules']) : 0;
    }
}
