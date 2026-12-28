<?php
declare(strict_types=1);

namespace Mage\Order;

use Mage\Cart\Cart;
use Mage\Support\Query;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\InvoiceItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackCreationInterfaceFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\RefundInvoiceInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order as OrderModel;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\ShipmentRepository;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection as CreditmemoCollection;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Collection as ShipmentCollection;

/**
 * What happens to an order after it is made. The order is its number (text), its ID (integer) or the order itself.
 *
 * The items are ['sku' => quantity]; without them it is everything that is left.
 */
trait Actions
{
    /**
     * @param bool $capture take the money now, with the payment method of the order
     * @param bool $notify send an e-mail to the customer
     */
    public static function invoice(
        int|string|OrderModel $order,
        array $items = [],
        bool $capture = true,
        bool $notify = false
    ): Invoice {
        $order = self::model($order);
        $id = \Mage::get(InvoiceOrderInterface::class)->execute(
            $order->getEntityId(),
            $capture,
            self::items($order, $items, InvoiceItemCreationInterfaceFactory::class),
            $notify
        );

        return \Mage::get(InvoiceRepository::class)->get($id);
    }

    /**
     * Order::ship('000000012', tracking: '1Z999', carrier: 'ups')
     *
     * @param string|array $tracking one number or several
     * @param string $carrier ups, usps, fedex, dhl or custom
     */
    public static function ship(
        int|string|OrderModel $order,
        array $items = [],
        string|array $tracking = [],
        string $carrier = 'custom',
        ?string $title = null,
        bool $notify = false
    ): Shipment {
        $order = self::model($order);
        $tracks = [];
        foreach (array_filter((array)$tracking, static fn ($number) => $number !== '') as $number) {
            $track = \Mage::get(ShipmentTrackCreationInterfaceFactory::class)->create();
            $track->setTrackNumber((string)$number);
            $track->setCarrierCode($carrier);
            $track->setTitle($title ?? strtoupper($carrier));
            $tracks[] = $track;
        }
        $id = \Mage::get(ShipOrderInterface::class)->execute(
            $order->getEntityId(),
            self::items($order, $items, ShipmentItemCreationInterfaceFactory::class),
            $notify,
            false,
            null,
            $tracks
        );

        return \Mage::get(ShipmentRepository::class)->get($id);
    }

    /**
     * @param float|null $shipping how much of the delivery to give back, all of it by default
     * @param bool $restock put the products back in stock
     * @param bool $online give the money back through the payment method; otherwise it is only written down
     */
    public static function refund(
        int|string|OrderModel $order,
        array $items = [],
        ?float $shipping = null,
        bool $restock = false,
        bool $online = false,
        bool $notify = false
    ): Creditmemo {
        $order = self::model($order);
        $rows = self::items($order, $items, CreditmemoItemCreationInterfaceFactory::class);
        $arguments = \Mage::get(CreditmemoCreationArgumentsInterfaceFactory::class)->create();
        if ($shipping !== null) {
            $arguments->setShippingAmount($shipping);
        }
        if ($restock) {
            $extension = $arguments->getExtensionAttributes() ?? \Mage::get(
                \Magento\Sales\Api\Data\CreditmemoCreationArgumentsExtensionInterfaceFactory::class
            )->create();
            $extension->setReturnToStockItems(array_map(
                static fn ($item) => (int)$item->getId(),
                $items ? self::findItems($order, $items) : array_values($order->getAllItems())
            ));
            $arguments->setExtensionAttributes($extension);
        }
        if ($online) {
            $invoices = $order->getInvoiceCollection()->getItems();
            if (count($invoices) !== 1) {
                throw new LocalizedException(__(
                    'The order %1 has %2 invoices. An online refund needs exactly one, use RefundInvoiceInterface',
                    $order->getIncrementId(),
                    count($invoices)
                ));
            }
            $id = \Mage::get(RefundInvoiceInterface::class)
                ->execute(reset($invoices)->getId(), $rows, true, $notify, false, null, $arguments);
        } else {
            $id = \Mage::get(RefundOrderInterface::class)
                ->execute($order->getEntityId(), $rows, $notify, false, null, $arguments);
        }

        return \Mage::get(CreditmemoRepository::class)->get($id);
    }

    public static function cancel(int|string|OrderModel $order): OrderModel
    {
        $order = self::model($order);
        if (!$order->canCancel()) {
            throw new LocalizedException(__('The order %1 cannot be canceled', $order->getIncrementId()));
        }
        \Mage::get(OrderManagementInterface::class)->cancel($order->getEntityId());

        return self::findOrFail((int)$order->getEntityId());
    }

    public static function hold(int|string|OrderModel $order): OrderModel
    {
        return self::save(self::model($order)->hold());
    }

    public static function unhold(int|string|OrderModel $order): OrderModel
    {
        return self::save(self::model($order)->unhold());
    }

    /**
     * A comment in the history of the order, and a new status if it is given
     *
     * @param bool $visible the customer sees it in the account
     */
    public static function comment(
        int|string|OrderModel $order,
        string $text,
        ?string $status = null,
        bool $visible = false
    ): OrderModel {
        $order = self::model($order);
        $order->addCommentToStatusHistory($text, $status ?? false, $visible);

        return self::save($order);
    }

    /**
     * The same products in a new cart, with the options, the customer and the addresses of the order:
     * Order::reorder('000000012')->shipping('flatrate_flatrate')->payment('checkmo')->order()
     *
     * The prices are the ones of today.
     */
    public static function reorder(int|string|OrderModel $order): Cart
    {
        $order = self::model($order);
        $cart = Cart::create((int)$order->getStoreId());
        $order->getCustomerId() ? $cart->customer((int)$order->getCustomerId()) : $cart->email($order->getCustomerEmail());
        foreach ($order->getAllVisibleItems() as $item) {
            $request = $item->getProductOptionByCode('info_buyRequest') ?: [];
            $choice = array_intersect_key($request, array_flip(
                ['super_attribute', 'bundle_option', 'bundle_option_qty', 'options', 'links']
            ));
            $cart->add((int)$item->getProductId(), (float)$item->getQtyOrdered(), $choice);
        }
        $cart->billingAddress(self::address($order->getBillingAddress()));
        if ($order->getShippingAddress()) {
            $cart->shippingAddress(self::address($order->getShippingAddress()));
        }

        return $cart;
    }

    /**
     * Order::invoices()->where('state', 2)->get(), or only of one order: Order::invoices('000000012')
     */
    public static function invoices(int|string|OrderModel|null $order = null): Query
    {
        return self::documents(InvoiceCollection::class, $order);
    }

    public static function shipments(int|string|OrderModel|null $order = null): Query
    {
        return self::documents(ShipmentCollection::class, $order);
    }

    public static function creditmemos(int|string|OrderModel|null $order = null): Query
    {
        return self::documents(CreditmemoCollection::class, $order);
    }

    // ---------------------------------------------------------------- inside

    private static function documents(string $collection, int|string|OrderModel|null $order): Query
    {
        $query = new Query(\Mage::create($collection));

        return $order === null ? $query : $query->where('order_id', (int)self::model($order)->getEntityId());
    }

    private static function address(Address $address): array
    {
        return array_intersect_key($address->getData(), array_flip([
            'prefix', 'firstname', 'middlename', 'lastname', 'suffix', 'company', 'street', 'city', 'region',
            'region_id', 'postcode', 'country_id', 'telephone', 'fax', 'vat_id', 'email',
        ]));
    }

    private static function model(int|string|OrderModel $order): OrderModel
    {
        // always the object that Magento's own services change, otherwise an old copy could be saved over it
        return self::findOrFail($order instanceof OrderModel ? (int)$order->getEntityId() : $order);
    }

    private static function save(OrderModel $order): OrderModel
    {
        return \Mage::get(OrderRepositoryInterface::class)->save($order);
    }

    private static function items(OrderModel $order, array $items, string $factory): array
    {
        $rows = [];
        foreach (self::findItems($order, $items) as $sku => $item) {
            // these setters do not give the object back in every class
            $row = \Mage::get($factory)->create();
            $row->setOrderItemId((int)$item->getId());
            $row->setQty((float)$items[$sku]);
            $rows[] = $row;
        }

        return $rows;
    }

    private static function findItems(OrderModel $order, array $items): array
    {
        $found = [];
        foreach (array_keys($items) as $sku) {
            foreach ($order->getAllVisibleItems() as $item) {
                if ((string)$item->getSku() === (string)$sku) {
                    $found[$sku] = $item;
                }
            }
            if (!isset($found[$sku])) {
                throw new LocalizedException(__('The order %1 has no product %2', $order->getIncrementId(), $sku));
            }
        }

        return $found;
    }
}
