<?php
/**
 * Cart management class
 * 
 * Provides simplified access to Magento cart (quote) operations.
 * 
 * @category   Mage
 * @package    Mage_Cart
 * @author     Mage Development Team
 * @copyright  Copyright © All rights reserved.
 * @license    GPL-3.0
 * @since      1.0.0
 */

namespace Mage\Cart;

use Magento\Quote\Model\Quote;
use Mage\Product\Product;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Model\QuoteRepository;
use Magento\Customer\Api\CustomerRepositoryInterface as Customer;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\QuoteManagement;

/**
 * Cart Class
 * 
 * Provides methods for managing shopping carts (quotes) including
 * adding products, retrieving cart data, and placing orders.
 * 
 * @package Mage\Cart
 * @since   1.0.0
 */
class Cart
{
    /**
     * Cached cart instance
     * 
     * @var Quote|null
     */
    public static $cart = null;

    /**
     * Get cart by ID
     * 
     * Retrieves a cart (quote) by its ID. Accepts both integer IDs
     * and masked/hashed string IDs (for guest carts).
     * 
     * @param int|string $id Cart ID (integer) or masked cart ID (string)
     * 
     * @return Quote The cart object
     * 
     * @example
     * ```php
     * // Get by numeric ID
     * $cart = Cart::getById(123);
     * 
     * // Get by masked ID (guest cart)
     * $cart = Cart::getById('abc123def456');
     * ```
     */
    public static function getById($id)
    {
        if (is_string($id)) {
            $id = static::getQuoteIdFromMaskedHash($id);
        }
        return \Mage::get(QuoteRepository::class)->get($id);
    }

    /**
     * Convert masked cart ID to numeric ID
     * 
     * Converts a masked/hashed cart ID (used for guest carts) to
     * the actual numeric cart ID.
     * 
     * @param string $mask The masked cart ID
     * 
     * @return int The numeric cart ID
     * 
     * @throws \Exception If cart with given mask cannot be found
     */
    public static function getQuoteIdFromMaskedHash($mask)
    {
        try {
            return \Mage::get(MaskedQuoteIdToQuoteIdInterface::class)->execute($mask);
        } catch (\Exception $e) {
            throw new \Exception('Could not find a cart with ID :' . $mask);
        }
    }
    
    /**
     * Add products to cart
     * 
     * Adds one or more products to the current customer's cart.
     * Accepts products by ID, SKU, or Product object.
     * 
     * @param array|string|int|Product $productIdentifiers Product ID(s), SKU(s), or Product object(s)
     * @param int $qty Quantity to add (default: 1)
     * @param int|null $storeId Store ID (default: null for current store)
     * 
     * @return Quote The updated cart object
     * 
     * @throws \Exception If product cannot be added
     * 
     * @example
     * ```php
     * // Add single product by ID
     * Cart::addProducts(123, 2);
     * 
     * // Add single product by SKU
     * Cart::addProducts('ABC-123', 1);
     * 
     * // Add multiple products
     * Cart::addProducts([123, 'DEF-456'], 1);
     * ```
     */
    public static function addProducts(array|string|int|Product $productIdentifiers, int $qty = 1, $storeId = null)
    {
        if (!is_array($productIdentifiers)) {
            $id = $productIdentifiers;
            $productIdentifiers = [];
            $productIdentifiers[] = $id;
        }

        try {
            /**
             * @var \Magento\Quote\Model\Quote
             */
            $cart = \Mage::get(CheckoutSession::class)->getQuote();

            foreach ($productIdentifiers as $productIdentifier) {
                if (is_int($productIdentifier)) {
                    $product = Product::getById($productIdentifier);
                }
                if (is_string($productIdentifier)) {
                    $product = Product::getBySku($productIdentifier);
                }
                if ($productIdentifier instanceof \Magento\Catalog\Model\Product) {
                    $product = $productIdentifier;
                }
                $cart->addProduct($product, $qty, $storeId);
            }
            return $cart->save();
        } catch (\Exception $e) {
            throw $e;
        }
    }

    /**
     * Get all items in the current cart
     * 
     * @return \Magento\Quote\Model\Quote\Item[] Array of cart items
     * 
     * @example
     * ```php
     * $items = Cart::getItems();
     * foreach ($items as $item) {
     *     echo $item->getName();
     * }
     * ```
     */
    public static function getItems()
    {
        /**
         * @var \Magento\Quote\Model\Quote
         */
        $cart = \Mage::get(CheckoutSession::class)->getQuote();
        return $cart->getItems();
    }

    /**
     * Get cart object
     * 
     * Retrieves either the current customer's cart or a specific cart by ID.
     * 
     * @param string|int|null $id Optional cart ID (null for current cart)
     * 
     * @return Quote The cart object
     * 
     * @example
     * ```php
     * // Get current customer's cart
     * $cart = Cart::getCart();
     * 
     * // Get specific cart
     * $cart = Cart::getCart(123);
     * ```
     */
    public static function getCart(string|int $id = null)
    {
        if ($id === null)
            return \Mage::get(CheckoutSession::class)->getQuote();
        else
            return self::getById($id);
    }

    /**
     * Submit cart and create order
     * 
     * Submits the cart with sample billing and shipping information.
     * 
     * NOTE: This is a simplified implementation for testing/demo purposes.
     * In production, you should pass actual customer and address data.
     * 
     * @param array|null $cartData Optional cart data (currently not implemented)
     * 
     * @return \Magento\Sales\Api\Data\OrderInterface The created order
     * 
     * @todo Refactor to accept actual billing/shipping/payment data from parameters
     * 
     * @example
     * ```php
     * $order = Cart::submit();
     * ```
     */
    public static function submit($cartData = null)
    {
        // $customer = \Mage::get(Customer::class)->getById($customerId);
        $cart = static::getCart();
        // Assign the customer to the quote
        // $cart->assignCustomer($customer);

        $billingAddress = [
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'johnm@test.com',
            'street' => '123 Main St',
            'city' => 'Anytown',
            'country_id' => 'US',
            'region' => 'NY',
            'postcode' => '12345',
            'telephone' => '1234567890',
            'save_in_address_book' => 0
        ];

        $cart->getBillingAddress()->addData($billingAddress);

        $shippingAddress = [
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'john@test.com',
            'street' => '123 Main St',
            'city' => 'Anytown',
            'country_id' => 'US',
            'region' => 'NY',
            'postcode' => '12345',
            'telephone' => '1234567890',
            'save_in_address_book' => 0
        ];

        $cart->getShippingAddress()->addData($shippingAddress);

        $shippingAddress = $cart->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true)
            ->collectShippingRates()
            ->setShippingMethod('freeshipping_freeshipping'); // For Free Shipping

        /*$payment = array(
            'cc_owner' => 'ffffffffff',
            'cc_type' => 'VI',
            'cc_number' => 1234567890123456,
            'cc_exp_month' => 11,
            'cc_exp_year' => 2015,
            'cc_cid' => 123
        );
        $cart->getPayment()->addData($payment);
        $cart->setPaymentData($payment);*/

        $cart->setPaymentMethod('checkmo'); // For Check / Money order
        $cart->setInventoryProcessed(false); // Prevents inventory decrement

        $cart->getPayment()->importData(['method' => 'checkmo']);

        // Attempt to save the quote and create an order from it
        $cart->collectTotals()->save();

        return \Mage::get(QuoteManagement::class)->submit($cart);
    }

    /**
     * Place an order from a cart
     * 
     * Places an order using the specified cart ID and payment method.
     * 
     * @param int $cartId The cart (quote) ID
     * @param string|null $paymentMethod The payment method code (currently not used)
     * 
     * @return \Magento\Sales\Api\Data\OrderInterface The created order
     * 
     * @example
     * ```php
     * $order = Cart::placeOrder(123, 'checkmo');
     * ```
     */
    public static function placeOrder($cartId, $paymentMethod = null)
    {
        return \Mage::get(QuoteManagement::class)->placeOrder($cartId);
    }
}