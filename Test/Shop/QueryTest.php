<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Illuminate\Support\Collection;
use Mage;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\NoSuchEntityException;

class QueryTest extends ShopTestCase
{
    public function testFindsBySkuAndById(): void
    {
        $product = Mage::product(self::SIMPLE);
        self::assertInstanceOf(Product::class, $product);
        self::assertSame(self::SIMPLE, $product->getSku());
        self::assertSame(self::SIMPLE, Mage::product((int)$product->getId())->getSku());
        self::assertNull(Mage::product('no-such-product'));
        self::assertNull(Mage::product(99999999));
    }

    public function testConditions(): void
    {
        $cheap = Mage::products()->where('type_id', 'simple')->where('price', '<', 10);
        self::assertGreaterThan(0, $cheap->count());
        foreach ($cheap->get() as $product) {
            self::assertLessThan(10, (float)$product->getPrice());
        }
        self::assertSame(
            Mage::table('catalog_product_entity')->where('type_id', 'configurable')->count(),
            Mage::products()->where(['type_id' => 'configurable'])->count()
        );
        self::assertSame(2, Mage::products()->whereIn('sku', [self::SIMPLE, self::CONFIGURABLE])->count());
        self::assertSame(0, Mage::products()->whereIn('sku', [])->count());
        self::assertSame(Mage::products()->count(), Mage::products()->whereNotIn('sku', [])->count());
        self::assertSame(Mage::products()->count() - 1, Mage::products()->whereNotIn('sku', [self::SIMPLE])->count());
        self::assertSame(1, Mage::products()->whereNot('type_id', 'simple')->where('sku', self::CONFIGURABLE)->count());
    }

    public function testEveryOrderIsInOneOfTheHalves(): void
    {
        $all = Mage::orders()->count();
        self::assertGreaterThan(0, $all);
        self::assertSame($all, Mage::orders()->whereNull('customer_id')->count()
            + Mage::orders()->whereNotNull('customer_id')->count());
        self::assertSame($all, Mage::orders()->where('customer_id', null)->count()
            + Mage::orders()->where('customer_id', '!=', null)->count());
        $middle = (float)Mage::orders()->avg('grand_total');
        self::assertSame($all, Mage::orders()->where('grand_total', '<=', $middle)->count()
            + Mage::orders()->where('grand_total', '>', $middle)->count());
        self::assertSame($all, Mage::orders()->whereBetween('grand_total', [
            Mage::orders()->min('grand_total'), Mage::orders()->max('grand_total'),
        ])->count());
    }

    public function testNumbersAreTheSameAsInTheTable(): void
    {
        foreach (['sum', 'avg', 'min', 'max'] as $function) {
            self::assertEqualsWithDelta(
                (float)Mage::table('sales_order')->$function('grand_total'),
                (float)Mage::orders()->$function('grand_total'),
                0.001,
                $function
            );
        }
        // an attribute that is not a column of the main table
        self::assertGreaterThan(0, (float)Mage::products()->where('type_id', 'simple')->max('price'));
        self::assertNull(Mage::orders()->where('increment_id', 'none')->max('grand_total'));
        self::assertEquals(0, Mage::orders()->where('increment_id', 'none')->sum('grand_total'));
    }

    public function testOrderAndLimit(): void
    {
        $ids = Mage::table('sales_order')->orderByDesc('entity_id')->limit(6)->pluck('entity_id')
            ->map(static fn ($id) => (int)$id)->all();
        $get = static fn ($query) => $query->get()->map(static fn ($order) => (int)$order->getId())->all();
        self::assertSame(array_slice($ids, 0, 3), $get(Mage::orders()->orderByDesc('entity_id')->limit(3)));
        self::assertSame(array_slice($ids, 2, 3), $get(Mage::orders()->orderByDesc('entity_id')->offset(2)->limit(3)));
        self::assertSame(array_slice($ids, 3, 3), $get(Mage::orders()->orderByDesc('entity_id')->forPage(2, 3)));
        self::assertSame($ids[0], (int)Mage::orders()->orderBy('entity_id', 'desc')->first()->getId());
    }

    public function testCountDoesNotDependOnTheLimitAndChangesNothing(): void
    {
        $query = Mage::orders()->limit(2);
        $query->count();
        self::assertCount(2, $query->get());
        self::assertCount(2, $query->get(), 'the second time too');
    }

    public function testPluck(): void
    {
        $names = Mage::products()->whereIn('sku', [self::SIMPLE, self::CONFIGURABLE])->pluck('name', 'sku');
        self::assertInstanceOf(Collection::class, $names);
        self::assertSame('Joust Duffle Bag', $names[self::SIMPLE]);
        self::assertSame('Chaz Kangeroo Hoodie', $names[self::CONFIGURABLE]);
        self::assertContains((int)Mage::product(self::SIMPLE)->getId(), array_map(
            'intval',
            Mage::products()->where('sku', self::SIMPLE)->ids()->all()
        ));
    }

    public function testExists(): void
    {
        self::assertTrue(Mage::products()->where('sku', self::SIMPLE)->exists());
        self::assertFalse(Mage::products()->where('sku', 'no-such-product')->exists());
        self::assertNull(Mage::products()->where('sku', 'no-such-product')->first());
        $this->expectException(NoSuchEntityException::class);
        Mage::products()->where('sku', 'no-such-product')->firstOrFail();
    }

    public function testReadsBigListsInParts(): void
    {
        $all = Mage::orders()->count();
        $seen = [];
        foreach (Mage::orders()->lazy(7) as $order) {
            $seen[] = $order->getId();
        }
        self::assertCount($all, array_unique($seen));
        $parts = 0;
        Mage::orders()->chunk(7, static function ($orders) use (&$parts) {
            self::assertLessThanOrEqual(7, $orders->count());
            return ++$parts < 2;
        });
        self::assertSame(2, $parts, 'false stops the reading');
    }

    public function testWhen(): void
    {
        $limit = static fn ($query) => $query->where('sku', self::SIMPLE);
        self::assertSame(1, Mage::products()->when(true, $limit)->count());
        self::assertSame(Mage::products()->count(), Mage::products()->when(false, $limit)->count());
    }

    public function testMethodsOfTheCollectionWork(): void
    {
        self::assertSame(1, Mage::products()->addAttributeToFilter('sku', self::SIMPLE)->get()->count());
        self::assertStringContainsStringIgnoringCase('select', Mage::products()->toSql());
        $this->expectException(\BadMethodCallException::class);
        Mage::products()->noSuchMethod();
    }

    public function testWrongOperator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Mage::products()->where('price', 'about', 5);
    }

    public function testValuesNeverBecomeSql(): void
    {
        self::assertSame(0, Mage::orders()->where('increment_id', "' OR '1'='1")->count());
        self::assertSame(0, Mage::products()->where('name', "' OR '1'='1")->count());
        self::assertSame(0, Mage::table('sales_order')->where('increment_id', "' OR '1'='1")->count());
    }

    public function testCategoriesAndAnyCollection(): void
    {
        $category = Mage::categories()->where('name', 'Women')->first();
        self::assertSame('Women', $category->getName());
        self::assertSame('Women', Mage::category((int)$category->getId())->getName());
        self::assertTrue(Mage::query(\Magento\Cms\Model\ResourceModel\Page\Collection::class)
            ->where('identifier', 'home')->exists());
    }
}
