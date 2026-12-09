<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\models\Recovery;

use Craft;
use craft\web\Controller;

use yii\base\InvalidArgumentException;
use yii\web\Response;

/**
 * Lets a signed-in customer turn cart reminder emails off or on from their account.
 */
class PreferencesController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $user = Craft::$app->getUser()->getIdentity();
        $customers = AbandonedCart::$plugin->getCustomers();
        $failure = Craft::t('abandoned-cart', 'Your cart reminder preference couldn’t be saved.');

        try {
            // The preference belongs to the account's current email address, which Commerce gives the customer's carts.
            // A record linked to the account under an earlier address no longer gets new carts.
            $customer = $customers->getCustomerByEmail($user->email) ?? $customers->getOrCreateCustomer($user->email, $user->id);
        } catch (InvalidArgumentException) {
            // A plugin or module refused the new customer record. Abandoned Cart won't email someone it has no record
            // for, so there's nothing to change.
            return $this->asFailure($failure);
        }

        $wantsEmails = (bool)$this->request->getRequiredBodyParam('emails');

        // Do Not Email is the store's decision, so the customer can't override it here.
        if ($customer->status === Customer::STATUS_DO_NOT_EMAIL) {
            return $this->asModelFailure($customer, Craft::t('abandoned-cart', 'Your cart reminder preference can’t be changed here. Please contact us.'), 'customer');
        }

        $status = $wantsEmails ? Customer::STATUS_ACTIVE : Customer::STATUS_UNSUBSCRIBED;

        if ($customer->status !== $status && !$customers->changeStatus($customer, $status, Customer::SOURCE_ACCOUNT)) {
            return $this->asModelFailure($customer, $failure, 'customer');
        }

        // A cart the customer left before changing their account's email address is still in recovery under the
        // earlier address's record, so turning reminders off stops it too. The earlier addresses' own statuses are left
        // alone, as an address the account has given up may now be someone else's.
        if (!$wantsEmails) {
            foreach ($customers->getCustomersByUserId($user->id) as $linked) {
                if ($linked->id !== $customer->id) {
                    AbandonedCart::$plugin->getRecoveries()->endRecoveriesForCustomer($linked, Recovery::END_UNSUBSCRIBED);
                }
            }
        }

        return $this->asModelSuccess($customer, $wantsEmails
            ? Craft::t('abandoned-cart', 'We’ll remind you about carts you leave behind.')
            : Craft::t('abandoned-cart', 'We won’t email you about carts you leave behind.'), 'customer');
    }
}
