<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use PHPUnit\Framework\TestCase;

abstract class ShopTestCase extends TestCase
{
    protected const SIMPLE = '24-MB01';
    protected const CONFIGURABLE = 'MH01';
    protected const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main street', 'city' => 'Austin',
        'region' => 'TX', 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '5125550100',
    ];

    private int $level = 0;

    protected function setUp(): void
    {
        $this->level = Mage::getConnection()->getTransactionLevel();
        Mage::getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        while (Mage::getConnection()->getTransactionLevel() > $this->level) {
            Mage::getConnection()->rollBack();
        }
    }
}
