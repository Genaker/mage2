<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Customer\Customer;
use Mage\Product\Product;

class ShopTest extends ShopTestCase
{
    public function testProductFromCreateToDelete(): void
    {
        $product = Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 5, 'qty' => 7]);
        self::assertGreaterThan(0, $product->getId());
        self::assertSame(7.0, Product::stock('mage-cup'));
        self::assertSame(5.0, (float)Mage::product('mage-cup')->getPrice());
        Product::update('mage-cup', ['name' => 'Big cup', 'price' => 6]);
        self::assertSame('Big cup', Mage::product('mage-cup')->getName());
        Product::setStock('mage-cup', 0);
        self::assertSame(0.0, Product::stock('mage-cup'));
        self::assertCount(1, Mage::products()->where('sku', 'mage-cup')->get(), 'also when it is not in stock');
        Product::delete('mage-cup');
        self::assertNull(Mage::product('mage-cup'));
    }

    public function testCustomer(): void
    {
        $customer = Customer::create(['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'mage-anna@example.com'], 'Strong-pass-1');
        self::assertSame((int)$customer->getId(), (int)Mage::customer('mage-anna@example.com')->getId());
        self::assertSame('Anna', Mage::customer((int)$customer->getId())->getFirstname());
        self::assertNull(Mage::customer('nobody@example.com'));
    }

    public function testOrder(): void
    {
        $order = Mage::orders()->first();
        self::assertSame((int)$order->getId(), (int)Mage::order($order->getIncrementId())->getId());
        self::assertSame((int)$order->getId(), (int)Mage::order((int)$order->getId())->getId());
        self::assertNull(Mage::order('no-such-order'));
    }

    public function testConfig(): void
    {
        self::assertSame('en_US', Mage::config('general/locale/code'));
        self::assertNull(Mage::config('mage/test/nothing'));
        self::assertSame('x', Mage::config('mage/test/nothing', 'x'));
        Mage::setConfig('mage/test/value', '5');
        self::assertSame('5', Mage::config('mage/test/value'), 'the new value is there at once');
        self::assertSame('5', Mage::getConfigValue('mage/test/value'));
    }

    public function testCache(): void
    {
        $key = 'mage_test_' . bin2hex(random_bytes(4));
        $calls = 0;
        $read = static function () use ($key, &$calls) {
            return Mage::cache()->remember($key, 60, static function () use (&$calls) {
                $calls++;
                return ['a' => 1, 'b' => null, 'c' => 1.0];
            }, ['mage_test']);
        };
        self::assertSame(['a' => 1, 'b' => null, 'c' => 1.0], $read());
        self::assertSame(['a' => 1, 'b' => null, 'c' => 1.0], $read());
        self::assertSame(1, $calls);
        Mage::cache()->flush('mage_test');
        self::assertFalse(Mage::cache()->has($key), 'the tag works');

        foreach ([null, false, 0, ''] as $value) {
            Mage::cache()->put($key, $value, 60);
            self::assertSame($value, Mage::cache($key, 'default'));
        }
        self::assertSame('', Mage::cache()->pull($key));
        self::assertSame('default', Mage::cache($key, 'default'));
        Mage::cache()->put($key, 'short', 1);
        sleep(2);
        self::assertNull(Mage::cache($key), 'the time works');
        $this->expectException(\InvalidArgumentException::class);
        Mage::cache()->put($key, new \stdClass());
    }

    public function testRequestStoreAndUrl(): void
    {
        Mage::request()->setParam('mage_test', '7');
        self::assertSame('7', Mage::request('mage_test'));
        self::assertSame('no', Mage::request('mage_nothing', 'no'));
        self::assertSame('default', Mage::store()->getCode());
        self::assertStringContainsString('/customer/account', Mage::url('customer/account'));
        self::assertStringContainsString('media/', Mage::getMediaURL());
    }

    public function testObjects(): void
    {
        $class = \Magento\Framework\DataObject::class;
        self::assertSame(Mage::get(\Psr\Log\LoggerInterface::class), Mage::get('\\' . \Psr\Log\LoggerInterface::class));
        self::assertNotSame(Mage::make($class), Mage::make($class));
        self::assertSame(5, Mage::make($class, ['data' => ['a' => 5]])->getData('a'));
    }

    public function testLog(): void
    {
        $name = 'mage-test-' . bin2hex(random_bytes(4)) . '.log';
        $file = BP . '/var/log/' . $name;
        try {
            Mage::log('first', '../../' . $name);
            Mage::log(['a' => 1], $name);
            Mage::log(Mage::product(self::SIMPLE), $name);
            Mage::logger($name)->error('bad', ['order' => 5]);
            $text = file_get_contents($file);
            self::assertStringContainsString('first', $text, 'the file never leaves var/log');
            self::assertStringContainsString('[a] => 1', $text);
            self::assertStringContainsString('Joust Duffle Bag', $text);
            self::assertStringContainsString('ERROR: bad {"order":5}', $text);
            self::assertLessThan(20000, strlen($text));
        } finally {
            is_file($file) && unlink($file);
        }
    }

    public function testTrace(): void
    {
        self::assertStringContainsString('ShopTest', implode("\n", Mage::trace()));
    }

    /**
     * A file of three lines somewhere in the shop
     */
    public function testScriptOfYourOwn(): void
    {
        self::assertSame('Joust Duffle Bag|orders', $this->script('require "vendor/autoload.php"; Mage::boot();'
            . 'echo Mage::product("24-MB01")->getName(), "|", Mage::orders()->count() > 0 ? "orders" : "";'));
    }

    public function testNothingIsLoadedBeforeItIsUsed(): void
    {
        self::assertSame('0', $this->script('require "vendor/autoload.php"; echo (int)class_exists("Mage", false);'));
    }

    /**
     * In a process of its own, because it needs a session
     */
    public function testCartOfTheVisitor(): void
    {
        $address = var_export(self::ADDRESS, true);
        self::assertSame('2|1|same cart|order|new cart', $this->script(<<<PHP
            ob_start();
            require "vendor/autoload.php"; Mage::boot(); Mage::getConnection()->beginTransaction();
            \$out = [Mage::cart()->add("24-MB01", 2)->count(), Mage::cart()->update("24-MB01", 1)->count()];
            \$id = Mage::cart()->id();
            \$out[] = Mage::cart(\$id)->id() === \$id ? "same cart" : "another cart";
            \$order = Mage::cart()->email("anna@example.com")->address($address)
                ->shipping("flatrate_flatrate")->payment("checkmo")->order();
            \$last = Mage::get(\Magento\Checkout\Model\Session::class)->getLastRealOrderId();
            \$out[] = \$last === \$order->getIncrementId() ? "order" : "no order";
            \$out[] = Mage::cart()->isEmpty() && Mage::cart()->id() !== \$id ? "new cart" : "old cart";
            Mage::getConnection()->rollBack(); ob_end_clean(); echo implode("|", \$out);
            PHP));
    }

    public function testTinker(): void
    {
        if (!class_exists(\Psy\Shell::class)) {
            self::markTestSkipped('composer require --dev psy/psysh');
        }
        $text = $this->command([PHP_BINARY, '-d', 'memory_limit=1G', 'bin/magento', 'tinker', '--execute', 'Mage::product("24-MB01")->getName()']);
        self::assertStringContainsString('Joust Duffle Bag', $text);
    }

    private function script(string $code): string
    {
        return $this->command([PHP_BINARY, '-d', 'memory_limit=1G', '-r', $code]);
    }

    private function command(array $command): string
    {
        exec('cd ' . escapeshellarg(BP) . ' && ' . implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output);
    }
}
