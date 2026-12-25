<?php
namespace verbb\abandonedcart\models;

use Craft;
use craft\base\Model;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;

use DateTime;

class Customer extends Model
{
    // Constants
    // =========================================================================

    public const STATUS_ACTIVE = 'active';
    public const STATUS_UNSUBSCRIBED = 'unsubscribed';
    public const STATUS_DO_NOT_EMAIL = 'doNotEmail';

    public const SOURCE_UNSUBSCRIBE = 'unsubscribe';
    public const SOURCE_STAFF = 'staff';
    public const SOURCE_CHECKOUT = 'checkout';
    public const SOURCE_UPGRADE = 'upgrade';
    public const SOURCE_ACCOUNT = 'account';


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?string $email = null;
    public ?int $userId = null;
    public string $status = self::STATUS_ACTIVE;
    public ?string $statusSource = null;
    public ?string $statusNote = null;
    public ?int $statusChangedById = null;
    public ?DateTime $statusChangedAt = null;
    // The status, source, note, who and when from before Do Not Email, so removing it restores them.
    public ?array $previousStatus = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;


    // Public Methods
    // =========================================================================

    /**
     * Craft stores an internationalised address with its domain in Unicode, so one entered in punycode (`xn--`) form
     * is converted the same way to find the same customer.
     */
    public static function normalizeEmail(string $email): string
    {
        $email = trim($email);

        // Craft before 5.8.21 can't convert an address with nothing on one side of the `@`, or a blank one. PHP 8.4 and
        // later throw an error for the empty part. It's never a valid address, so it's left for validation to refuse.
        if (!in_array('', explode('@', $email, 2), true)) {
            $email = StringHelper::idnToUtf8Email($email);
        }

        return mb_strtolower($email);
    }

    /**
     * Whether an address is one Craft accepts for a user, and so for a Commerce order.
     */
    public static function isValidEmail(string $email): bool
    {
        return (new self(['email' => self::normalizeEmail($email)]))->validate(['email']);
    }

    public function datetimeAttributes(): array
    {
        $attributes = parent::datetimeAttributes();
        $attributes[] = 'statusChangedAt';

        return $attributes;
    }

    public function getCpEditUrl(): string
    {
        return UrlHelper::cpUrl('abandoned-cart/customers/' . $this->id);
    }

    public function getUser(): ?User
    {
        return $this->userId ? Craft::$app->getUsers()->getUserById($this->userId) : null;
    }

    public function getDomain(): string
    {
        return (string)substr((string)strrchr(self::normalizeEmail((string)$this->email), '@'), 1);
    }

    public function getIsEmailable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['email', 'status'], 'required'];
        // Match Craft's own user rule, so internationalised addresses Commerce accepts for an order are accepted here.
        $rules[] = [['email'], 'email', 'enableIDN' => App::supportsIdn(), 'enableLocalIDN' => App::supportsIdn()];
        $rules[] = [['email', 'statusSource'], 'string', 'max' => 255];
        $rules[] = [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_UNSUBSCRIBED, self::STATUS_DO_NOT_EMAIL]];

        return $rules;
    }
}
