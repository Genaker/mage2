<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Admin\Admin;
use Mage\Cart\Cart;
use Mage\Customer\Customer;
use Mage\Customer\Group;
use Mage\Order\Order;
use Mage\Product\Product;
use Mage\Report\Report;
use Mage\Url\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class MoreTest extends ShopTestCase
{
    private const SECOND = '24-MB04';

    // ---------------------------------------------------------------- orders

    public function testOrderAgain(): void
    {
        $first = $this->order(static fn (Cart $cart) => $cart
            ->add(self::SIMPLE, 2)->add(self::CONFIGURABLE, 1, ['color' => 'Black', 'size' => 'M']));
        $cart = Order::reorder($first);
        $second = $cart->shipping('flatrate_flatrate')->payment('checkmo')->order();

        self::assertNotEquals($first->getId(), $second->getId());
        $items = static fn ($order) => array_map(
            static fn ($item) => [$item->getSku(), (float)$item->getQtyOrdered(), (float)$item->getPrice()],
            array_values($order->getAllVisibleItems())
        );
        self::assertSame($items($first), $items($second));
        self::assertCount(2, $items($second));
        self::assertSame('Austin', $second->getShippingAddress()->getCity());
        self::assertSame($first->getShippingAddress()->getRegionId(), $second->getShippingAddress()->getRegionId());
        self::assertSame('more@example.com', $second->getCustomerEmail());
        self::assertEquals($first->getGrandTotal(), $second->getGrandTotal());
    }

    public function testDocumentsOfAnOrder(): void
    {
        $order = $this->order(static fn (Cart $cart) => $cart->add(self::SIMPLE));
        self::assertSame(0, Order::invoices($order)->count());
        $invoice = Order::invoice($order);
        $shipment = Order::ship($order);
        $creditmemo = Order::refund($order);
        self::assertEquals($invoice->getId(), Order::invoices($order)->first()->getId());
        self::assertEquals($shipment->getId(), Order::shipments($order)->first()->getId());
        self::assertEquals($creditmemo->getId(), Order::creditmemos($order)->first()->getId());
        self::assertGreaterThan(1, Order::invoices()->count());
    }

    // ---------------------------------------------------------------- products

    public function testGroupedProduct(): void
    {
        Product::createGrouped(['sku' => 'test-set', 'name' => 'Test set'], [self::SIMPLE => 2, self::SECOND]);
        $this->inStock('test-set');
        self::assertSame('grouped', Mage::product('test-set')->getTypeId());
        $cart = Cart::create()->add('test-set', 1, [self::SIMPLE => 3, self::SECOND => 1]);
        self::assertEqualsCanonicalizing([self::SIMPLE, self::SECOND], $cart->items()->map->getSku()->all());
        self::assertSame(4.0, $cart->count());

        $this->expectException(LocalizedException::class);
        Cart::create()->add('test-set', 1, ['nothing' => 1]);
    }

    public function testBundleCostsAsItsProducts(): void
    {
        Product::createBundle(
            ['sku' => 'test-kit', 'name' => 'Test kit'],
            ['Bag' => [self::SIMPLE, self::SECOND], 'Second' => [self::SECOND => 2]]
        );
        $this->inStock('test-kit');
        $cart = Cart::create()->add('test-kit', 1, ['Bag' => self::SIMPLE, 'Second' => self::SECOND]);
        $price = static fn ($sku) => (float)Mage::product($sku)->getFinalPrice();
        self::assertEqualsWithDelta($price(self::SIMPLE) + 2 * $price(self::SECOND), $cart->subtotal(), 0.001);
        self::assertTrue($cart->has('test-kit'));

        $this->expectException(LocalizedException::class);
        Cart::create()->add('test-kit', 1, ['Bag' => 'nothing', 'Second' => self::SECOND]);
    }

    public function testBundleWithItsOwnPrice(): void
    {
        Product::createBundle(['sku' => 'test-fixed', 'name' => 'Kit', 'price' => 15], ['Bag' => [self::SIMPLE]]);
        $this->inStock('test-fixed');
        self::assertSame(15.0, Cart::create()->add('test-fixed', 2, ['Bag' => self::SIMPLE])->subtotal() / 2);
    }

    public function testCustomOptions(): void
    {
        Product::create(['sku' => 'test-cup', 'name' => 'Cup', 'price' => 10, 'qty' => 5]);
        $this->inStock('test-cup');
        Product::addOption('test-cup', 'Text', price: 5, maxLength: 20);
        Product::addOption('test-cup', 'Paper', values: ['Simple' => 0, 'Gift' => 3], required: true);
        self::assertSame(['Text', 'Paper'], Product::customOptions('test-cup')->map->getTitle()->all());

        $cart = Cart::create()->add('test-cup', 1, ['Text' => 'Anna', 'Paper' => 'gift']);
        self::assertSame(18.0, $cart->subtotal());

        Product::removeOption('test-cup', 'Paper');
        self::assertSame(['Text'], Product::customOptions('test-cup')->map->getTitle()->all());
        self::assertSame(10.0, Cart::create()->add('test-cup')->subtotal());
    }

    public function testRequiredCustomOption(): void
    {
        Product::create(['sku' => 'test-cup', 'name' => 'Cup', 'price' => 10, 'qty' => 5]);
        $this->inStock('test-cup');
        Product::addOption('test-cup', 'Paper', values: ['Simple' => 0], required: true);
        $this->expectException(LocalizedException::class);
        Cart::create()->add('test-cup');
    }

    public function testSetNeedsProductsThatExist(): void
    {
        $this->expectException(NoSuchEntityException::class);
        Product::createGrouped(['sku' => 'test-set', 'name' => 'Test set'], ['nothing' => 1]);
    }

    // ---------------------------------------------------------------- reports

    public function testReports(): void
    {
        $before = Report::sales()->keyBy('period')->get(Mage::now()->format('Y-m-d'));
        $order = $this->order(static fn (Cart $cart) => $cart->add(self::SIMPLE, 3));
        $today = Report::sales()->last();
        self::assertSame(Mage::now()->format('Y-m-d'), $today['period']);
        self::assertSame(($before['orders'] ?? 0) + 1, $today['orders']);
        self::assertEqualsWithDelta(($before['total'] ?? 0) + (float)$order->getBaseGrandTotal(), $today['total'], 0.001);
        self::assertGreaterThanOrEqual(3, Report::bestsellers(limit: 1000)->firstWhere('sku', self::SIMPLE)['qty']);
        self::assertSame(1, Report::customers(limit: 1000)->firstWhere('email', 'more@example.com')['orders']);
        Product::create(['sku' => 'test-last', 'name' => 'Last', 'price' => 10, 'qty' => 1]);
        self::assertSame(1.0, Report::lowStock(1, 5000)->get('test-last'));
        Cart::create()->add(self::SIMPLE)->email('more@example.com')->save();
        self::assertNull(Report::abandonedCarts(limit: 1000)->firstWhere('email', 'more@example.com'));
    }

    // ---------------------------------------------------------------- redirects

    public function testRedirect(): void
    {
        Redirect::create('/old-bag.html', 'new-bag.html');
        self::assertSame('new-bag.html', Redirect::find('old-bag.html'));
        Redirect::create('old-bag.html', 'https://example.com/bag', 302);
        self::assertSame('https://example.com/bag', Redirect::find('old-bag.html'));
        $stores = count(Mage::stores());
        self::assertSame($stores, Redirect::query()->where('request_path', 'old-bag.html')->count());
        self::assertSame(302, (int)Redirect::query()->where('request_path', 'old-bag.html')->first()->getRedirectType());
        Redirect::delete('old-bag.html');
        self::assertNull(Redirect::find('old-bag.html'));
    }

    public function testRedirectDoesNotTakeTheAddressOfAProduct(): void
    {
        $path = Mage::table('url_rewrite')->where('entity_type', 'product')->where('store_id', Mage::store()->getId() ?: 1)
            ->value('request_path');
        self::assertNull(Redirect::find($path));
        Redirect::delete($path);
        self::assertTrue(Mage::table('url_rewrite')->where('request_path', $path)->exists());
        $this->expectException(LocalizedException::class);
        Redirect::create($path, 'other.html');
    }

    // ---------------------------------------------------------------- people

    public function testCustomerGroup(): void
    {
        $group = Group::create('Test wholesale');
        self::assertSame('Test wholesale', Group::find((int)$group->getId())->getCode());
        Customer::create(['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'more@example.com']);
        Group::add('Test wholesale', 'more@example.com');
        self::assertEquals($group->getId(), Mage::customer('more@example.com')->getGroupId());
        self::assertSame('NOT LOGGED IN', Group::find(0)->getCode());
        Group::delete('Test wholesale');
        self::assertNull(Group::find('Test wholesale'));
        self::assertNotEquals($group->getId(), Mage::table('customer_entity')
            ->where('email', 'more@example.com')->value('group_id'));
    }

    public function testAdmin(): void
    {
        $user = Admin::create('testanna', 'testanna@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        self::assertSame('Administrators', Admin::roles()->get($user->getRole()->getId()));
        self::assertTrue($this->canLogIn('Strong-pass-1'));
        Admin::setPassword('testanna', 'Strong-pass-2');
        self::assertFalse($this->canLogIn('Strong-pass-1'));
        self::assertTrue($this->canLogIn('Strong-pass-2'));
        Admin::disable('testanna');
        self::assertFalse($this->canLogIn('Strong-pass-2'));
        Admin::enable('testanna');
        self::assertTrue($this->canLogIn('Strong-pass-2'));
        try {
            Admin::setPassword('testanna', 'Strong-pass-2');
            self::fail('An old password was taken again');
        } catch (LocalizedException $e) {
            self::assertTrue($this->canLogIn('Strong-pass-2'));
        }
        Admin::delete('testanna');
        self::assertNull(Admin::find('testanna'));
    }

    public function testAdminNeedsARoleThatExists(): void
    {
        $this->expectException(NoSuchEntityException::class);
        Admin::create('testanna', 'testanna@example.com', 'Strong-pass-1', 'Anna', 'Bond', 'Nobody');
    }

    // ---------------------------------------------------------------- the shop as a program

    public function testMaintenance(): void
    {
        self::assertFalse(Mage::maintenance());
        try {
            self::assertTrue(Mage::maintenance(true));
        } finally {
            self::assertFalse(Mage::maintenance(false));
        }
    }

    public function testCronAndModules(): void
    {
        $job = Mage::cronJobs()->get('sales_clean_quotes');
        self::assertSame('default', $job['group']);
        self::assertNotEmpty($job['schedule']);
        Mage::runCron('sales_clean_quotes');
        self::assertTrue(Mage::hasModule('Magento_Catalog'));
        self::assertFalse(Mage::hasModule('Magento_Nothing'));
        self::assertContains('Magento_Sales', Mage::modules());
        $this->expectException(\InvalidArgumentException::class);
        Mage::runCron('nothing');
    }

    /**
     * Magento updates the stock index after the commit, and a test has none
     */
    private function inStock(string $sku): void
    {
        Mage::reindex('cataloginventory_stock', [(int)Mage::product($sku)->getId()]);
        Mage::get(\Magento\CatalogInventory\Model\StockRegistryStorage::class)->clean();
        Mage::get(\Magento\Catalog\Api\ProductRepositoryInterface::class)->cleanCache();
    }

    private function canLogIn(string $password): bool
    {
        try {
            return (bool)Mage::create(\Magento\User\Model\User::class)->authenticate('testanna', $password);
        } catch (LocalizedException $e) {
            return false;
        }
    }

    private function order(callable $fill): \Magento\Sales\Model\Order
    {
        return $fill(Cart::create())->email('more@example.com')->address(self::ADDRESS)
            ->shipping('flatrate_flatrate')->payment('checkmo')->order();
    }
}
