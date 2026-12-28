<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\PriceRule\PriceRule;
use PHPUnit\Framework\TestCase;

/**
 * Magento counts the prices after the commit, so this test really saves and cleans up after itself
 */
class PriceRuleTest extends TestCase
{
    private const NAME = 'Test sale of mage2';
    private const SKU = '24-MB01';
    private const OTHER = '24-MB04';

    protected function setUp(): void
    {
        $this->tearDown();
    }

    protected function tearDown(): void
    {
        if (PriceRule::find(self::NAME)) {
            PriceRule::delete(self::NAME);
            PriceRule::apply();
        }
    }

    public function testPriceIsLowerAndComesBack(): void
    {
        [$price, $other] = [$this->price(self::SKU), $this->price(self::OTHER)];
        PriceRule::create(self::NAME, percent: 20, skus: [self::SKU]);
        PriceRule::apply();
        self::assertEqualsWithDelta($price * 0.8, $this->price(self::SKU), 0.001);
        self::assertSame($other, $this->price(self::OTHER));

        PriceRule::disable(self::NAME);
        PriceRule::apply();
        self::assertSame($price, $this->price(self::SKU));

        PriceRule::enable(self::NAME);
        PriceRule::delete(self::NAME);
        self::assertNull(PriceRule::find(self::NAME));
        PriceRule::apply();
        self::assertSame($price, $this->price(self::SKU));
    }

    public function testRuleOfACategory(): void
    {
        $category = (int)Mage::table('catalog_category_product')->where('product_id', Mage::product(self::SKU)->getId())
            ->value('category_id');
        $rule = PriceRule::create(self::NAME, price: 1, categories: [$category]);
        $ids = array_keys(array_filter($rule->getMatchingProductIds(), 'array_filter'));
        self::assertContains((int)Mage::product(self::SKU)->getId(), $ids);
        self::assertLessThan(Mage::table('catalog_product_entity')->count(), count($ids));
    }

    public function testRuleNeedsOneDiscount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PriceRule::create(self::NAME, percent: 20, amount: 5);
    }

    private function price(string $sku): float
    {
        return (float)Mage::table('catalog_product_index_price')->where('entity_id', Mage::product($sku)->getId())
            ->where('customer_group_id', 0)->value('final_price');
    }
}
