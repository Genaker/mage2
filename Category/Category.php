<?php
declare(strict_types=1);

namespace Mage\Category;

use Mage\Support\Query;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category as CategoryModel;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Framework\Exception\NoSuchEntityException;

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
}
