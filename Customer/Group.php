<?php
declare(strict_types=1);

namespace Mage\Customer;

use Mage\Support\Query;
use Magento\Customer\Api\Data\GroupInterfaceFactory;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Customer\Model\Group as GroupModel;
use Magento\Customer\Model\GroupFactory;
use Magento\Customer\Model\ResourceModel\Group\Collection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Customer groups, for example with their own prices. The group is its name or its ID.
 */
class Group
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function find(int|string $id): ?GroupModel
    {
        $group = \Mage::get(GroupFactory::class)->create()->load($id, is_string($id) ? 'customer_group_code' : null);

        // the group of guests has the ID 0
        return $group->getCode() === null ? null : $group;
    }

    public static function findOrFail(int|string $id): GroupModel
    {
        return self::find($id) ?? throw new NoSuchEntityException(__('There is no customer group %1', $id));
    }

    public static function create(string $name, string $taxClass = 'Retail Customer'): GroupModel
    {
        $taxClassId = \Mage::table('tax_class')->where('class_type', 'CUSTOMER')->where('class_name', $taxClass)
            ->value('class_id') ?? throw new LocalizedException(__('There is no customer tax class "%1"', $taxClass));
        $group = \Mage::get(GroupInterfaceFactory::class)->create()->setCode($name)->setTaxClassId((int)$taxClassId);

        return self::findOrFail((int)\Mage::get(GroupRepositoryInterface::class)->save($group)->getId());
    }

    /**
     * Customer goes to this group
     */
    public static function add(int|string $id, int|string $customer): void
    {
        Customer::update($customer, ['group_id' => (int)self::findOrFail($id)->getId()]);
    }

    /**
     * Its customers go to the default group
     */
    public static function delete(int|string $id): void
    {
        \Mage::get(GroupRepositoryInterface::class)->deleteById((int)self::findOrFail($id)->getId());
    }
}
