<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Laragento\Models\SalesOrder;
use Mage;

/** Mage::model(): the Eloquent models of Laragento */
class ModelTest extends ShopTestCase
{
    public function testEveryModelIsFoundByItsTable(): void
    {
        $files = glob(dirname((new \ReflectionClass(SalesOrder::class))->getFileName()) . '/*.php');
        self::assertGreaterThan(300, count($files));
        foreach ($files as $file) {
            $class = 'Laragento\\Models\\' . basename($file, '.php');
            self::assertInstanceOf($class, Mage::model((new $class())->getTable())->getModel());
        }
    }

    public function testShortNames(): void
    {
        foreach (['product' => 'catalog_product_entity', 'products' => 'catalog_product_entity', 'order' => 'sales_order',
            'order_item' => 'sales_order_item', 'customer' => 'customer_entity', 'cart' => 'quote'] as $name => $table) {
            self::assertSame($table, Mage::model($name)->getModel()->getTable());
        }
    }

    public function testAttributesAreThoseOfMagento(): void
    {
        $product = Mage::model('product')->forStore(1)->selectAttributes(['name', 'price'])
            ->whereAttribute('name', Mage::product(self::SIMPLE)->getName())->where('sku', self::SIMPLE)->firstOrFail();

        self::assertSame((float)Mage::product(self::SIMPLE)->getPrice(), $product->price);
    }

    public function testOrdersWithTheirItems(): void
    {
        $order = Mage::model('sales_order')->with('sales_order_items')->has('sales_order_items')->latest('entity_id')->first();
        $magento = Mage::order((int)$order->entity_id);

        self::assertSame($magento->getIncrementId(), $order->increment_id);
        self::assertEqualsCanonicalizing(
            array_map(static fn ($item) => $item->getSku(), array_values($magento->getAllItems())),
            $order->sales_order_items->pluck('sku')->all()
        );
    }

    public function testItIsInTheTransactionOfMagento(): void
    {
        self::assertSame(Mage::getConnection()->getConnection(), Mage::model('core_config_data')->getConnection()->getPdo());
        Mage::getConnection()->insert(
            'core_config_data',
            ['scope' => 'default', 'scope_id' => 0, 'path' => 'mage/test/laragento', 'value' => '1']
        );
        $row = Mage::model('core_config_data')->firstWhere('path', 'mage/test/laragento');
        self::assertSame('1', $row->value);
        $row->update(['value' => '2']);
        self::assertSame('2', Mage::table('core_config_data')->where('path', 'mage/test/laragento')->value('value'));
    }

    /**
     * @dataProvider unknownTables
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unknownTables')]
    public function testUnknownTable(string $table): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Mage::table()');
        Mage::model($table);
    }

    public static function unknownTables(): array
    {
        return [['no_such_table'], ['db'], ['SalesOrder'], ['sales_orders'], ['../DB'], ['']];
    }
}
