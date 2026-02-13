<?php
/**
 * Order management class
 * 
 * Provides simplified access to Magento order operations.
 * 
 * @category   Mage
 * @package    Mage_Order
 * @author     Mage Development Team
 * @copyright  Copyright © All rights reserved.
 * @license    GPL-3.0
 * @since      1.0.0
 */

namespace Mage\Order;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\OrderRepository;

/**
 * Order Class
 * 
 * Provides methods for retrieving orders by ID or increment ID.
 * 
 * @package Mage\Order
 * @since   1.0.0
 */
class Order
{
    /**
     * Get order by ID or increment ID
     * 
     * Retrieves an order using either the internal order ID (integer)
     * or the customer-facing increment ID (string).
     * 
     * @param string|int $id Order ID (integer) or increment ID (string)
     * 
     * @return \Magento\Sales\Api\Data\OrderInterface The order object
     * 
     * @example
     * ```php
     * // Get by numeric ID
     * $order = Order::getOrder(123);
     * 
     * // Get by increment ID (order number)
     * $order = Order::getOrder('000000123');
     * ```
     */
    public static function getOrder($id)
    {
        if (is_string($id)) {
            return \Mage::get(OrderInterface::class)->loadByIncrementId($id);
        }
        if (is_int($id)) {
            return \Mage::get(OrderRepository::class)->get($id);
        }
    }
}