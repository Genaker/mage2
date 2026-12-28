<?php
declare(strict_types=1);

namespace Mage\Order;

use Mage\Support\Query;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order as OrderModel;
use Magento\Sales\Model\ResourceModel\Order\Collection;

/**
 * A text is always the number of the order ("000000012") and an integer is always its ID
 */
class Order
{
    use Actions;

    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    public static function find(int|string $id): ?OrderModel
    {
        try {
            return self::findOrFail($id);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    public static function findOrFail(int|string $id): OrderModel
    {
        if (is_string($id)) {
            // several stores can have an order with the same number, the newest one is meant
            $found = self::query()->select('entity_id')->where('increment_id', '=', $id)->orderByDesc('entity_id')->first();
            if (!$found) {
                throw new NoSuchEntityException(__('There is no order with the number %1', $id));
            }
            $id = (int)$found->getId();
        }

        return \Mage::get(OrderRepositoryInterface::class)->get($id);
    }

    public static function getOrder(int|string $id): OrderModel
    {
        return self::findOrFail($id);
    }
}
