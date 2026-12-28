<?php
declare(strict_types=1);

namespace Mage\DB;

class PostgresConnection extends \Illuminate\Database\PostgresConnection
{
    use MagentoTransactions;
}
