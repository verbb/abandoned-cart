<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\helpers\Duration;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\State;

use Craft;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;

use DateTime;

use yii\db\Expression;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;

use verbb\base\helpers\EnvironmentSettings;

class SequencesController extends BaseCpController
{
    // Public Methods
    // =========================================================================

    public function actionIndex(): Response
    {
        $plugin = AbandonedCart::$plugin;
        $sequences = $plugin->getSequences()->getAllSequences();
        $stats = $plugin->getReports()->getSequenceStats(new DateTime('-30 days'));

        // The list's figures only cover 30 days, so a sequence with no carts in that window may still have had some before it.
        // Those that are off are included, because their row says which it is as soon as one is switched on in the list.
        $quietSequences = array_filter($sequences, static fn(Sequence $sequence): bool => !isset($stats[$sequence->id]));
        $usedSequenceIds = $plugin->getReports()->getUsedSequenceIds($quietSequences);

        $isFresh = count($sequences) === 1 && !$sequences[0]->enabled && !$plugin->getReports()->hasAnyRecoveries();

        return $this->renderTemplate('abandoned-cart/sequences/index', [
            'sequences' => array_map(fn(Sequence $sequence): array => [
                'sequence' => $sequence,
                'audience' => $plugin->getAudiences()->describeWithSites($sequence),
                'schedule' => $this->_schedule($sequence),
                'stats' => $stats[$sequence->id] ?? null,
            ], $sequences),
            'usedSequenceIds' => $usedSequenceIds,
            'presets' => $plugin->getPresets()->getAllPresets(),
            'isFresh' => $isFresh,
        ]);
    }

    public function actionEdit(?int $sequenceId = null, ?Sequence $sequence = null): Response
    {
        $plugin = AbandonedCart::$plugin;

        if (!$sequence) {
            $sequence = $sequenceId ? $plugin->getSequences()->getSequenceById($sequenceId) : null;

            if (!$sequence) {
                throw new NotFoundHttpException('Sequence not found');
            }
        }

        $canManage = Craft::$app->getUser()->checkPermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        // Opening the default sequence ticks the Overview's "Review your emails" step, which an unchanged sequence can't show otherwise.
        if ($sequence->isFallback && $canManage && !$plugin->getState()->get(State::EMAILS_REVIEWED_AT)) {
            $plugin->getState()->set(State::EMAILS_REVIEWED_AT, (new DateTime())->format(DATE_ATOM));
        }

        $emails = $sequence->getEmails();
        $stats = $plugin->getReports()->getEmailStats($emails, new DateTime('-30 days'));

        // The cards' stats only cover 30 days, so an email with nothing in that window may still have been sent before it.
        $quietEmails = array_filter($emails, static fn(Email $email): bool => !($stats[$email->id]['sent'] ?? 0));
        $sentEmailIds = $plugin->getReports()->getSentEmailIds($quietEmails);

        $sequenceStats = $plugin->getReports()->getSequenceStats(new DateTime('-30 days'))[$sequence->id] ?? null;
        $settings = $plugin->getSettings();

        $condition = $plugin->getAudiences()->createOrderCondition($sequence->audienceSettings['condition'] ?? []);
        $products = $this->_chosenProducts($sequence);

        // A failed save shows the posted Recovery Ends After again, and one under a minute would flag every email. A Return
        // Page error fails the save before the period is validated, so this checks the value rather than its error.
        $emailsAfterRecoveryEnds = $sequence->hasErrors() && ($sequence->recoveryWindowMinutes ?? 1) < 1 ? [] : $sequence->getEmailsAfterRecoveryEnds();

        // "Straight away" doesn't read as a length inside the warning, so 0 (or less, from a config file) is given in minutes.
        $length = static fn(int $minutes): string => $minutes > 0 ? Duration::humanize($minutes) : Craft::t('abandoned-cart', '{count, plural, =1{1 minute} other{# minutes}}', ['count' => $minutes]);

        $editorConfig = [
            'sequenceId' => $sequence->id,
            'isFallback' => $sequence->isFallback,
            'maxEmails' => Email::MAX_PER_SEQUENCE,
            'tokens' => $plugin->getEmailRenderer()::tokenLabels(),
            'abandonedAfter' => Duration::humanize($sequence->getAbandonedAfterMinutes()),
        ];

        // The page prints these settings, so only staff who can open the email editor get the rest of what it uses.
        if ($canManage) {
            $editorConfig += [
                'testEmail' => Craft::$app->getUser()->getIdentity()?->email,
                'starts' => $this->_starts(),
                'templates' => array_map(static fn($template): array => ['id' => $template->id, 'name' => $template->name, 'isDefault' => $template->isDefault], $plugin->getEmailTemplates()->getAllTemplates()),
                'discountCodes' => $this->_discountCodes($emails),
            ];
        }

        return $this->renderTemplate('abandoned-cart/sequences/_edit', [
            'sequence' => $sequence,
            'emails' => $emails,
            'emailStats' => $stats,
            'sentEmailIds' => $sentEmailIds,
            'sequenceStats' => $sequenceStats,
            'schedule' => $this->_schedule($sequence),
            'emailsAfterRecoveryEnds' => array_map(static fn(array $late): array => $late + ['due' => $length($late['dueMinutes'])], $emailsAfterRecoveryEnds),
            'recoveryEnds' => $length($sequence->getRecoveryWindowMinutes()),
            'audiences' => $plugin->getAudiences()->getAllAudiences(),
            'audienceDescription' => $plugin->getAudiences()->describe($sequence),
            // Building it registers its scripts too, and they fail on the default sequence's page, which has no builder.
            'conditionHtml' => $sequence->isFallback ? null : $condition->getBuilderHtml(),
            'unloadableRuleCount' => $plugin->getAudiences()->countUnloadableRules($sequence),
            'products' => $products,
            'missingProductCount' => $this->_missingProductCount($sequence, $products),
            'rulesWithMissingChoices' => $plugin->getAudiences()->getRulesWithMissingChoices($sequence),
            'inRecovery' => $plugin->getReports()->countActiveRecoveries($sequence->id),
            'settings' => $settings,
            'emailTemplates' => $plugin->getEmailTemplates()->getAllTemplates(),
            'editorConfig' => $editorConfig,
            'isSiteMulti' => Craft::$app->getIsMultiSite(),
            'deletedSites' => $this->_deletedSites($sequence),
        ]);
    }

    public function actionCreate(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $plugin = AbandonedCart::$plugin;
        $handle = (string)$this->request->getBodyParam('preset');
        $notices = [];

        if ($handle && ($preset = $plugin->getPresets()->getPresetByHandle($handle))) {
            $sequence = $plugin->getPresets()->createSequenceFromPreset($preset, [], $notices);
        } else {
            $sequence = new Sequence(['name' => Craft::t('abandoned-cart', 'New Sequence')]);
            $plugin->getSequences()->saveSequence($sequence);
        }

        if (!$sequence->id) {
            return $this->asFailure(Craft::t('abandoned-cart', 'Couldn’t create the sequence: {error}', ['error' => implode(' ', $sequence->getFirstErrors())]));
        }

        // Craft keeps one notice per request, so join them rather than letting each email’s notice replace the last.
        if ($notices) {
            Craft::$app->getSession()->setNotice(implode(' ', $notices));
        }

        return $this->redirect($sequence->getCpEditUrl());
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $sequences = AbandonedCart::$plugin->getSequences();
        $sequence = $sequences->getSequenceById((int)$this->request->getRequiredBodyParam('sequenceId'));

        if (!$sequence) {
            throw new NotFoundHttpException('Sequence not found');
        }

        $sequence->name = (string)$this->request->getBodyParam('name', $sequence->name);
        $sequence->enabled = (bool)$this->request->getBodyParam('enabled', $sequence->enabled);
        $keptRuleCount = 0;
        $emptiedRules = [];

        if (!$sequence->isFallback && $this->request->getBodyParam('audienceType') !== null) {
            $audienceType = (string)$this->request->getBodyParam('audienceType');
            $audienceSettings = $this->_audienceSettings($audienceType, (array)$this->request->getBodyParam('audienceSettings', []));

            // The page has no fields for an audience a plugin or module registers, so saving the page keeps the
            // settings the sequence already has, such as from a preset. Anything a plugin's own fields post goes
            // over them. Choosing it in place of another audience starts from what was posted, since `$sequence`
            // still holds the saved audience here.
            if (!in_array($audienceType, Sequence::audienceTypes(), true) && $audienceType === $sequence->audienceType) {
                $audienceSettings = array_replace($sequence->audienceSettings, $audienceSettings);
            }

            // The builder can't show saved rules that don't load, so the page never posts them, and dropping them would
            // widen the audience (to every cart when they were the only rules). They're kept with the posted rules until
            // they load again, when the builder shows them and they can be removed, or until another audience is chosen.
            if ($audienceType === Sequence::AUDIENCE_CUSTOM) {
                $postedRules = $audienceSettings['condition']['conditionRules'] ?? [];
                $postedUids = array_column($postedRules, 'uid');

                // A rule posted with nothing chosen would match every cart, and the builder posts one like that when its
                // choice has been deleted, so the saved rule is kept in its place.
                $emptiedRules = AbandonedCart::$plugin->getAudiences()->getEmptiedRules($sequence, $postedRules);
                $postedRules = array_map(static fn(array $rule): array => isset($emptiedRules[$rule['uid'] ?? '']) ? $emptiedRules[$rule['uid']]->getConfig() : $rule, $postedRules);
                $audienceSettings['condition']['conditionRules'] = $postedRules;

                $keptRules = array_values(array_filter(AbandonedCart::$plugin->getAudiences()->getUnloadableRuleConfigs($sequence), static fn(array $rule): bool => !in_array($rule['uid'], $postedUids, true)));
                $keptRuleCount = count($keptRules);

                if ($keptRules) {
                    $audienceSettings['condition']['conditionRules'] = array_merge($postedRules, $keptRules);
                }
            }

            $sequence->audienceType = $audienceType;
            $sequence->audienceSettings = $audienceSettings;
        }

        // Fields that weren't posted keep their values, so a quick On/Off form doesn't clear anything else.
        if (($siteIds = $this->request->getBodyParam('siteIds')) !== null) {
            $sequence->siteIds = is_array($siteIds) ? array_values(array_map('intval', array_filter($siteIds))) : [];
        }

        if (($override = $this->request->getBodyParam('overrideDefaults')) !== null) {
            // Overrides only apply while their switch is on, so switching it off returns to the Recovery Defaults.
            foreach (['abandonedAfterMinutes', 'recoveryWindowMinutes', 'attributionWindowMinutes', 'contactLimitMinutes'] as $key) {
                $sequence->$key = $override ? Duration::toMinutes($this->request->getBodyParam($key)) : null;
            }

            $returnUrl = $override ? (trim((string)$this->request->getBodyParam('returnUrl')) ?: null) : null;

            // Customers are redirected to the resolved return page, so only admins can point it at an environment
            // variable. A reference an admin already saved can stay.
            $violation = EnvironmentSettings::violation(['returnUrl' => $returnUrl], ['returnUrl' => $sequence->returnUrl], []);
            $sequence->returnUrl = $returnUrl;

            if ($violation) {
                $sequence->addError('returnUrl', Craft::t('abandoned-cart', 'Only admins can use environment variables here.'));

                return $this->asModelFailure($sequence, Craft::t('abandoned-cart', 'Couldn’t save sequence.'), 'sequence');
            }
        }

        if (!$sequences->saveSequence($sequence)) {
            return $this->asModelFailure($sequence, Craft::t('abandoned-cart', 'Couldn’t save sequence.'), 'sequence');
        }

        $message = $keptRuleCount
            ? Craft::t('abandoned-cart', '{count, plural, =1{Sequence saved, keeping the rule that can’t be loaded.} other{Sequence saved, keeping the # rules that can’t be loaded.}}', ['count' => $keptRuleCount])
            : Craft::t('abandoned-cart', 'Sequence saved.');

        foreach ($emptiedRules as $rule) {
            $message .= ' ' . Craft::t('abandoned-cart', 'The {rule} rule was kept as it was, because nothing was chosen for it. Remove it if you don’t need it.', ['rule' => $rule->getLabel()]);
        }

        return $this->asModelSuccess($sequence, $message, 'sequence');
    }

    public function actionToggle(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $sequences = AbandonedCart::$plugin->getSequences();
        $sequence = $sequences->getSequenceById((int)$this->request->getRequiredBodyParam('id'));

        if (!$sequence) {
            throw new NotFoundHttpException('Sequence not found');
        }

        $sequence->enabled = (bool)$this->request->getRequiredBodyParam('enabled');

        if (!$sequences->saveSequence($sequence)) {
            return $this->asFailure(implode(' ', $sequence->getFirstErrors()));
        }

        return $this->asSuccess($sequence->enabled
            ? Craft::t('abandoned-cart', '“{name}” is on. It takes carts abandoned from now.', ['name' => $sequence->name])
            : Craft::t('abandoned-cart', '“{name}” is off. Its unsent emails wait until it’s on again.', ['name' => $sequence->name]));
    }

    public function actionReorder(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        AbandonedCart::$plugin->getSequences()->reorderSequences((array)$this->request->getRequiredBodyParam('ids'));

        return $this->asSuccess(Craft::t('abandoned-cart', 'Order saved. It applies to new carts straight away.'));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(AbandonedCart::PERMISSION_MANAGE_SEQUENCES);

        $sequences = AbandonedCart::$plugin->getSequences();
        $sequence = $sequences->getSequenceById((int)$this->request->getRequiredBodyParam('id'));

        if (!$sequence || !$sequences->deleteSequence($sequence)) {
            return $this->asFailure($sequence?->getFirstError('isFallback') ?? Craft::t('abandoned-cart', 'Couldn’t delete sequence.'));
        }

        return $this->asSuccess(Craft::t('abandoned-cart', 'Sequence deleted.'), [], 'abandoned-cart/sequences');
    }

    public function actionTestCart(): Response
    {
        $this->requireAcceptsJson();

        $plugin = AbandonedCart::$plugin;
        $sequence = $plugin->getSequences()->getSequenceById((int)$this->request->getRequiredParam('sequenceId'));
        $order = $this->findPickableCarts()->id((int)$this->request->getRequiredParam('orderId'))->one();

        if (!$sequence || !$order) {
            throw new NotFoundHttpException('Sequence or cart not found');
        }

        $matches = $plugin->getAudiences()->matches($sequence, $order);
        $unloadableRuleCount = $matches ? 0 : $plugin->getAudiences()->countUnloadableRules($sequence);
        $earlier = null;

        // A cart is checked against sequences from the top, so an earlier one can take it first. Walk the whole list,
        // not just the sequences that are on, so a switched-off sequence is checked from its own place as if it were on.
        // Otherwise every sequence that's on, including ones below it, would count as earlier.
        if ($matches) {
            foreach ($plugin->getSequences()->getAllSequences() as $candidate) {
                if ($candidate->id === $sequence->id) {
                    break;
                }

                if ($candidate->enabled && $plugin->getAudiences()->matches($candidate, $order)) {
                    $earlier = $candidate;

                    break;
                }
            }
        }

        return $this->asJson([
            'matches' => $matches,
            'message' => match (true) {
                // The site check comes before the audience, so the audience isn't why a cart from another site fails.
                !$matches && !$plugin->getAudiences()->matchesSites($sequence, $order) => $this->_otherSiteMessage($sequence, $order),
                // Rules that can't be loaded make the sequence match nothing, which "custom rules" alone wouldn't explain.
                !$matches && $unloadableRuleCount > 0 => Craft::t('abandoned-cart', '{count, plural, =1{Doesn’t match: one of this sequence’s saved rules can’t be loaded, so it matches no carts.} other{Doesn’t match: # of this sequence’s saved rules can’t be loaded, so it matches no carts.}}', ['count' => $unloadableRuleCount]),
                !$matches => Craft::t('abandoned-cart', 'Doesn’t match: {audience}.', ['audience' => mb_strtolower($plugin->getAudiences()->describe($sequence))]),
                $earlier !== null => Craft::t('abandoned-cart', 'Matches, but “{name}” is higher in the list and would take it first.', ['name' => $earlier->name]),
                default => Craft::t('abandoned-cart', 'Matches: {audience}.', ['audience' => mb_strtolower($plugin->getAudiences()->describe($sequence))]),
            },
        ]);
    }

    public function actionSearchCarts(): Response
    {
        $this->requireAcceptsJson();

        $search = trim((string)$this->request->getParam('search', ''));
        $query = $this->findPickableCarts()
            ->orderBy(['elements.dateUpdated' => SORT_DESC])
            ->limit(25);

        // The real-cart pickers search as the user types, so any incomplete cart can be found, not just the 25 most
        // recently changed. A search matches part of the customer's email or the start of the order number, which is
        // how the control panel shows a cart (its short number). The query's `email()` already joins the users table.
        if ($search !== '') {
            $condition = ['or', Db::parseParam('users.email', '*' . Db::escapeParam($search) . '*', '=', true)];

            // Order numbers are lowercase hex. A shorter hex term, such as "ad" or "bea", is far more likely to be part
            // of an email, and would otherwise fill the results with carts whose number happens to start the same way.
            if (strlen($search) >= 4 && ctype_xdigit($search)) {
                $condition[] = Db::parseParam('commerce_orders.number', strtolower($search) . '*');
            }

            $query->andWhere($condition);
        }

        $formatter = Craft::$app->getFormatter();

        return $this->asJson([
            'carts' => array_map(static fn(Order $order): array => [
                'id' => $order->id,
                'label' => $order->getEmail() . ' · ' . $order->getShortNumber() . ' · ' . $formatter->asCurrency($order->getTotal(), $order->currency) . ' · ' . $formatter->asRelativeTime(DateTimeHelper::toDateTime($order->dateUpdated)),
            ], $query->all()),
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * Why Try It With a Real Cart says a cart from another site doesn't match, naming the cart's site and the sequence's
     * sites. A deleted site has no name to show, so when the cart's site or all the sequence's sites are gone, the
     * message only says the cart isn't from one of them.
     */
    private function _otherSiteMessage(Sequence $sequence, Order $order): string
    {
        $sites = Craft::$app->getSites();
        $cartSite = $order->orderSiteId ? $sites->getSiteById((int)$order->orderSiteId, true) : null;
        $names = [];

        foreach ($sequence->siteIds as $siteId) {
            $site = $sites->getSiteById((int)$siteId, true);

            if ($site) {
                $names[] = $site->getName();
            }
        }

        if (!$cartSite || !$names) {
            return Craft::t('abandoned-cart', 'Doesn’t match: the cart isn’t from one of the sites this sequence is limited to.');
        }

        $last = array_pop($names);

        return Craft::t('abandoned-cart', 'Doesn’t match: the cart is from {site}, and this sequence is only for {sites}.', [
            'site' => $cartSite->getName(),
            'sites' => $names ? Craft::t('abandoned-cart', '{list} and {last}', ['list' => implode(', ', $names), 'last' => $last]) : $last,
        ]);
    }

    private function _schedule(Sequence $sequence): array
    {
        $total = $sequence->getAbandonedAfterMinutes();

        return array_map(static function(Email $email) use (&$total): array {
            $total += $email->delayMinutes;

            return ['email' => $email, 'short' => Duration::short($total), 'after' => Duration::humanize($email->delayMinutes)];
        }, $sequence->getEmails());
    }

    private function _audienceSettings(string $type, array $posted): array
    {
        return match ($type) {
            Sequence::AUDIENCE_CART_VALUE => [
                'operator' => in_array($posted['operator'] ?? '', ['atLeast', 'lessThan', 'between'], true) ? $posted['operator'] : 'atLeast',
                'amount' => isset($posted['amount']) && $posted['amount'] !== '' ? (float)$posted['amount'] : null,
                'maxAmount' => isset($posted['maxAmount']) && $posted['maxAmount'] !== '' ? (float)$posted['maxAmount'] : null,
            ],
            Sequence::AUDIENCE_RETURNING => ['minOrders' => max(1, (int)($posted['minOrders'] ?? 1))],
            Sequence::AUDIENCE_PRODUCTS => [
                'match' => ($posted['match'] ?? 'any') === 'all' ? 'all' : 'any',
                'productIds' => array_values(array_map('intval', array_filter((array)($posted['productIds'] ?? [])))),
            ],
            Sequence::AUDIENCE_CUSTOM => ['condition' => AbandonedCart::$plugin->getAudiences()->createOrderCondition(is_array($posted['condition'] ?? null) ? $posted['condition'] : [])->getConfig()],
            Sequence::AUDIENCE_ALL, Sequence::AUDIENCE_FIRST_TIME => [],
            // A registered audience's posted settings are taken as they are. `actionSave()` lays them over the settings
            // the sequence already has.
            default => $posted,
        };
    }

    /**
     * Commerce coupon codes for the email editor's Discount Code menu, with their discount's name. Codes from enabled
     * discounts come first. A store with many generated codes gets the first 500; others can still be typed.
     *
     * Each email's saved code is listed too, as saved, when Commerce has it. Otherwise the editor would report a code
     * past the first 500, or saved in different letter case, as not found in Commerce.
     */
    private function _discountCodes(array $emails): array
    {
        $query = (new Query())
            ->select(['c.code', 'd.name', 'd.enabled'])
            ->from(['c' => CommerceTable::COUPONS])
            ->innerJoin(['d' => CommerceTable::DISCOUNTS], '[[d.id]] = [[c.discountId]]')
            ->where(['not', ['c.code' => null]])
            ->orderBy(['d.enabled' => SORT_DESC, 'd.name' => SORT_ASC, 'c.code' => SORT_ASC]);

        $codes = array_map(static fn(array $row): array => [
            'code' => $row['code'],
            'discount' => $row['name'],
            'enabled' => (bool)$row['enabled'],
        ], (clone $query)->limit(500)->all());

        $listed = array_column($codes, 'code');
        $saved = array_map(static fn(Email $email): string => (string)$email->discountCode, $emails);
        $missing = array_values(array_unique(array_filter($saved, static fn(string $code): bool => $code !== '' && !in_array($code, $listed, true))));

        if (!$missing) {
            return $codes;
        }

        // Commerce matches coupon codes case-insensitively, through the column's collation on MySQL and with `LOWER()` on
        // both sides on PostgreSQL.
        $condition = ['c.code' => $missing];

        if (Craft::$app->getDb()->getIsPgsql()) {
            $condition = ['or', ...array_map(static fn(int $i, string $code): Expression => new Expression("LOWER([[c.code]]) = LOWER(:code$i)", [":code$i" => $code]), array_keys($missing), $missing)];
        }

        $rows = $query->andWhere($condition)->all();
        $found = [];
        $variants = [];

        foreach ($missing as $code) {
            // The same comparison Commerce makes when it applies the code, preferring a coupon in the same letter case.
            // Rows are ordered enabled first.
            $matches = array_filter($rows, static fn(array $row): bool => strcasecmp($row['code'], $code) === 0);
            $row = current(array_filter($matches, static fn(array $row): bool => $row['code'] === $code)) ?: current($matches);

            if (!$row) {
                continue;
            }

            $discount = ['discount' => $row['name'], 'enabled' => (bool)$row['enabled']];

            if ($row['code'] === $code) {
                $found[$code] = ['code' => $code] + $discount;
            } else {
                $variants[$code] = ['code' => $code] + $discount;

                // Commerce's spelling is listed too when it's past the first 500, so typing it in another email
                // doesn't land on the variant.
                if (!in_array($row['code'], $listed, true)) {
                    $found[$row['code']] = ['code' => $row['code']] + $discount;
                }
            }
        }

        // Codes spelled as in Commerce go first, where the editor already puts a saved code it can't find. A variant in
        // different letter case goes last, because the menu commits the first option that matches its text in any case,
        // and customers see the committed spelling in the email.
        return array_merge(array_values($found), $codes, array_values($variants));
    }

    /**
     * The Sites field's options for sites the sequence is limited to that have since been deleted. The engine keeps
     * matching on their IDs, so the sequence takes no carts from other sites, and picks the site up again if it comes back
     * with the same ID (project config restores a deleted site's row when it re-adds a site with the same UID). Listing
     * them ticked shows that limit on the page, and saving the page for another reason doesn't drop it and widen the
     * sequence to every site.
     */
    private function _deletedSites(Sequence $sequence): array
    {
        $siteIds = array_values(array_diff(array_map('intval', $sequence->siteIds), Craft::$app->getSites()->getAllSiteIds(true)));

        if (!$siteIds) {
            return [];
        }

        // A deleted site keeps its row, and its name, until garbage collection removes it.
        $names = (new Query())
            ->select(['id', 'name'])
            ->from(CraftTable::SITES)
            ->where(['id' => $siteIds])
            ->pairs();

        return array_map(static fn(int $siteId): array => [
            'label' => isset($names[$siteId]) ? Craft::t('abandoned-cart', '{name} (deleted)', ['name' => App::parseEnv($names[$siteId])]) : Craft::t('abandoned-cart', 'Deleted site'),
            'value' => $siteId,
        ], $siteIds);
    }

    /**
     * The products a Products audience has chosen, in the order they were chosen. None chosen means none: an empty
     * `id()` would match every product.
     *
     * The audience matches on the stored IDs alone, so this looks in every site and includes deleted products. The
     * field only posts the products it shows, so one it left out would be dropped from the audience by the next save.
     */
    private function _chosenProducts(Sequence $sequence): array
    {
        $ids = $this->_chosenProductIds($sequence);

        if (!$ids) {
            return [];
        }

        return Product::find()
            ->id($ids)
            ->site('*')
            ->unique()
            ->trashed(null)
            ->status(null)
            ->fixedOrder()
            ->all();
    }

    /**
     * How many chosen products couldn't be loaded at all, because they were deleted permanently or only exist in
     * deleted sites. They have no chip in the Products field, so the next save drops them without anyone seeing it,
     * and until then an "all of these products" audience still requires them. The editor warns with this count.
     */
    private function _missingProductCount(Sequence $sequence, array $products): int
    {
        $loadedIds = array_map(static fn(Product $product): int => (int)$product->id, $products);

        return count(array_diff(array_unique($this->_chosenProductIds($sequence)), $loadedIds));
    }

    /**
     * The product IDs a Products audience has stored, in the order they were chosen.
     */
    private function _chosenProductIds(Sequence $sequence): array
    {
        return array_values(array_filter(array_map('intval', (array)($sequence->audienceSettings['productIds'] ?? []))));
    }

    /**
     * The New Email panel's Start From choices: blank, then each preset's emails, grouped by preset.
     */
    private function _starts(): array
    {
        $starts = [
            'blank' => ['label' => Craft::t('abandoned-cart', 'Blank'), 'subject' => '', 'previewText' => '', 'heading' => '', 'message' => '', 'buttonLabel' => Craft::t('abandoned-cart', 'Return to your cart')],
        ];

        foreach (AbandonedCart::$plugin->getPresets()->getAllPresets() as $preset) {
            foreach ($preset->emails as $index => $email) {
                $starts[$preset->handle . ':' . $index] = [
                    'label' => $email['subject'] ?? Craft::t('abandoned-cart', 'Email {number}', ['number' => $index + 1]),
                    'group' => $preset->name,
                    'subject' => $email['subject'] ?? '',
                    'previewText' => $email['previewText'] ?? '',
                    'heading' => $email['heading'] ?? '',
                    'message' => $email['message'] ?? '',
                    'buttonLabel' => $email['buttonLabel'] ?? '',
                    'discountCode' => $email['discountCode'] ?? '',
                ];
            }
        }

        return $starts;
    }
}
