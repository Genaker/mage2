<?php
declare(strict_types=1);

namespace Mage\DB;

class MySqlConnection extends \Illuminate\Database\MySqlConnection
{
    use MagentoTransactions;
}
