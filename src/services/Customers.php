<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\events\CustomerStatusEvent;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\records\Customer as CustomerRecord;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;

use DateTime;
use Throwable;
use yii\base\InvalidArgumentException;
use yii\db\Expression;

class Customers extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SAVE_CUSTOMER = 'beforeSaveCustomer';
    public const EVENT_AFTER_SAVE_CUSTOMER = 'afterSaveCustomer';
    public const EVENT_BEFORE_CHANGE_STATUS = 'beforeChangeStatus';
    public const EVENT_AFTER_CHANGE_STATUS = 'afterChangeStatus';
    public const EVENT_BEFORE_DELETE_CUSTOMER = 'beforeDeleteCustomer';
    public const EVENT_AFTER_DELETE_CUSTOMER = 'afterDeleteCustomer';


    // Public Methods
    // =========================================================================

    public function getCustomerById(int $id): ?Customer
    {
        $row = $this->_createCustomerQuery()->where(['id' => $id])->one();

        return $row ? new Customer($row) : null;
    }

    public function getCustomerByEmail(string $email): ?Customer
    {
        $row = $this->_getCustomerRowByEmail($email);

        return $row ? new Customer($row) : null;
    }

    public function getCustomerByUser(\craft\elements\User $user): ?Customer
    {
        $row = $user->email ? $this->_getCustomerRowByEmail($user->email) : null;

        if (!$row) {
            $row = $this->_createCustomerQuery()->where(['userId' => $user->id])->one();
        }

        return $row ? new Customer($row) : null;
    }

    /**
     * Every customer record linked to a user account. Records are kept per email address, so an account whose email
     * address has changed can have one for each address it has used.
     */
    public function getCustomersByUserId(int $userId): array
    {
        $rows = $this->_createCustomerQuery()->where(['userId' => $userId])->orderBy(['id' => SORT_ASC])->all();

        return array_map(fn(array $row): Customer => new Customer($row), $rows);
    }

    /**
     * The ID of the Craft user account with an email address, for `getOrCreateCustomer()` when there's no order or
     * logged-in user to take it from. The account can have any status, like the customer Commerce gives an order.
     *
     * A guest's inactive account can have the same address as the account they really use, so this puts them in the order
     * that Craft's `Users::ensureUserByEmail()` does, which is where Commerce gets an order's customer.
     */
    public function getUserIdByEmail(string $email): ?int
    {
        $email = Customer::normalizeEmail($email);

        // The 4.x upgrade also uses this, when other plugins may not have run their own migrations yet, so it reads the
        // tables rather than running a user query that those plugins can change.
        $users = (new Query())
            ->select(['users.id', 'users.email'])
            ->from(['users' => CraftTable::USERS])
            ->innerJoin(['elements' => CraftTable::ELEMENTS], '[[elements.id]] = [[users.id]]')
            ->where(['elements.dateDeleted' => null, 'elements.draftId' => null])
            ->andWhere(Db::parseParam('users.email', Db::escapeParam($email), '=', true))
            ->orderBy([
                'users.active' => SORT_DESC,
                'users.pending' => SORT_DESC,
                new Expression('CASE WHEN [[users.username]] IS NULL THEN 1 ELSE 0 END ASC'),
                'users.id' => SORT_ASC,
            ])
            ->all();

        // MySQL's collation can also match an address that only differs by an accent, which is someone else's.
        foreach ($users as $user) {
            if (Customer::normalizeEmail($user['email']) === $email) {
                return (int)$user['id'];
            }
        }

        return null;
    }

    public function getOrCreateCustomer(string $email, ?int $userId = null): Customer
    {
        $customer = $this->getCustomerByEmail($email);

        if ($customer) {
            // Guests become users when they check out or register, so link the account once there is one.
            if ($userId && $customer->userId !== $userId) {
                $customer->userId = $userId;
                $this->saveCustomer($customer, false);
            }

            return $customer;
        }

        $customer = new Customer(['email' => $email, 'userId' => $userId]);

        if (!$this->saveCustomer($customer)) {
            throw new InvalidArgumentException('Unable to save the customer: ' . implode(' ', $customer->getFirstErrors()));
        }

        return $customer;
    }

    public function saveCustomer(Customer $customer, bool $runValidation = true): bool
    {
        return $this->_saveCustomer($customer, $runValidation, true);
    }

    public function changeStatus(Customer $customer, string $status, ?string $source = null, ?string $note = null): bool
    {
        // A customer's own unsubscribe always takes effect, as unsubscribe laws and one-click unsubscribe require.
        // Plugins are still told about it, but can't cancel it.
        $isOptOut = $status === Customer::STATUS_UNSUBSCRIBED && in_array($source, [Customer::SOURCE_UNSUBSCRIBE, Customer::SOURCE_ACCOUNT], true);
        $isOptIn = $status === Customer::STATUS_ACTIVE && in_array($source, [Customer::SOURCE_CHECKOUT, Customer::SOURCE_ACCOUNT], true);

        // Do Not Email is the store's decision and stays in force, so a choice the customer makes meanwhile is kept
        // underneath it, as the status that removing Do Not Email gives back.
        if ($customer->status === Customer::STATUS_DO_NOT_EMAIL && ($isOptOut || $isOptIn)) {
            return $this->_changeStatusUnderDoNotEmail($customer, $status, $source, $note, $isOptOut);
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_CHANGE_STATUS)) {
            $event = new CustomerStatusEvent(['customer' => $customer, 'status' => $status, 'source' => $source, 'note' => $note]);
            $this->trigger(self::EVENT_BEFORE_CHANGE_STATUS, $event);

            if (!$event->isValid && !$isOptOut) {
                return false;
            }
        }

        // Only the customer can undo an unsubscribe, by opting in again at checkout or from their account.
        if ($customer->status === Customer::STATUS_UNSUBSCRIBED && $status === Customer::STATUS_ACTIVE && !in_array($source, [Customer::SOURCE_CHECKOUT, Customer::SOURCE_ACCOUNT], true)) {
            $customer->addError('status', Craft::t('abandoned-cart', 'Only the customer can undo an unsubscribe.'));

            return false;
        }

        // Do Not Email sits on top of the status the customer had, so removing it can put that back. An unsubscribe
        // stays an unsubscribe.
        if ($status === Customer::STATUS_DO_NOT_EMAIL) {
            if ($customer->status !== Customer::STATUS_DO_NOT_EMAIL) {
                $customer->previousStatus = [
                    'status' => $customer->status,
                    'source' => $customer->statusSource,
                    'note' => $customer->statusNote,
                    'changedById' => $customer->statusChangedById,
                    'changedAt' => $customer->statusChangedAt ? Db::prepareDateForDb($customer->statusChangedAt) : null,
                ];
            }
        } else {
            $customer->previousStatus = null;
        }

        $customer->status = $status;
        $customer->statusSource = $source;
        $customer->statusNote = $note;
        $customer->statusChangedById = Craft::$app->getUser()->getId();
        $customer->statusChangedAt = new DateTime();

        if (!$this->_saveCustomer($customer, !$isOptOut, !$isOptOut)) {
            return false;
        }

        // Nobody who has asked not to be emailed should get the rest of a sequence already under way.
        if ($status !== Customer::STATUS_ACTIVE) {
            AbandonedCart::$plugin->getRecoveries()->endRecoveriesForCustomer($customer, $status === Customer::STATUS_UNSUBSCRIBED ? Recovery::END_UNSUBSCRIBED : Recovery::END_DO_NOT_EMAIL);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_CHANGE_STATUS)) {
            $this->trigger(self::EVENT_AFTER_CHANGE_STATUS, new CustomerStatusEvent(['customer' => $customer, 'status' => $status, 'source' => $source, 'note' => $note]));
        }

        return true;
    }


    /**
     * Takes a customer off Do Not Email and gives them back the status they had before it, so a customer who had
     * unsubscribed stays unsubscribed.
     */
    public function removeDoNotEmail(Customer $customer): bool
    {
        if ($customer->status !== Customer::STATUS_DO_NOT_EMAIL) {
            return false;
        }

        $previous = $customer->previousStatus ?: [];

        if (($previous['status'] ?? Customer::STATUS_ACTIVE) !== Customer::STATUS_UNSUBSCRIBED) {
            return $this->changeStatus($customer, Customer::STATUS_ACTIVE, Customer::SOURCE_STAFF);
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_CHANGE_STATUS)) {
            $event = new CustomerStatusEvent(['customer' => $customer, 'status' => Customer::STATUS_UNSUBSCRIBED, 'source' => $previous['source'] ?? null, 'note' => $previous['note'] ?? null]);
            $this->trigger(self::EVENT_BEFORE_CHANGE_STATUS, $event);

            if (!$event->isValid) {
                return false;
            }
        }

        // The unsubscribe comes back as the customer made it, with its original source and date.
        $customer->status = Customer::STATUS_UNSUBSCRIBED;
        $customer->statusSource = $previous['source'] ?? null;
        $customer->statusNote = $previous['note'] ?? null;
        $customer->statusChangedById = $this->_getExistingUserId($previous['changedById'] ?? null);
        $customer->statusChangedAt = DateTimeHelper::toDateTime($previous['changedAt'] ?? null) ?: null;
        $customer->previousStatus = null;

        if (!$this->_saveCustomer($customer, true, true)) {
            return false;
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_CHANGE_STATUS)) {
            $this->trigger(self::EVENT_AFTER_CHANGE_STATUS, new CustomerStatusEvent(['customer' => $customer, 'status' => $customer->status, 'source' => $customer->statusSource, 'note' => $customer->statusNote]));
        }

        return true;
    }


    /**
     * Deletes a customer and everything Abandoned Cart holds about them: their carts' recovery history, emails, clicks
     * and skipped carts. Commerce's own orders and the customer's user account aren't touched.
     */
    public function deleteCustomer(Customer $customer): bool
    {
        if ($this->hasEventHandlers(self::EVENT_BEFORE_DELETE_CUSTOMER)) {
            $event = new CustomerEvent(['customer' => $customer]);
            $this->trigger(self::EVENT_BEFORE_DELETE_CUSTOMER, $event);

            if (!$event->isValid) {
                return false;
            }
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // Recoveries, and their emails, visits and history, go with the customer by foreign key. Skipped carts
            // only lose the link, so they're removed here.
            Db::delete(Table::SKIPPED_CARTS, ['customerId' => $customer->id]);
            Db::delete(Table::CUSTOMERS, ['id' => $customer->id]);

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_CUSTOMER)) {
            $this->trigger(self::EVENT_AFTER_DELETE_CUSTOMER, new CustomerEvent(['customer' => $customer]));
        }

        return true;
    }


    // Private Methods
    // =========================================================================

    /**
     * Records a customer's own unsubscribe or opt-in as the status underneath Do Not Email. Their current status
     * doesn't change, so `afterChangeStatus` isn't triggered until Do Not Email is removed. `beforeChangeStatus` is
     * triggered for both, and a plugin can cancel the opt-in but not the unsubscribe.
     */
    private function _changeStatusUnderDoNotEmail(Customer $customer, string $status, ?string $source, ?string $note, bool $isOptOut): bool
    {
        // A record without an earlier status counts as Can be emailed, as in `removeDoNotEmail()`. Repeating the
        // choice already kept leaves its original date alone.
        if (($customer->previousStatus['status'] ?? Customer::STATUS_ACTIVE) === $status) {
            return true;
        }

        // This is the only point where plugins see the choice as the customer's own, because removing Do Not Email
        // later restores an opt-in with the `staff` source. As in `changeStatus()`, the unsubscribe can't be cancelled.
        if ($this->hasEventHandlers(self::EVENT_BEFORE_CHANGE_STATUS)) {
            $event = new CustomerStatusEvent(['customer' => $customer, 'status' => $status, 'source' => $source, 'note' => $note]);
            $this->trigger(self::EVENT_BEFORE_CHANGE_STATUS, $event);

            if (!$event->isValid && !$isOptOut) {
                return false;
            }
        }

        $customer->previousStatus = [
            'status' => $status,
            'source' => $source,
            'note' => $note,
            'changedById' => Craft::$app->getUser()->getId(),
            'changedAt' => Db::prepareDateForDb(new DateTime()),
        ];

        return $this->_saveCustomer($customer, !$isOptOut, !$isOptOut);
    }

    private function _saveCustomer(Customer $customer, bool $runValidation, bool $cancelable): bool
    {
        $isNew = !$customer->id;
        $email = Customer::normalizeEmail((string)$customer->email);

        // A customer saved before internationalised addresses were accepted can have the punycode (`xn--`) form of
        // their address. Lookups match either form, so they keep it, and saving them can't collide with another row.
        if ($isNew || !in_array($customer->email, $this->_getEmailForms($email), true)) {
            $customer->email = $email;
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_CUSTOMER)) {
            $event = new CustomerEvent(['customer' => $customer, 'isNew' => $isNew]);
            $this->trigger(self::EVENT_BEFORE_SAVE_CUSTOMER, $event);

            if (!$event->isValid && $cancelable) {
                return false;
            }
        }

        if ($runValidation && !$customer->validate()) {
            return false;
        }

        $record = $isNew ? new CustomerRecord() : $this->_getCustomerRecordById($customer->id);
        $record->email = $customer->email;
        $record->userId = $customer->userId;
        $record->status = $customer->status;
        $record->statusSource = $customer->statusSource;
        $record->statusNote = $customer->statusNote;
        $record->statusChangedById = $customer->statusChangedById;
        $record->statusChangedAt = Db::prepareDateForDb($customer->statusChangedAt);
        $record->previousStatus = $customer->previousStatus ? Json::encode($customer->previousStatus) : null;
        $record->save(false);

        $customer->id = $record->id;
        $customer->uid = $record->uid;

        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_CUSTOMER)) {
            $this->trigger(self::EVENT_AFTER_SAVE_CUSTOMER, new CustomerEvent(['customer' => $customer, 'isNew' => $isNew]));
        }

        return true;
    }

    private function _getCustomerRowByEmail(string $email): ?array
    {
        $forms = $this->_getEmailForms(Customer::normalizeEmail($email));
        $rows = $this->_createCustomerQuery()->where(['email' => $forms])->all();

        // The database's collation can match more than one row, so the one stored in exactly this form comes first.
        foreach ($forms as $form) {
            foreach ($rows as $row) {
                if ($row['email'] === $form) {
                    return $row;
                }
            }
        }

        return $rows[0] ?? null;
    }

    /**
     * Before internationalised addresses were accepted, one could only be saved in its punycode (`xn--`) form, so a
     * normalised address is looked up in that form too.
     */
    private function _getEmailForms(string $email): array
    {
        if (!App::supportsIdn() || !preg_match('/[^\x00-\x7F]/', $email)) {
            return [$email];
        }

        $parts = explode('@', $email, 2);

        foreach ($parts as $i => $part) {
            if (preg_match('/[^\x00-\x7F]/', $part)) {
                $parts[$i] = idn_to_ascii($part, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            }
        }

        return in_array(false, $parts, true) ? [$email] : [$email, implode('@', $parts)];
    }

    /**
     * A user ID kept inside `previousStatus` isn't cleared by the `statusChangedById` foreign key when that user is
     * deleted, so it's only restored while the user still exists. Soft-deleted users still have their row.
     */
    private function _getExistingUserId(?int $userId): ?int
    {
        if (!$userId) {
            return null;
        }

        return (new Query())->from([CraftTable::USERS])->where(['id' => $userId])->exists() ? $userId : null;
    }

    private function _createCustomerQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'email',
                'userId',
                'status',
                'statusSource',
                'statusNote',
                'statusChangedById',
                'statusChangedAt',
                'previousStatus',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from([Table::CUSTOMERS]);
    }

    private function _getCustomerRecordById(int $id): CustomerRecord
    {
        $record = CustomerRecord::findOne($id);

        if (!$record) {
            throw new InvalidArgumentException("No customer exists with the ID “{$id}”.");
        }

        return $record;
    }
}
