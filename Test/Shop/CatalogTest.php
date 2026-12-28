<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Attribute\Attribute;
use Mage\Category\Category;
use Mage\Product\Product;
use Mage\Review\Review;

class CatalogTest extends ShopTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        Mage::get(\Magento\Eav\Model\Config::class)->clear();
        \Mage\Support\Shop::forget(\Magento\Catalog\Api\CategoryRepositoryInterface::class);
    }

    /**
     * Magento does it after a transaction is over, and the ones of the tests are always taken back
     */
    private static function index(string ...$skus): void
    {
        Mage::reindex(['cataloginventory_stock', 'catalog_product_price'], Product::toIds($skus));
        Mage::get(\Magento\Catalog\Api\ProductRepositoryInterface::class)->cleanCache();
    }

    public function testCategory(): void
    {
        $parent = Category::create(['name' => 'Mage kitchen']);
        $child = Category::create(['name' => 'Mage cups', 'parent_id' => $parent->getId(), 'description' => 'All cups']);
        $other = Category::create(['name' => 'Mage plates', 'parent_id' => $parent->getId()]);
        self::assertSame('All cups', Mage::category((int)$child->getId())->getDescription());
        self::assertSame($parent->getPath() . '/' . $child->getId(), $child->getPath());
        self::assertSame((int)Mage::store()->getRootCategoryId(), (int)$parent->getParentId());

        self::assertSame('Cups', Category::update((int)$child->getId(), ['name' => 'Cups'])->getName());
        self::assertSame('Cups', Mage::categories()->where('entity_id', $child->getId())->value('name'));

        $tree = array_column(Category::tree(), null, 'name')['Mage kitchen'];
        self::assertSame(['Cups', 'Mage plates'], array_column($tree['children'], 'name'));
        self::assertSame([], $tree['children'][0]['children']);

        $moved = Category::move((int)$other->getId(), (int)$child->getId());
        self::assertSame($child->getPath() . '/' . $other->getId(), $moved->getPath());

        Category::delete((int)$parent->getId());
        self::assertNull(Mage::category((int)$child->getId()));
        self::assertNull(Mage::category((int)$other->getId()));
    }

    public function testProductsOfACategory(): void
    {
        $id = (int)Category::create(['name' => 'Mage bags'])->getId();
        $simple = (int)Mage::product(self::SIMPLE)->getId();
        Category::addProducts($id, [self::SIMPLE, (int)Mage::product('24-MB04')->getId()]);
        Category::addProducts($id, 'MH01');
        self::assertSame(3, Category::products($id)->count());
        Category::removeProducts($id, 'MH01');
        self::assertEqualsCanonicalizing([self::SIMPLE, '24-MB04'], Category::products($id)->pluck('sku')->all());
        self::assertGreaterThan(1, count(Mage::product($simple)->getCategoryIds()), 'the other categories stay');

        Product::setCategories(self::SIMPLE, [$id]);
        self::assertEquals([$id], Mage::product(self::SIMPLE)->getCategoryIds());
    }

    public function testImages(): void
    {
        Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 5]);
        $file = sys_get_temp_dir() . '/mage-cup-' . bin2hex(random_bytes(4)) . '.png';
        imagepng(imagecreatetruecolor(20, 20), $file);
        Product::addImage('mage-cup', $file, label: 'Front');
        Product::addImage('mage-cup', $file, []);
        self::assertFileExists($file, 'the file stays');
        $product = Mage::product('mage-cup');
        $folder = Mage::files('media')->path('catalog/product');
        $saved = array_map(static fn ($i) => $folder . $i['file'], $product->getMediaGallery('images'));
        try {
            self::assertCount(2, Product::images('mage-cup'));
            self::assertStringContainsString('/media/catalog/product/m/a/mage-cup', Product::images('mage-cup')->first());
            self::assertStringStartsWith('/m/a/mage-cup', $product->getImage());
            self::assertSame($product->getImage(), $product->getThumbnail());
            self::assertSame('Front', array_values($product->getMediaGallery('images'))[0]['label']);
            foreach ($saved as $path) {
                self::assertFileExists($path);
            }
            Product::removeImages('mage-cup');
            self::assertCount(0, Product::images('mage-cup'));
        } finally {
            foreach ([$file, ...$saved] as $path) {
                is_file($path) && unlink($path);
            }
        }
        $this->expectExceptionMessage('is not an image');
        Product::addImage('mage-cup', __FILE__);
    }

    public function testPrices(): void
    {
        Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 10, 'qty' => 100]);
        Product::specialPrice('mage-cup', 8);
        self::assertSame(8.0, (float)Mage::product('mage-cup')->getFinalPrice());
        Product::specialPrice('mage-cup', 8, '2020-01-01', '2020-01-31');
        self::assertSame(10.0, (float)Mage::product('mage-cup')->getFinalPrice(), 'the days are over');
        Product::specialPrice('mage-cup', 8);
        Product::specialPrice('mage-cup', null);
        self::assertSame(10.0, (float)Mage::product('mage-cup')->getFinalPrice());

        Product::tierPrices('mage-cup', [10 => 7, 50 => 5.5]);
        self::assertSame(10.0, (float)Mage::product('mage-cup')->getFinalPrice(9));
        self::assertSame(7.0, (float)Mage::product('mage-cup')->getFinalPrice(10));
        self::assertSame(5.5, (float)Mage::product('mage-cup')->getFinalPrice(60));
        Product::tierPrices('mage-cup', [5 => 1], group: 1);
        self::assertSame(7.0, (float)Mage::product('mage-cup')->getFinalPrice(10), 'the prices of the others stay');
        Product::tierPrices('mage-cup', []);
        self::assertSame(10.0, (float)Mage::product('mage-cup')->getFinalPrice(10));
    }

    public function testLinkedProducts(): void
    {
        Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 5]);
        Product::link('mage-cup', ['MH01', self::SIMPLE]);
        Product::link('mage-cup', ['24-MB04'], 'upsell');
        self::assertSame(['MH01', self::SIMPLE], Product::linked('mage-cup')->all());
        self::assertSame(['24-MB04'], Product::linked('mage-cup', 'upsell')->all());
        Product::link('mage-cup', []);
        self::assertSame([], Product::linked('mage-cup')->all());
        self::assertSame(['24-MB04'], Product::linked('mage-cup', 'upsell')->all());
        $this->expectExceptionMessage('no product with the SKU nothing');
        Product::link('mage-cup', ['nothing']);
    }

    public function testAttributeAndConfigurableProduct(): void
    {
        $attribute = Attribute::create('mage_material', 'select', 'Material', ['Wood', 'Steel']);
        self::assertSame('Material', $attribute->getStoreLabel());
        self::assertSame(['Wood', 'Steel'], Attribute::options('mage_material')->values()->all());
        $wood = Attribute::optionId('mage_material', 'wood');
        self::assertSame($wood, Attribute::addOption('mage_material', 'Wood'), 'not added twice');
        $glass = Attribute::addOption('mage_material', 'Glass');
        self::assertSame('Glass', Attribute::options('mage_material')[$glass]);

        Product::create(['sku' => 'mage-cup-w', 'name' => 'Cup W', 'price' => 5, 'qty' => 9, 'mage_material' => $wood]);
        Product::create(['sku' => 'mage-cup-g', 'name' => 'Cup G', 'price' => 6, 'qty' => 9, 'mage_material' => $glass]);
        $cup = Product::createConfigurable(['sku' => 'mage-cups', 'name' => 'Cups'], ['mage_material'], ['mage-cup-w', 'mage-cup-g']);
        self::index('mage-cup-w', 'mage-cup-g', 'mage-cups');
        self::assertSame('configurable', $cup->getTypeId());
        self::assertEqualsCanonicalizing(['Wood', 'Glass'], Product::options('mage-cups')['mage_material']);
        self::assertEqualsCanonicalizing(
            ['mage-cup-w', 'mage-cup-g'],
            Product::children('mage-cups')->map(static fn ($child) => $child->getSku())->all()
        );
        $cart = \Mage\Cart\Cart::create()->add('mage-cups', 2, ['mage_material' => 'Glass']);
        self::assertTrue($cart->has('mage-cup-g'));
        self::assertSame(12.0, $cart->subtotal());

        Attribute::delete('mage_material');
        self::assertNull(Attribute::find('mage_material'));
    }

    public function testAttributeTypes(): void
    {
        foreach (['text' => 'Oak', 'textarea' => 'Long', 'boolean' => '1', 'price' => 5.5, 'date' => '2026-12-28'] as $input => $value) {
            Attribute::create('mage_' . $input, $input);
            $data['mage_' . $input] = $value;
        }
        Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 5] + $data);
        $product = Mage::product('mage-cup');
        self::assertSame(['Oak', 'Long', 1, 5.5, '2026-12-28'], [
            $product->getData('mage_text'), $product->getData('mage_textarea'), (int)$product->getData('mage_boolean'),
            (float)$product->getData('mage_price'), substr($product->getData('mage_date'), 0, 10),
        ]);
    }

    public function testAttributeOfMagentoIsNotDeleted(): void
    {
        $this->expectExceptionMessage('Magento needs');
        Attribute::delete('name');
    }

    public function testReview(): void
    {
        Product::create(['sku' => 'mage-cup', 'name' => 'Cup', 'price' => 5]);
        $data = ['nickname' => 'Anna', 'title' => 'Good', 'detail' => 'I like it', 'stars' => 4];
        $review = Review::create('mage-cup', $data);
        self::assertSame(0, Review::of('mage-cup')->count(), 'it waits');
        Review::approve((int)$review->getId());
        self::assertSame('I like it', Review::of('mage-cup')->get()->sole()->getDetail());
        $product = Mage::product('mage-cup');
        Mage::get(\Magento\Review\Model\ReviewFactory::class)->create()->getEntitySummary($product, Mage::store()->getId());
        self::assertSame(80, (int)$product->getRatingSummary()->getRatingSummary());
        Review::reject((int)$review->getId());
        self::assertSame(0, Review::of('mage-cup')->count());
        Review::create('mage-cup', $data, approved: true);
        self::assertSame(1, Review::of('mage-cup')->count());
        Review::delete((int)$review->getId());
        $this->expectException(\InvalidArgumentException::class);
        Review::create('mage-cup', ['stars' => 6] + $data);
    }

    public function testProductQuery(): void
    {
        self::assertSame(self::SIMPLE, Mage::products()->search('duffle joust')->sole()->getSku());
        self::assertSame(0, Mage::products()->search('100%')->count());
        $forSale = Mage::products()->forSale();
        self::assertGreaterThan(0, $forSale->count());
        self::assertSame($forSale->count(), $forSale->get()->count());
        self::assertFalse($forSale->pluck('sku')->contains('MH01-M-Black'), 'a part of another product');
        $before = $forSale->count();
        Product::setStock(self::SIMPLE, 0);
        self::index(self::SIMPLE);
        self::assertSame($before - 1, Mage::products()->forSale()->count());

        $query = Mage::products()->whereIn('sku', [self::SIMPLE, '24-MB04']);
        self::assertSame(2, $query->update(['price' => 77]));
        self::assertSame([77.0, 77.0], $query->pluck('price')->map(static fn ($p) => (float)$p)->all());
    }
}
