<?php
namespace verbb\abandonedcart\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\helpers\StringHelper;

class Settings extends Model
{
    // Constants
    // =========================================================================

    public const MIN_HISTORY_RETENTION_DAYS = 30;

    private const DEFAULT_MAX_ENROLLMENTS_PER_RUN = 100;
    private const LIMIT_MAX_ENROLLMENTS_PER_RUN = 1000;


    // Properties
    // =========================================================================

    public string $pluginName = 'Abandoned Carts';

    // Recovery Defaults. Every sequence uses these unless it overrides them. Durations are in minutes.
    public int $abandonedAfterMinutes = 60;
    public ?string $returnUrl = 'shop/cart';
    public int $recoveryWindowMinutes = 10080;
    public int $attributionWindowMinutes = 7200;
    public int $contactLimitMinutes = 10080;

    // Who can be emailed.
    public ?string $consentFieldHandle = null;
    public bool $returningCustomersOnly = false;
    public array $blockedDomains = [];

    // Customer pages and sending.
    public ?string $customerPageTemplate = null;
    public bool|string $deliveryPaused = false;
    public int $historyRetentionDays = 365;

    // Config file only.
    public int $maxEnrollmentsPerRun = self::DEFAULT_MAX_ENROLLMENTS_PER_RUN;
    public bool $compatibilityMode = true;

    // Carried over from 4.x for its scheduler URL, which works while compatibility mode is on.
    public ?string $passKey = null;


    // Public Methods
    // =========================================================================

    public function setAttributes($values, $safeOnly = true): void
    {
        // Blocked domains arrive as one per line from the control panel.
        if (isset($values['blockedDomains']) && is_string($values['blockedDomains'])) {
            $values['blockedDomains'] = StringHelper::split($values['blockedDomains'], "\n");
        }

        // `App::env()` returns null for an unset variable, and Craft's typecasting skips this union-typed property, so a
        // null from the config file would fail to assign. An unset variable means sending isn't paused.
        if (is_array($values) && array_key_exists('deliveryPaused', $values) && $values['deliveryPaused'] === null) {
            $values['deliveryPaused'] = false;
        }

        // Craft would turn an environment variable reference or a null from the config file into 0, which stops every run.
        // As in 4.x, a reference is resolved, anything but a whole number of at least 1 means the default, and a higher
        // number than the most a run can take counts as the most. Validation would refuse it instead, and General Settings
        // couldn't be saved, without a field to show why.
        if (is_array($values) && array_key_exists('maxEnrollmentsPerRun', $values)) {
            $limit = $values['maxEnrollmentsPerRun'];
            $limit = is_string($limit) ? App::parseEnv($limit) : $limit;
            $limit = is_bool($limit) ? false : filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $values['maxEnrollmentsPerRun'] = min($limit ?: self::DEFAULT_MAX_ENROLLMENTS_PER_RUN, self::LIMIT_MAX_ENROLLMENTS_PER_RUN);
        }

        parent::setAttributes($values, $safeOnly);
    }

    public function getPassKey(): ?string
    {
        $passKey = App::parseEnv($this->passKey);

        return is_string($passKey) && trim($passKey) !== '' ? $passKey : null;
    }

    public function getReturnUrl(): ?string
    {
        return App::parseEnv($this->returnUrl);
    }

    public function getDeliveryPaused(): bool
    {
        return App::parseBooleanEnv($this->deliveryPaused) ?? false;
    }

    public function getBlockedDomains(): array
    {
        // Normalised as a customer's email is, so a domain entered in Unicode or punycode (`xn--`) form, in any case,
        // matches the customer's domain. The `a` makes it a whole address, because one with nothing before the `@`
        // isn't converted.
        $domains = array_map(static function(string $domain): string {
            $email = Customer::normalizeEmail('a@' . trim(ltrim(trim($domain), '@')));

            return substr($email, 2);
        }, $this->blockedDomains);

        return array_values(array_unique(array_filter($domains)));
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['pluginName'], 'required'];
        $rules[] = [['abandonedAfterMinutes', 'attributionWindowMinutes', 'contactLimitMinutes'], 'integer', 'min' => 0];
        $rules[] = [['abandonedAfterMinutes'], 'integer', 'min' => 1];
        // A zero recovery period leaves no time to pick up an abandoned cart, so no cart would ever be emailed.
        $rules[] = [['recoveryWindowMinutes'], 'integer', 'min' => 1];
        $rules[] = [['historyRetentionDays'], 'integer', 'min' => self::MIN_HISTORY_RETENTION_DAYS];
        $rules[] = [['maxEnrollmentsPerRun'], 'integer', 'min' => 1, 'max' => self::LIMIT_MAX_ENROLLMENTS_PER_RUN];
        $rules[] = [['returnUrl', 'customerPageTemplate'], 'string', 'max' => 1024];
        $rules[] = [['consentFieldHandle'], 'string', 'max' => 255];

        return $rules;
    }
}
