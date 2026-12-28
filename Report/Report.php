<?php
declare(strict_types=1);

namespace Mage\Report;

use Illuminate\Support\Collection;
use Laragento\Modules\Reports;
use Laragento\Modules\Stock;
use Mage\DB\DB2;

/**
 * What the shop sells: Report::sales('2026-12-01', '2026-12-31'). It reads the orders themselves, without
 * "Refresh Statistics". The dates are in the time of the shop, the money is in the base currency, canceled orders are out.
 *
 * @method static Collection sales($from = null, $to = null, string $by = 'day', int|string|null $store = null)
 * @method static Collection bestsellers($from = null, $to = null, int $limit = 10, int|string|null $store = null)
 * @method static Collection customers($from = null, $to = null, int $limit = 10, int|string|null $store = null)
 * @method static Collection abandonedCarts(int $hours = 24, int $limit = 100)
 */
class Report
{
    public static function __callStatic(string $name, array $arguments): Collection
    {
        DB2::boot();

        return Reports::$name(...$arguments);
    }

    /**
     * @return Collection SKU => quantity, products whose stock is not more than this
     */
    public static function lowStock(float $qty = 5, int $limit = 100): Collection
    {
        DB2::boot();

        return new Collection(Stock::low($qty, $limit));
    }
}
