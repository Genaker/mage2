<?php
declare(strict_types=1);

namespace Mage\DB;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;

/**
 * Laravel's database classes on the connection of Magento: DB2::table('sales_order')->where(...)->get()
 *
 * There is no second connection to the database, so both see the same transaction. It starts with the first use.
 */
class DB2 extends Manager
{
    private static bool $isReady = false;

    /**
     * Starts Laravel's part. Only Eloquent models that do not extend \Mage\DB\Model need this call.
     */
    public static function boot(): void
    {
        if (self::$isReady) {
            return;
        }
        $capsule = new self(new Container());
        $names = array_keys((array)\Mage::get(DeploymentConfig::class)->get('db/connection')) ?: ['default'];
        foreach ($names as $name) {
            $capsule->addConnection(['driver' => 'magento', 'name' => $name], $name);
        }
        $capsule->getDatabaseManager()->extend('magento', static fn (array $config) => self::connect($config['name']));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        self::$isReady = true;
    }

    public static function connection($connection = null)
    {
        self::boot();

        return parent::connection($connection);
    }

    public static function table($table, $as = null, $connection = null)
    {
        self::boot();

        return parent::table($table, $as, $connection);
    }

    /**
     * Query of the Laragento model for this table, or for a short name: product, order_item
     */
    public static function model(string $table): Builder
    {
        self::boot();
        // sales_order: SalesOrder, core_config_data: CoreConfigDatum
        $name = Str::studly(Str::singular($table));
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table)) {
            $class = 'Laragento\\Models\\' . $name;
            if (class_exists($class) && (new $class())->getTable() === $table) {
                return $class::query();
            }
            // Laragento\Product is a short name of Laragento\Models\CatalogProductEntity
            $class = 'Laragento\\' . $name;
            if (class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                return $class::query();
            }
        }
        throw new \InvalidArgumentException(
            "Laragento has no model for the table \"$table\". Use Mage::table() or extend \\Mage\\DB\\Model."
        );
    }

    public static function schema($connection = null)
    {
        self::boot();

        return parent::schema($connection);
    }

    public static function __callStatic($method, $parameters)
    {
        return self::connection()->$method(...$parameters);
    }

    private static function connect(string $name): Connection
    {
        $resource = \Mage::get(ResourceConnection::class);
        $magento = $resource->getConnection($name);
        $pdo = $magento->getConnection();
        $database = (string)$magento->fetchOne(
            $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'SELECT current_database()' : 'SELECT DATABASE()'
        );
        $class = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql' ? PostgresConnection::class : MySqlConnection::class;
        $connection = new $class($pdo, $database, (string)$resource->getTablePrefix(), [
            'name' => $name,
            'driver' => $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ]);

        return $connection->setMagentoConnection($magento);
    }
}
