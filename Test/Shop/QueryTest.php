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

    public function testAny(): void
    {
        $orders = Mage::orders();
        $pending = $orders->countBy('status')['pending'];
        self::assertSame(Mage::orders()->count(), $orders->countBy('status')->sum());
        self::assertSame(
            $pending + Mage::orders()->where('status', '!=', 'pending')->where('grand_total', '>', 30)->count(),
            Mage::orders()->whereAny(['status' => 'pending'], ['grand_total', '>', 30])->count()
        );
        $query = Mage::products()->whereAny(['sku', '24-MB01'], ['name', 'like', 'Chaz Kangeroo Hoodie'], ['sku', 'in', []]);
        self::assertEqualsCanonicalizing(['24-MB01', 'MH01'], $query->pluck('sku')->all());
        self::assertSame(1, $query->where('type_id', 'simple')->count(), 'the next condition is still AND');
        // a product without the attribute is found by the other condition
        self::assertSame(1, Mage::products()->whereAny(['special_price', '>', 100000], ['sku', '24-MB01'])->count());
        self::assertSame(0, Mage::products()->whereAny(['sku', 'in', []])->count());
        self::assertSame(Mage::products()->count(), Mage::products()->whereAny(['sku', 'not in', []], ['sku', 'x'])->count());
        self::assertSame(Mage::products()->count(), Mage::products()->where('sku', 'not in', [])->count());
    }

    public function testOneResult(): void
    {
        self::assertSame('MH01', Mage::products()->where('sku', 'MH01')->sole()->getSku());
        self::assertSame('MH01', Mage::products()->firstWhere('sku', 'MH01')->getSku());
        self::assertSame('Chaz Kangeroo Hoodie', Mage::products()->where('sku', 'MH01')->value('name'));
        self::assertNull(Mage::products()->where('sku', 'nothing')->value('name'));
        self::assertTrue(Mage::products()->where('sku', 'nothing')->doesntExist());
        $this->expectException(\LogicException::class);
        Mage::products()->sole();
    }

    public function testPages(): void
    {
        $all = Mage::orders()->oldest('entity_id')->ids()->all();
        $page = Mage::orders()->oldest('entity_id')->paginate(25, 3);
        self::assertSame([count($all), 3, 3], [$page->total, $page->last, $page->current]);
        self::assertSame(array_slice($all, 50, 25), $page->items->map(static fn ($order) => $order->getData('entity_id'))->all());
        self::assertFalse($page->hasMore());
        self::assertCount(0, Mage::orders()->paginate(25, 9));
        self::assertTrue(Mage::orders()->paginate(25)->hasMore());
    }

    public function testDaysOfTheShop(): void
    {
        $id = (int)Mage::orders()->first()->getId();
        $noon = Mage::now()->subDays(400)->startOfDay();
        $set = static fn ($time) => Mage::table('sales_order')->where('entity_id', $id)
            ->update(['created_at' => $time->copy()->utc()->format('Y-m-d H:i:s')]);
        $found = static fn (...$days) => Mage::orders()->whereDate('created_at', ...$days)->where('entity_id', $id)->exists();
        foreach ([$noon, $noon->copy()->endOfDay()] as $time) {
            $set($time);
            self::assertTrue($found($noon->format('Y-m-d')));
            self::assertTrue($found($noon));
            self::assertFalse($found($noon->copy()->addDay()->format('Y-m-d')));
            self::assertFalse($found($noon->copy()->subDay()->format('Y-m-d')));
            self::assertTrue($found($noon->copy()->subDays(5)->format('Y-m-d'), $noon->format('Y-m-d')));
        }
    }

    public function testUpdateAndDeleteWhatIsFound(): void
    {
        $ids = Mage::orders()->oldest('entity_id')->limit(3)->ids();
        $query = Mage::orders()->whereIn('entity_id', $ids);
        self::assertSame(3, $query->update(['customer_note' => 'mage']));
        self::assertSame(3, Mage::orders()->where('customer_note', 'mage')->count());
        self::assertSame(2, Mage::orders()->where('customer_note', 'mage')->oldest('entity_id')->limit(2)->delete());
        self::assertSame([$ids->last()], Mage::orders()->where('customer_note', 'mage')->ids()->all());
    }

    public function testRandomOrderAndUnless(): void
    {
        self::assertCount(5, Mage::products()->inRandomOrder()->limit(5)->get());
        self::assertSame(1, Mage::products()->unless(false, static fn ($query) => $query->where('sku', 'MH01'))->count());
    }
}
