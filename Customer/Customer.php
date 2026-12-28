<?php
declare(strict_types=1);

namespace Mage\Customer;

use Mage\Support\Query;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\Customer as CustomerModel;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Customer\Model\ResourceModel\Customer\Collection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A text is always an e-mail and an integer is always an ID
 */
class Customer
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    /**
     * @param int|null $websiteId the current website by default
     */
    public static function find(int|string $id, ?int $websiteId = null): ?CustomerModel
    {
        try {
            return self::findOrFail($id, $websiteId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    public static function findOrFail(int|string $id, ?int $websiteId = null): CustomerModel
    {
        $registry = \Mage::get(CustomerRegistry::class);

        return is_int($id) ? $registry->retrieve($id) : $registry->retrieveByEmail($id, $websiteId ?? self::website());
    }

    /**
     * Customer::create(['email' => 'anna@example.com', 'firstname' => 'Anna', 'lastname' => 'Lee'], 'password')
     *
     * Without a password the customer gets a link to make one, if the shop sends e-mails.
     */
    public static function create(array $data, ?string $password = null): CustomerModel
    {
        $customer = \Mage::get(CustomerInterfaceFactory::class)->create(['data' => $data + ['website_id' => self::website()]]);

        return self::findOrFail(
            (int)\Mage::get(AccountManagementInterface::class)->createAccount($customer, $password)->getId()
        );
    }

    // ---------------------------------------------------------------- names of version 2

    public static function getByEmail(string $email, ?int $websiteId = null): CustomerInterface
    {
        return \Mage::get(CustomerRepositoryInterface::class)->get($email, $websiteId ?? self::website());
    }

    public static function getById(int|string $id): CustomerInterface
    {
        return \Mage::get(CustomerRepositoryInterface::class)->getById((int)$id);
    }

    private static function website(): int
    {
        // the admin panel and scripts have the store 0, which has no customers
        $stores = \Mage::get(StoreManagerInterface::class);

        return (int)$stores->getStore()->getWebsiteId() ?: (int)$stores->getDefaultStoreView()->getWebsiteId();
    }
}
