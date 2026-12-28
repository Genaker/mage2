<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Cart\Cart;
use Mage\Coupon\Coupon;
use Mage\Customer\Customer;
use Mage\Wishlist\Wishlist;

class CustomerTest extends ShopTestCase
{
    private const EMAIL = 'mage-anna@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Customer::create(['firstname' => 'Anna', 'lastname' => 'Lee', 'email' => self::EMAIL], 'Strong-pass-1');
    }

    protected function tearDown(): void
    {
        Customer::logout();
        parent::tearDown();
        \Mage\Support\Shop::forget(\Magento\Customer\Model\CustomerRegistry::class);
    }

    public function testUpdateAndDelete(): void
    {
        self::assertSame('Bond', Customer::update(self::EMAIL, ['lastname' => 'Bond', 'group_id' => 2])->getLastname());
        self::assertSame(2, (int)Mage::customers()->where('email', self::EMAIL)->value('group_id'));
        self::assertSame('Wholesale', Customer::groups()[2]);
        Customer::delete(self::EMAIL);
        self::assertNull(Mage::customer(self::EMAIL));
    }

    public function testAddresses(): void
    {
        Customer::addAddress(self::EMAIL, array_diff_key(self::ADDRESS, ['firstname' => 1, 'lastname' => 1]));
        Customer::addAddress(self::EMAIL, ['city' => 'Dallas'] + self::ADDRESS, default: false);
        self::assertSame(['Austin', 'Dallas'], Customer::addresses(self::EMAIL)->map(static fn ($a) => $a->getCity())->all());
        $first = Customer::addresses(self::EMAIL)->first();
        self::assertSame(['Anna', 'Lee', 'TX'], [$first->getFirstname(), $first->getLastname(), $first->getRegion()->getRegionCode()]);
        $address = Mage::customer(self::EMAIL)->getDefaultShippingAddress();
        self::assertSame('Austin', $address->getCity());

        $order = Cart::create()->customer(self::EMAIL)->add(self::SIMPLE)
            ->shipping('flatrate_flatrate')->payment('checkmo')->order();
        self::assertSame('Austin', $order->getShippingAddress()->getCity(), 'the default address is used');
    }

    public function testLogin(): void
    {
        self::assertNull(Mage::customer());
        self::assertFalse(Customer::attempt(self::EMAIL, 'wrong'));
        self::assertNull(Mage::customer());
        self::assertTrue(Customer::attempt(self::EMAIL, 'Strong-pass-1'));
        self::assertSame(self::EMAIL, Mage::customer()->getEmail());
        Customer::logout();
        self::assertNull(Mage::customer());
        Customer::setPassword(self::EMAIL, 'Other-pass-2');
        self::assertFalse(Customer::attempt(self::EMAIL, 'Strong-pass-1'));
        self::assertTrue(Customer::attempt(self::EMAIL, 'Other-pass-2'));
        Customer::logout();
        self::assertSame(self::EMAIL, Customer::login(self::EMAIL)->getEmail());
        self::assertSame(self::EMAIL, Mage::customer()->getEmail());
    }

    public function testNewsletter(): void
    {
        self::assertFalse(Customer::isSubscribed('mage-guest@example.com'));
        Customer::subscribe('mage-guest@example.com');
        self::assertTrue(Customer::isSubscribed('mage-guest@example.com'));
        Customer::unsubscribe('mage-guest@example.com');
        self::assertFalse(Customer::isSubscribed('mage-guest@example.com'));
        Customer::unsubscribe('mage-nobody@example.com');
    }

    public function testWishlist(): void
    {
        $list = Wishlist::of(self::EMAIL)->add(self::SIMPLE, 2)->add('24-MB04');
        self::assertCount(2, $list->items());
        self::assertTrue(Wishlist::of(self::EMAIL)->has(self::SIMPLE), 'it is saved');
        self::assertFalse($list->remove(self::SIMPLE)->has(self::SIMPLE));
        self::assertTrue($list->has('24-MB04'));
        $this->expectExceptionMessage('has no product');
        $list->remove('MH01');
    }

    public function testCouponInPercent(): void
    {
        Coupon::create('MAGE10', percent: 10, minimum: 100);
        $cart = Cart::create()->address(self::ADDRESS)->add(self::SIMPLE, 4);
        $sum = $cart->subtotal();
        self::assertGreaterThan(100, $sum);
        self::assertSame(0.0, $cart->discount());
        self::assertEqualsWithDelta($sum / 10, $cart->coupon('MAGE10')->discount(), 0.01);
        self::assertSame(0.0, $cart->coupon(null)->discount());

        $small = Cart::create()->address(self::ADDRESS)->add(self::SIMPLE);
        self::assertLessThan(100, $small->subtotal());
        try {
            $small->coupon('MAGE10');
            self::fail('Less than the minimum');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            self::assertStringContainsString('MAGE10', $e->getMessage());
        }
        Coupon::delete('MAGE10');
        self::assertNull(Coupon::find('MAGE10'));
    }

    public function testCouponWithASum(): void
    {
        Coupon::create('MAGE5', amount: 5, uses: 3, to: '2099-01-31');
        self::assertSame(3, (int)Coupon::findOrFail('MAGE5')->getUsageLimit());
        self::assertSame(5.0, Cart::create()->address(self::ADDRESS)->add(self::SIMPLE, 2)->coupon('MAGE5')->discount());
        Coupon::create('MAGEFREE', freeShipping: true);
        $cart = Cart::create()->address(self::ADDRESS)->add(self::SIMPLE)->shipping('flatrate_flatrate');
        self::assertSame(5.0, $cart->shippingPrice());
        self::assertSame(0.0, $cart->coupon('MAGEFREE')->shippingPrice());
        self::assertSame(5.0, $cart->coupon(null)->shippingPrice());
        $cart = Cart::create()->address(self::ADDRESS)->add(self::SIMPLE)->coupon('MAGEFREE')->shipping('flatrate_flatrate');
        self::assertSame(0.0, $cart->shippingPrice(), 'the coupon was first');
        $this->expectExceptionMessage('is there already');
        Coupon::create('MAGE5', percent: 1);
    }

    public function testCouponWithoutDiscount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Coupon::create('MAGE0');
    }

    public function testCartTotalsAndPayments(): void
    {
        $cart = Cart::create()->address(self::ADDRESS)->add(self::SIMPLE)->shipping('flatrate_flatrate');
        self::assertEqualsWithDelta($cart->total(), $cart->subtotal() + $cart->tax() + $cart->shippingPrice() - $cart->discount(), 0.01);
        self::assertTrue($cart->paymentMethods()->has('checkmo'));
        $id = $cart->id();
        $cart->delete();
        $this->expectExceptionMessage('There is no cart');
        Cart::find($id);
    }
}
