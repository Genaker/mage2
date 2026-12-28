<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Cart\Cart;
use Mage\Order\Order;
use Mage\Product\Product;
use Magento\Framework\Exception\LocalizedException;

class OrderTest extends ShopTestCase
{
    private function order(): \Magento\Sales\Model\Order
    {
        return Cart::create()->add(self::SIMPLE, 3)->add(self::CONFIGURABLE, 1, ['color' => 'Black', 'size' => 'M'])
            ->email('anna@example.com')->address(self::ADDRESS)
            ->shipping('flatrate_flatrate')->payment('checkmo')->order();
    }

    public function testFromTheInvoiceToTheRefund(): void
    {
        $number = $this->order()->getIncrementId();
        $invoice = Order::invoice($number);
        self::assertEqualsWithDelta((float)Mage::order($number)->getGrandTotal(), (float)$invoice->getGrandTotal(), 0.01);
        self::assertSame('processing', Mage::order($number)->getState());

        $shipment = Order::ship($number, tracking: ['1Z999', '1Z998'], carrier: 'ups');
        self::assertSame(4.0, (float)$shipment->getTotalQty());
        self::assertSame(['1Z999', '1Z998'], array_values(array_map(static fn ($t) => $t->getTrackNumber(), $shipment->getAllTracks())));
        self::assertSame('complete', Mage::order($number)->getState());

        $refund = Order::refund($number);
        self::assertEqualsWithDelta((float)$invoice->getGrandTotal(), (float)$refund->getGrandTotal(), 0.01);
        self::assertSame('closed', Mage::order($number)->getState());
        self::assertSame('closed', Mage::orders()->where('increment_id', $number)->value('state'), 'it is saved');
    }

    public function testOnlyAPart(): void
    {
        $order = $this->order();
        $price = (float)$order->getItemsCollection()->getFirstItem()->getPrice();
        self::assertEqualsWithDelta(2.0, (float)Order::invoice($order, [self::SIMPLE => 2])->getTotalQty(), 0.001);
        self::assertSame(1.0, (float)Order::ship($order, ['MH01-M-Black' => 1])->getTotalQty());
        self::assertSame('processing', Mage::order((int)$order->getId())->getState());
        $stock = Product::stock(self::SIMPLE);
        $refund = Order::refund($order, [self::SIMPLE => 1], shipping: 0, restock: true);
        self::assertEqualsWithDelta($price, (float)$refund->getSubtotal(), 0.01);
        self::assertSame(0.0, (float)$refund->getShippingAmount());
        self::assertSame($stock + 1, Product::stock(self::SIMPLE));
    }

    public function testCancelAndHold(): void
    {
        $order = $this->order();
        self::assertSame('holded', Order::hold($order)->getState());
        self::assertSame('new', Order::unhold($order)->getState());
        self::assertSame('canceled', Order::cancel($order)->getState());
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('cannot be canceled');
        Order::cancel($order);
    }

    public function testComment(): void
    {
        $order = $this->order();
        $order = Order::comment($order, 'Call before the delivery', visible: true);
        self::assertSame('pending', $order->getStatus());
        $history = Mage::query(\Magento\Sales\Model\ResourceModel\Order\Status\History\Collection::class)
            ->where('parent_id', $order->getId())->where('comment', 'Call before the delivery')->sole();
        self::assertSame(1, (int)$history->getIsVisibleOnFront());
        self::assertSame('processing', Order::comment($order, 'Paid by phone', 'processing')->getStatus());
    }

    public function testUnknownProductOfTheOrder(): void
    {
        $this->expectExceptionMessage('has no product nothing');
        Order::invoice($this->order(), ['nothing' => 1]);
    }

    public function testNothingLeftToInvoice(): void
    {
        $order = $this->order();
        Order::invoice($order);
        $this->expectException(\Exception::class);
        Order::invoice($order);
    }
}
