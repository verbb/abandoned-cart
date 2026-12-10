<?php
namespace verbb\abandonedcart\models;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\records\EmailTemplate as EmailTemplateRecord;

use Craft;
use craft\base\Model;
use craft\helpers\UrlHelper;
use craft\validators\HandleValidator;
use craft\validators\UniqueValidator;

use DateTime;

class EmailTemplate extends Model
{
    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?string $name = null;
    public ?string $handle = null;

    // Site template paths. A blank HTML template uses the bundled design, with the plain text template when there is one.
    public ?string $htmlTemplate = null;
    public ?string $textTemplate = null;

    public bool $isDefault = false;
    public int $sortOrder = 0;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;


    // Public Methods
    // =========================================================================

    public function getCpEditUrl(): string
    {
        return UrlHelper::cpUrl('abandoned-cart/settings/email-templates/' . $this->id);
    }

    public function getUsesBundledDesign(): bool
    {
        return !$this->htmlTemplate;
    }

    public function getConfig(): array
    {
        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'htmlTemplate' => $this->htmlTemplate ?: null,
            'textTemplate' => $this->textTemplate ?: null,
            'isDefault' => $this->isDefault,
            'sortOrder' => $this->sortOrder,
        ];
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['name', 'handle'], 'required'];
        $rules[] = [['name', 'handle'], 'string', 'max' => 255];
        $rules[] = [['htmlTemplate', 'textTemplate'], 'string', 'max' => 500];
        $rules[] = [['handle'], HandleValidator::class];

        // Checked in the database, so handles that differ only in case clash wherever the unique index says they do
        // (on MySQL's case-insensitive collations, not on PostgreSQL), as with Craft's own handles.
        $rules[] = [['handle'], UniqueValidator::class, 'targetClass' => EmailTemplateRecord::class, 'message' => Craft::t('abandoned-cart', 'This handle is already in use.')];

        $rules[] = [['isDefault'], function(string $attribute): void {
            $default = AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate();

            // Emails without a template need somewhere to go, so the default can only move, never disappear.
            if (!$this->isDefault && $default && $default->id === $this->id) {
                $this->addError($attribute, Craft::t('abandoned-cart', 'Make another template the default first.'));
            }
        }];

        return $rules;
    }
}
