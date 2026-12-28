<?php
declare(strict_types=1);

namespace Mage\Support;

use Magento\Directory\Model\RegionFactory;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Things of Magento that several classes here need
 */
class Shop
{
    /**
     * Runs the function where the values are saved for all stores
     */
    public static function forAllStores(callable $callback): mixed
    {
        $stores = \Mage::get(StoreManagerInterface::class);
        $current = $stores->getStore()->getId();
        $stores->setCurrentStore(0);
        try {
            return $callback();
        } finally {
            $stores->setCurrentStore($current);
        }
    }

    /**
     * Magento deletes some things only in the "secure area"
     */
    public static function secure(callable $callback): mixed
    {
        $registry = \Mage::get(Registry::class);
        $before = $registry->registry('isSecureArea');
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        try {
            return $callback();
        } finally {
            $registry->unregister('isSecureArea');
            if ($before !== null) {
                $registry->register('isSecureArea', $before);
            }
        }
    }

    /**
     * A repository remembers what it has loaded; after this it reads again
     */
    public static function forget(string $class): void
    {
        $object = \Mage::get($class);
        if (method_exists($object, '_resetState')) {
            $object->_resetState();
        }
    }

    /**
     * 'region' => 'TX' or 'Texas' to what Magento wants, with its ID
     */
    public static function address(array $address): array
    {
        $address += ['country_id' => 'US'];
        if (isset($address['region']) && is_string($address['region']) && !isset($address['region_id'])) {
            $regions = \Mage::get(RegionFactory::class);
            $region = $regions->create()->loadByCode($address['region'], $address['country_id']);
            if (!$region->getId()) {
                $region = $regions->create()->loadByName($address['region'], $address['country_id']);
            }
            if ($region->getId()) {
                $address = ['region_id' => $region->getId(), 'region' => $region->getName()] + $address;
            }
        }

        return $address;
    }
}
