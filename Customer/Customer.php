<?php
declare(strict_types=1);

namespace Mage\Customer;

use Illuminate\Support\Collection;
use Mage\Support\Query;
use Mage\Support\Shop;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Customer\Model\Customer as CustomerModel;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Customer\Model\ResourceModel\Customer\Collection as CustomerCollection;
use Magento\Customer\Model\ResourceModel\Group\Collection as GroupCollection;
use Magento\Customer\Model\Session;
use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\AuthenticationException;
use Magento\Framework\Exception\EmailNotConfirmedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Newsletter\Model\SubscriptionManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A text is always an e-mail and an integer is always an ID
 */
class Customer
{
    public static function query(): Query
    {
        return new Query(\Mage::create(CustomerCollection::class));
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

    /**
     * Customer::update('anna@example.com', ['lastname' => 'Bond', 'group_id' => 2])
     */
    public static function update(int|string $id, array $data): CustomerModel
    {
        $customer = self::data($id);
        \Mage::get(DataObjectHelper::class)->populateWithArray($customer, $data, CustomerInterface::class);

        return self::save($customer);
    }

    public static function delete(int|string $id): void
    {
        $id = (int)self::findOrFail($id)->getId();
        Shop::secure(static fn () => \Mage::get(CustomerRepositoryInterface::class)->deleteById($id));
    }

    /**
     * Without the old password, for the admin and scripts
     */
    public static function setPassword(int|string $id, string $password): void
    {
        $customer = self::data($id);
        \Mage::get(CustomerRepositoryInterface::class)
            ->save($customer, \Mage::get(EncryptorInterface::class)->getHash($password, true));
        \Mage::get(CustomerRegistry::class)->remove($customer->getId());
    }

    /**
     * @return Collection<int, string> ID => name
     */
    public static function groups(): Collection
    {
        return (new Query(\Mage::create(GroupCollection::class)))->pluck('customer_group_code', 'customer_group_id');
    }

    // ---------------------------------------------------------------- addresses

    /**
     * Customer::addAddress('anna@example.com', ['street' => '1 Main street', 'city' => 'Austin', 'region' => 'TX', ...])
     *
     * The name is the one of the customer, unless the address has another.
     *
     * @param bool $default use it for the delivery and the bill
     */
    public static function addAddress(int|string $id, array $address, bool $default = true): AddressInterface
    {
        $customer = self::findOrFail($id);
        $address = Shop::address($address) + [
            'firstname' => $customer->getFirstname(), 'lastname' => $customer->getLastname(),
        ];
        $region = \Mage::get(RegionInterfaceFactory::class)->create()
            ->setRegionId($address['region_id'] ?? null)->setRegion($address['region'] ?? null);
        $model = \Mage::get(AddressInterfaceFactory::class)->create();
        \Mage::get(DataObjectHelper::class)->populateWithArray(
            $model,
            ['street' => (array)($address['street'] ?? [])] + array_diff_key($address, ['region' => 1]),
            AddressInterface::class
        );
        $model->setRegion($region)->setCustomerId((int)$customer->getId())
            ->setIsDefaultShipping($default)->setIsDefaultBilling($default);
        $saved = \Mage::get(AddressRepositoryInterface::class)->save($model);
        \Mage::get(CustomerRegistry::class)->remove($customer->getId());

        return $saved;
    }

    /**
     * @return Collection<int, AddressInterface>
     */
    public static function addresses(int|string $id): Collection
    {
        return new Collection(self::data($id)->getAddresses() ?? []);
    }

    // ---------------------------------------------------------------- login

    /**
     * The customer who is logged in
     */
    public static function current(): ?CustomerModel
    {
        $session = \Mage::get(Session::class);

        return $session->isLoggedIn() ? self::find((int)$session->getCustomerId()) : null;
    }

    /**
     * Logs in without a password
     */
    public static function login(int|string $id): CustomerModel
    {
        $customer = self::findOrFail($id);
        \Mage::get(Session::class)->loginById($customer->getId());

        return $customer;
    }

    /**
     * Logs in when the password is right; Magento locks the account after too many wrong ones
     */
    public static function attempt(string $email, string $password): bool
    {
        try {
            $customer = \Mage::get(AccountManagementInterface::class)->authenticate($email, $password);
        } catch (AuthenticationException | EmailNotConfirmedException $e) {
            return false;
        }
        \Mage::get(Session::class)->setCustomerDataAsLoggedIn($customer);

        return true;
    }

    public static function logout(): void
    {
        \Mage::get(Session::class)->logout();
    }

    // ---------------------------------------------------------------- newsletter

    /**
     * Any e-mail, also of somebody who is not a customer
     */
    public static function subscribe(string $email): Subscriber
    {
        return \Mage::get(SubscriptionManagerInterface::class)->subscribe($email, self::store());
    }

    public static function unsubscribe(string $email): void
    {
        $subscriber = self::subscriber($email);
        if ($subscriber->getId()) {
            \Mage::get(SubscriptionManagerInterface::class)->unsubscribe($email, self::store(), (string)$subscriber->getCode());
        }
    }

    public static function isSubscribed(string $email): bool
    {
        return self::subscriber($email)->isSubscribed();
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
        return (int)\Mage::store(self::store())->getWebsiteId();
    }

    private static function store(): int
    {
        // the admin panel and scripts have the store 0, which has no customers
        $stores = \Mage::get(StoreManagerInterface::class);

        return (int)$stores->getStore()->getId() ?: (int)$stores->getDefaultStoreView()->getId();
    }

    private static function data(int|string $id): CustomerInterface
    {
        return \Mage::get(CustomerRepositoryInterface::class)->getById((int)self::findOrFail($id)->getId());
    }

    private static function save(CustomerInterface $customer): CustomerModel
    {
        \Mage::get(CustomerRepositoryInterface::class)->save($customer);
        \Mage::get(CustomerRegistry::class)->remove($customer->getId());

        return self::findOrFail((int)$customer->getId());
    }

    private static function subscriber(string $email): Subscriber
    {
        return \Mage::get(SubscriberFactory::class)->create()->loadBySubscriberEmail($email, self::website());
    }
}
