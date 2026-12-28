<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Cart\Cart;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class CartTest extends ShopTestCase
{
    public function testFromTheProductToTheOrder(): void
    {
        $before = Mage::orders()->count();
        $order = Cart::create()
            ->add(self::SIMPLE, 2)
            ->add(self::CONFIGURABLE, 1, ['color' => 'Black', 'size' => 'M'])
            ->email('anna@example.com')
            ->address(self::ADDRESS)
            ->shipping('flatrate_flatrate')
            ->payment('checkmo')
            ->order();

        self::assertSame($before + 1, Mage::orders()->count());
        $saved = Mage::order($order->getIncrementId());
        self::assertSame((int)$order->getId(), (int)$saved->getId());
        self::assertSame('anna@example.com', $saved->getCustomerEmail());
        self::assertSame('Anna', $saved->getCustomerFirstname());
        self::assertTrue((bool)$saved->getCustomerIsGuest());
        self::assertSame('Texas', $saved->getShippingAddress()->getRegion());
        self::assertSame('checkmo', $saved->getPayment()->getMethod());
        $quantities = [];
        foreach ($saved->getAllVisibleItems() as $item) {
            $quantities[$item->getSku()] = (float)$item->getQtyOrdered();
        }
        self::assertEquals([self::SIMPLE => 2.0, 'MH01-M-Black' => 1.0], $quantities);
        self::assertEqualsWithDelta(
            (float)$saved->getSubtotal() + (float)$saved->getShippingAmount() + (float)$saved->getTaxAmount(),
            (float)$saved->getGrandTotal() - (float)$saved->getDiscountAmount(),
            0.01
        );
    }

    public function testQuantities(): void
    {
        $cart = Cart::create()->add(self::SIMPLE);
        $price = $cart->subtotal();
        self::assertGreaterThan(0, $price);
        self::assertSame(1.0, $cart->count());
        self::assertSame(3.0, $cart->add(self::SIMPLE, 2)->count());
        self::assertCount(1, $cart->items());
        self::assertSame(5.0, $cart->update(self::SIMPLE, 5)->count());
        self::assertEqualsWithDelta($price * 5, $cart->subtotal(), 0.01);
        self::assertSame(5.0, Cart::find($cart->id())->count(), 'it is saved');
        self::assertFalse($cart->update(self::SIMPLE, 0)->has(self::SIMPLE));
        self::assertTrue($cart->isEmpty());
        self::assertSame(0.0, $cart->total());
        self::assertTrue($cart->add(self::SIMPLE)->clear()->isEmpty());
    }

    public function testTwoSizesOfOneProduct(): void
    {
        $cart = Cart::create()
            ->add(self::CONFIGURABLE, 1, ['color' => 'Black', 'size' => 'M'])
            ->add(self::CONFIGURABLE, 1, ['color' => 'gray', 'size' => 'L']);
        self::assertTrue($cart->has('MH01-M-Black'));
        self::assertTrue($cart->has('MH01-L-Gray'));
        self::assertFalse($cart->remove('MH01-M-Black')->has('MH01-M-Black'));
        self::assertTrue($cart->has('MH01-L-Gray'));
    }

    public function testMissingOptionIsNamed(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose "size"');
        Cart::create()->add(self::CONFIGURABLE, 1, ['color' => 'Black']);
    }

    public function testWrongOptionShowsThePossibleOnes(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessageMatches('/has no color "Pink". Possible: .*Black/');
        Cart::create()->add(self::CONFIGURABLE, 1, ['color' => 'Pink', 'size' => 'M']);
    }

    public function testConfigurableWithoutOptions(): void
    {
        $this->expectException(LocalizedException::class);
        Cart::create()->add(self::CONFIGURABLE);
    }

    public function testUnknownProduct(): void
    {
        $this->expectException(NoSuchEntityException::class);
        Cart::create()->add('no-such-product');
    }

    public function testMoreThanInStock(): void
    {
        $this->expectException(LocalizedException::class);
        Cart::create()->add(self::SIMPLE, 1000000);
    }

    public function testWrongDeliveryShowsThePossibleOnes(): void
    {
        $cart = Cart::create()->add(self::SIMPLE)->address(self::ADDRESS);
        self::assertTrue($cart->shippingMethods()->has('flatrate_flatrate'));
        $this->expectExceptionMessageMatches('/no delivery "pigeon".*flatrate_flatrate/');
        $cart->shipping('pigeon');
    }

    public function testWrongCoupon(): void
    {
        $this->expectExceptionMessage('NOPE');
        Cart::create()->add(self::SIMPLE)->coupon('NOPE');
    }

    public function testCartWithoutAddressIsNotAnOrder(): void
    {
        $before = Mage::orders()->count();
        try {
            Cart::create()->add(self::SIMPLE)->email('anna@example.com')->order();
            self::fail('An order without an address');
        } catch (LocalizedException) {
            self::assertSame($before, Mage::orders()->count());
        }
    }

    public function testOrderOfACustomer(): void
    {
        $customer = Mage::customers()->first();
        $order = Cart::create()->customer((int)$customer->getId())->add(self::SIMPLE)
            ->address(self::ADDRESS)->shipping('flatrate_flatrate')->payment('checkmo')->order();
        self::assertSame((int)$customer->getId(), (int)$order->getCustomerId());
        self::assertFalse((bool)$order->getCustomerIsGuest());
        self::assertSame($customer->getEmail(), $order->getCustomerEmail());
    }
}
