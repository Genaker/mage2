<?php
declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Mage\Cache\Cache;
use Mage\Cart\Cart;
use Mage\Category\Category;
use Mage\Cms\Block;
use Mage\Cms\Page;
use Mage\Config\Config;
use Mage\Customer\Customer;
use Mage\DB\DB2;
use Mage\Order\Order;
use Mage\Product\Product;
use Mage\Product\ProductQuery;
use Mage\Support\Query;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento 2 in one class. Everything starts with Mage:: and most of it reads like Laravel, see README.md.
 */
class Mage
{
    use \Mage\Logger\Log;
    use \Mage\Core\Registry;
    use \Mage\Debug\Dump;
    use \Mage\Core\System;

    // ---------------------------------------------------------------- the shop

    /**
     * Product by SKU (string) or ID (integer), null when there is none
     */
    public static function product(int|string $id): ?\Magento\Catalog\Model\Product
    {
        return Product::find($id);
    }

    /**
     * Mage::products()->where('price', '>', 50)->orderBy('name')->limit(10)->get()
     */
    public static function products(): ProductQuery
    {
        return Product::query();
    }

    public static function category(int $id): ?\Magento\Catalog\Model\Category
    {
        return Category::find($id);
    }

    public static function categories(): Query
    {
        return Category::query();
    }

    /**
     * Order by its number (string, "000000012") or ID (integer), null when there is none
     */
    public static function order(int|string $id): ?\Magento\Sales\Model\Order
    {
        return Order::find($id);
    }

    public static function orders(): Query
    {
        return Order::query();
    }

    /**
     * Customer by e-mail (string) or ID (integer), or the one who is logged in; null when there is none
     */
    public static function customer(int|string|null $id = null): ?\Magento\Customer\Model\Customer
    {
        return $id === null ? Customer::current() : Customer::find($id);
    }

    public static function customers(): Query
    {
        return Customer::query();
    }

    /**
     * Cart of the visitor, or another one by its ID or its masked ID
     */
    public static function cart(int|string|null $id = null): Cart
    {
        return $id === null ? Cart::current() : Cart::find($id);
    }

    /**
     * CMS page by its identifier (string) or ID (integer), null when there is none
     */
    public static function page(int|string $id): ?\Magento\Cms\Model\Page
    {
        return Page::find($id);
    }

    public static function pages(): Query
    {
        return Page::query();
    }

    /**
     * CMS block by its identifier (string) or ID (integer), null when there is none
     */
    public static function block(int|string $id): ?\Magento\Cms\Model\Block
    {
        return Block::find($id);
    }

    public static function blocks(): Query
    {
        return Block::query();
    }

    /**
     * Any collection as a query: Mage::query(\Magento\Cms\Model\ResourceModel\Page\Collection::class)->get()
     */
    public static function query(string $collectionClass): Query
    {
        return new Query(self::create($collectionClass));
    }

    // ---------------------------------------------------------------- database

    /**
     * Laravel's connection. It is the connection of Magento, so both are in the same transaction.
     */
    public static function db(string $name = 'default'): Connection
    {
        return DB2::connection($name);
    }

    /**
     * Mage::table('sales_order')->where('grand_total', '>', 100)->count()
     */
    public static function table(string $table, ?string $as = null): Builder
    {
        return self::db()->table($table, $as);
    }

    /**
     * Eloquent model of Laragento by its short name or by the name of the table:
     * Mage::model('order')->with('items')->where('status', 'pending')->get()
     *
     * For reading. It writes to the table only: no events, indexes or cache of Magento.
     */
    public static function model(string $table): \Illuminate\Database\Eloquent\Builder
    {
        return DB2::model($table);
    }

    /**
     * Runs the function in a transaction: everything is saved, or nothing when it throws
     */
    public static function transaction(callable $callback): mixed
    {
        return self::db()->transaction(\Closure::fromCallable($callback));
    }

    /**
     * Magento's own adapter
     */
    public static function getConnection(string $name = 'default'): AdapterInterface
    {
        return self::get(ResourceConnection::class)->getConnection($name);
    }

    public static function getDBConnection(string $name = 'default'): AdapterInterface
    {
        return self::getConnection($name);
    }

    // ---------------------------------------------------------------- settings, cache, request

    /**
     * Mage::config('general/locale/code'), with a default value and a store if you need them
     */
    public static function config(string $path, mixed $default = null, int|string|null $store = null): mixed
    {
        return Config::get($path, $default, $store);
    }

    public static function setConfig(string $path, mixed $value, string $scope = 'default', int $scopeId = 0): void
    {
        Config::set($path, $value, $scope, $scopeId);
    }

    public static function getConfigValue(string $path, int|string|null $storeId = null): mixed
    {
        return Config::get($path, null, $storeId);
    }

    /**
     * Mage::cache()->remember('key', 3600, fn () => ...), or a value: Mage::cache('key', 'default')
     */
    public static function cache(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? new Cache() : Cache::get($key, $default);
    }

    /**
     * A parameter of the request, or the whole request
     */
    public static function request(?string $name = null, mixed $default = null): mixed
    {
        $request = self::get(RequestInterface::class);

        return $name === null ? $request : $request->getParam($name, $default);
    }

    public static function store(int|string|null $id = null): StoreInterface
    {
        return self::get(StoreManagerInterface::class)->getStore($id);
    }

    public static function url(string $path = '', array $params = []): string
    {
        return self::get(UrlInterface::class)->getUrl($path, $params);
    }

    public static function getUrl(string $path = '/'): string
    {
        return self::url($path);
    }

    public static function getMediaURL(): string
    {
        return self::store()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
    }

    // ---------------------------------------------------------------- events

    public static function event(string $name, array $data = []): void
    {
        self::get(ManagerInterface::class)->dispatch($name, $data);
    }

    public static function dispatchEvent(string $eventName, array $data = []): void
    {
        self::event($eventName, $data);
    }

    // ---------------------------------------------------------------- objects

    /**
     * The shared object of a class or an interface. With true it is a new one.
     */
    public static function get(string $className, bool $new = false): mixed
    {
        return $new ? self::create($className) : self::getObjectManager()->get(ltrim($className, '\\'));
    }

    /**
     * A new object; the arguments are by the names of the parameters of its constructor
     */
    public static function create(string $className, array $arguments = []): mixed
    {
        return self::getObjectManager()->create(ltrim($className, '\\'), $arguments);
    }

    public static function make(string $className, array $arguments = []): mixed
    {
        return self::create($className, $arguments);
    }

    public static function om(string $className, bool $new = false): mixed
    {
        return self::get($className, $new);
    }

    public static function getObjectManager(): ObjectManagerInterface
    {
        return ObjectManager::getInstance();
    }

    public static function getOM(): ObjectManagerInterface
    {
        return self::getObjectManager();
    }

    // ---------------------------------------------------------------- Magento itself

    /**
     * Starts Magento in a script of your own. After it everything else works.
     *
     * @param string $area frontend, adminhtml, crontab or global
     * @param string|null $root folder of the shop; found by itself when the script is somewhere inside
     */
    public static function boot(string $area = 'frontend', ?string $root = null): void
    {
        if (!defined('BP')) {
            $root ??= self::findRoot(getcwd() ?: __DIR__) ?? self::findRoot(__DIR__);
            if ($root === null || !is_file($root . '/app/bootstrap.php')) {
                throw new \RuntimeException('Magento is not found. Give its folder: Mage::boot(root: "/var/www/shop")');
            }
            require_once $root . '/app/bootstrap.php';
        }
        try {
            $objectManager = ObjectManager::getInstance();
        } catch (\RuntimeException $e) {
            $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        }
        try {
            $objectManager->get(State::class)->getAreaCode();
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $objectManager->get(State::class)->setAreaCode($area);
            if ($area !== 'global') {
                $objectManager->configure($objectManager->get(ConfigLoaderInterface::class)->load($area));
            }
        }
    }

    /**
     * developer, production or default
     */
    public static function getMode(): string
    {
        return self::get(State::class)->getMode();
    }

    public static function getVersion(): string
    {
        return self::get(\Magento\Framework\App\ProductMetadataInterface::class)->getVersion();
    }

    public static function getBasePath(): string
    {
        return BP;
    }

    private static function findRoot(string $folder): ?string
    {
        while (!is_file($folder . '/app/bootstrap.php')) {
            if (dirname($folder) === $folder) {
                return null;
            }
            $folder = dirname($folder);
        }

        return $folder;
    }
}
