<?php
declare(strict_types=1);

namespace Mage\Category;

use Illuminate\Support\Collection as Items;
use Mage\Product\Product;
use Mage\Product\ProductQuery;
use Mage\Support\Query;
use Mage\Support\Shop;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category as CategoryModel;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

class Category
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    public static function find(int $id): ?CategoryModel
    {
        try {
            return self::findOrFail($id);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    public static function findOrFail(int $id): CategoryModel
    {
        return \Mage::get(CategoryRepositoryInterface::class)->get($id);
    }

    /**
     * Category::create(['name' => 'Cups', 'parent_id' => 5]); without a parent it is in the menu of the shop
     */
    public static function create(array $data): CategoryModel
    {
        $data += ['parent_id' => self::rootId(), 'is_active' => true, 'include_in_menu' => true];
        $category = Shop::forAllStores(static fn () => \Mage::get(CategoryRepositoryInterface::class)->save(
            \Mage::get(CategoryFactory::class)->create()->setData($data)
        ));

        return self::fresh((int)$category->getId());
    }

    /**
     * @param int $storeId 0 is for all stores
     */
    public static function update(int $id, array $data, int $storeId = 0): CategoryModel
    {
        $category = self::load($id, $storeId);
        $category->addData($data)->save();

        return self::fresh($id);
    }

    /**
     * With all the categories inside; the products stay
     */
    public static function delete(int $id): void
    {
        $category = self::findOrFail($id);
        Shop::secure(static fn () => \Mage::get(CategoryRepositoryInterface::class)->delete($category));
        // the repository remembers the categories that were inside
        Shop::forget(CategoryRepositoryInterface::class);
    }

    /**
     * @param int|null $after the category that will be before it, null is the first place
     */
    public static function move(int $id, int $parentId, ?int $after = null): CategoryModel
    {
        self::load($id)->move($parentId, $after);

        return self::fresh($id);
    }

    /**
     * Categories inside each other: [['id' => 3, 'name' => 'Gear', 'active' => true, 'children' => [...]], ...]
     *
     * @param int|null $rootId the root category of the shop by default, it is not in the result itself
     */
    public static function tree(?int $rootId = null): array
    {
        $root = self::findOrFail($rootId ?? self::rootId());
        $children = self::query()->select('name', 'is_active')
            ->where('path', 'like', $root->getPath() . '/%')->orderBy('position')->get()
            ->groupBy(static fn (CategoryModel $category) => (int)$category->getParentId());
        $build = static function (int $parentId) use (&$build, $children): array {
            return $children->get($parentId, new Items())->map(static fn (CategoryModel $category) => [
                'id' => (int)$category->getId(),
                'name' => (string)$category->getName(),
                'active' => (bool)$category->getIsActive(),
                'children' => $build((int)$category->getId()),
            ])->values()->all();
        };

        return $build((int)$root->getId());
    }

    // ---------------------------------------------------------------- products

    /**
     * Products that are put into this category, without the ones of the categories inside
     */
    public static function products(int $id): ProductQuery
    {
        return Product::query()->whereCategory($id);
    }

    /**
     * Category::addProducts(5, ['24-MB01', 12]): SKU or ID
     */
    public static function addProducts(int $id, int|string|array $products): void
    {
        $category = self::load($id);
        $category->setPostedProducts($category->getProductsPosition() + array_fill_keys(Product::toIds($products), 0))->save();
        self::fresh($id);
    }

    public static function removeProducts(int $id, int|string|array $products): void
    {
        $category = self::load($id);
        $category->setPostedProducts(
            array_diff_key($category->getProductsPosition(), array_flip(Product::toIds($products)))
        )->save();
        self::fresh($id);
    }

    // ---------------------------------------------------------------- inside

    private static function load(int $id, int $storeId = 0): CategoryModel
    {
        // a new object: the shared one belongs to the current store
        $category = \Mage::get(CategoryFactory::class)->create()->setStoreId($storeId)->load($id);

        return $category->getId() ? $category : throw NoSuchEntityException::singleField('id', $id);
    }

    private static function fresh(int $id): CategoryModel
    {
        Shop::forget(CategoryRepositoryInterface::class);

        return self::findOrFail($id);
    }

    private static function rootId(): int
    {
        $stores = \Mage::get(StoreManagerInterface::class);

        return (int)$stores->getStore()->getRootCategoryId() ?: (int)$stores->getDefaultStoreView()->getRootCategoryId();
    }
}
