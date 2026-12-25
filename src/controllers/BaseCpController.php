<?php
namespace verbb\abandonedcart\controllers;

use craft\web\Controller;

use craft\commerce\elements\db\OrderQuery;
use craft\commerce\elements\Order;

abstract class BaseCpController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-abandoned-cart');

        return true;
    }


    // Protected Methods
    // =========================================================================

    /**
     * The carts the real-cart pickers offer. Anything that takes a picked cart finds it with this query too, so it
     * never loads a completed order.
     */
    protected function findPickableCarts(): OrderQuery
    {
        return Order::find()
            ->isCompleted(false)
            ->hasLineItems(true)
            ->email(':notempty:')
            // Like discovery, this finds the carts through Commerce's index on the order status, which is only set
            // when an order is completed. Without it, each search reads every order the store has taken.
            ->andWhere(['commerce_orders.orderStatusId' => null])
            ->status(null);
    }
}
