<?php
declare(strict_types=1);

namespace Mage\Product;

use Mage\Support\Query;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogInventory\Api\StockRegistryInterface;

/**
 * Query of products: Mage::products()->forSale()->whereCategory(5)->search('bag')->get()
 */
class ProductQuery extends Query
{
    /**
     * Products that are put into one of these categories
     */
    public function whereCategory(int|array $ids): static
    {
        $this->collection->addCategoriesFilter(['in' => array_map('intval', (array)$ids)]);

        return $this;
    }

    /**
     * Values of this store instead of the current one
     */
    public function store(int|string $store): static
    {
        $this->collection->setStoreId(\Mage::store($store)->getId());

        return $this;
    }

    public function enabled(): static
    {
        return $this->where('status', '=', Status::STATUS_ENABLED);
    }

    /**
     * What a visitor can find in the shop: switched on, not a hidden part of another product, and in stock
     */
    public function forSale(): static
    {
        return $this->enabled()->where('visibility', '!=', Visibility::VISIBILITY_NOT_VISIBLE)->inStock();
    }

    public function inStock(): static
    {
        $stock = \Mage::get(\Magento\CatalogInventory\Model\ResourceModel\Stock\Status::class);
        $stock->addStockDataToCollection($this->collection, true);

        return $this;
    }

    /**
     * Products with all the words in the name or the SKU. It is a simple search in the table;
     * the search of the shop with its relevance is another thing.
     */
    public function search(string $text): static
    {
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%' . addcslashes($word, '\\%_') . '%';
            $this->whereAny(['name', 'like', $like], ['sku', 'like', $like]);
        }

        return $this;
    }

    /**
     * Fast, without loading the products
     */
    public function update(array $values, int $storeId = 0): int
    {
        $ids = $this->ids()->map(static fn ($id) => (int)$id);
        foreach ($ids->chunk(1000) as $part) {
            Product::update($part->values()->all(), $values, $storeId);
        }

        return $ids->count();
    }
}
