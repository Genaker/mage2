<?php
declare(strict_types=1);

namespace Mage\Config;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Settings from Stores > Configuration
 */
class Config
{
    /**
     * @param int|string|null $store ID or code of a store, the current one by default
     */
    public static function get(string $path, mixed $default = null, int|string|null $store = null): mixed
    {
        return \Mage::get(ScopeConfigInterface::class)->getValue($path, ScopeInterface::SCOPE_STORE, $store) ?? $default;
    }

    /**
     * A setting with Yes and No
     */
    public static function flag(string $path, int|string|null $store = null): bool
    {
        return \Mage::get(ScopeConfigInterface::class)->isSetFlag($path, ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * Saves the setting in the database
     *
     * @param string $scope default, websites or stores
     */
    public static function set(string $path, mixed $value, string $scope = 'default', int $scopeId = 0): void
    {
        \Mage::get(WriterInterface::class)->save($path, is_bool($value) ? (string)(int)$value : $value, $scope, $scopeId);
        self::reload();
    }

    /**
     * Removes the saved value, the default one of the module is used again
     */
    public static function forget(string $path, string $scope = 'default', int $scopeId = 0): void
    {
        \Mage::get(WriterInterface::class)->delete($path, $scope, $scopeId);
        self::reload();
    }

    /**
     * Reads the settings again, after a change in the database
     */
    public static function reload(): void
    {
        \Mage::get(TypeListInterface::class)->cleanType(ConfigCache::TYPE_IDENTIFIER);
        \Mage::get(ReinitableConfigInterface::class)->reinit();
    }
}
