<?php
declare(strict_types=1);

namespace Mage\Product;

use Mage\Support\Shop;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A text is always a SKU and an integer is always an ID, so a SKU of digits works too: Product::find('1001')
 */
class Product
{
    use Details;
    use Types;

    public static function query(): ProductQuery
    {
        $collection = \Mage::create(Collection::class);
        // otherwise the pages of the shop leave out the products that are not in stock, and only in get(), not in count()
        $collection->setFlag('has_stock_status_filter', true);

        return new ProductQuery($collection);
    }

    /**
     * Product::where('price', '>', 50)->get()
     */
    public static function where(string|array $field, mixed ...$condition): ProductQuery
    {
        return self::query()->where($field, ...$condition);
    }

    public static function find(int|string $id): ?ProductModel
    {
        try {
            return self::findOrFail($id);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    public static function findOrFail(int|string $id): ProductModel
    {
        $repository = \Mage::get(ProductRepositoryInterface::class);

        return is_int($id) ? $repository->getById($id) : $repository->get($id);
    }

    /**
     * Product::create(['sku' => 'cup', 'name' => 'Cup', 'price' => 5, 'qty' => 10])
     *
     * It is a simple product for sale in all websites, unless the data say something else.
     */
    public static function create(array $data): ProductModel
    {
        $product = \Mage::get(ProductFactory::class)->create();
        $product->setData(self::defaults($data, Type::TYPE_SIMPLE));
        if (isset($data['qty'])) {
            $product->setStockData(['qty' => $data['qty'], 'is_in_stock' => $data['qty'] > 0]);
        }

        return \Mage::get(ProductRepositoryInterface::class)->save($product);
    }

    /**
     * Changes attributes without loading and saving the whole product: Product::update('cup', ['price' => 6])
     *
     * @param int|string|array $ids SKU, ID or a list of them
     * @param int $storeId 0 is for all stores
     */
    public static function update(int|string|array $ids, array $attributes, int $storeId = 0): void
    {
        $ids = self::toIds($ids);
        if ($ids) {
            \Mage::get(Action::class)->updateAttributes($ids, $attributes, $storeId);
            // otherwise find() gives the product as it was before
            \Mage::get(ProductRepositoryInterface::class)->cleanCache();
        }
    }

    public static function delete(int|string $id): void
    {
        $product = self::findOrFail($id);
        Shop::secure(static fn () => \Mage::get(ProductRepositoryInterface::class)->delete($product));
    }

    /**
     * IDs of a mixed list of SKUs (texts) and IDs (integers)
     *
     * @return int[]
     */
    public static function toIds(int|string|array $products): array
    {
        $found = [];
        $skus = array_values(array_filter((array)$products, 'is_string'));
        if ($skus) {
            $found = \Mage::get(\Magento\Catalog\Model\ResourceModel\Product::class)->getProductsIdsBySkus($skus);
            // the database does not look at the case of the letters
            $missing = array_udiff($skus, array_map('strval', array_keys($found)), 'strcasecmp');
            if ($missing) {
                throw new NoSuchEntityException(__('There is no product with the SKU %1', implode(', ', $missing)));
            }
        }

        return array_map('intval', array_merge(array_values($found), array_values(array_filter((array)$products, 'is_int'))));
    }

    /**
     * Quantity in stock
     */
    public static function stock(string $sku): float
    {
        return (float)\Mage::get(StockRegistryInterface::class)->getStockItemBySku($sku)->getQty();
    }

    public static function setStock(string $sku, float $qty): void
    {
        $stock = \Mage::get(StockRegistryInterface::class);
        $item = $stock->getStockItemBySku($sku);
        $item->setQty($qty)->setIsInStock($qty > 0);
        $stock->updateStockItemBySku($sku, $item);
    }

    private static function defaults(array $data, string $type): array
    {
        return $data + [
            'type_id' => $type,
            'attribute_set_id' => \Mage::get(ProductFactory::class)->create()->getDefaultAttributeSetId(),
            'status' => Status::STATUS_ENABLED,
            'visibility' => Visibility::VISIBILITY_BOTH,
            'website_ids' => array_keys(\Mage::get(StoreManagerInterface::class)->getWebsites()),
            'store_id' => 0,
        ];
    }

    // ---------------------------------------------------------------- names of version 2

    public static function getById(int|string $productId): ProductModel
    {
        return self::findOrFail((int)$productId);
    }

    /**
     * @return ProductModel|ProductModel[]
     */
    public static function getBySku(string|array $productSku): ProductModel|array
    {
        return is_array($productSku)
            ? self::query()->whereIn('sku', $productSku)->get()->all()
            : self::findOrFail($productSku);
    }

    /**
     * getByFilter(['sku' => ['a', 'b']]) or getByFilter(['price' => ['gt' => 5]])
     */
    public static function getByFilter(array $filters): array
    {
        if (!$filters) {
            throw new \InvalidArgumentException('Filters are empty');
        }
        $query = self::query();
        foreach ($filters as $field => $value) {
            is_array($value) && !array_is_list($value)
                ? $query->addAttributeToFilter($field, $value)
                : $query->where($field, '=', $value);
        }

        return $query->get()->all();
    }
}
