<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\DB\DB2;
use Mage\DB\Model;

class DatabaseTest extends ShopTestCase
{
    public function testOneConnectionForBoth(): void
    {
        self::assertSame(Mage::getConnection()->getConnection(), Mage::db()->getPdo());
        self::assertNotNull(Mage::getConnection(), 'version 2 gave null the second time');
        Mage::setConfig('mage/test/value', 'one');
        self::assertSame('one', Mage::table('core_config_data')->where('path', 'mage/test/value')->value('value'));
    }

    public function testInsertUpdateDelete(): void
    {
        $table = 'core_config_data';
        $row = ['scope' => 'default', 'scope_id' => 0, 'path' => 'mage/test/row', 'value' => 'a'];
        $id = Mage::table($table)->insertGetId($row, 'config_id');
        self::assertGreaterThan(0, $id);
        self::assertSame(1, Mage::table($table)->where('config_id', $id)->update(['value' => 'b']));
        Mage::table($table)->upsert([['value' => 'c'] + $row], ['scope', 'scope_id', 'path'], ['value']);
        self::assertSame('c', DB2::table($table)->where('path', 'mage/test/row')->value('value'));
        self::assertSame(1, Mage::table($table)->where('config_id', $id)->delete());
        self::assertFalse(Mage::table($table)->where('config_id', $id)->exists());
    }

    public function testJoin(): void
    {
        $rows = Mage::table('sales_order', 'o')->join('sales_order_item as i', 'i.order_id', '=', 'o.entity_id')
            ->select('o.increment_id', 'i.sku')->limit(3)->get();
        self::assertCount(3, $rows);
        self::assertNotEmpty($rows[0]->sku);
    }

    public function testFailedTransactionSavesNothing(): void
    {
        $level = Mage::getConnection()->getTransactionLevel();
        try {
            Mage::transaction(static function () {
                Mage::setConfig('mage/test/lost', 'x');
                throw new \DomainException('stop');
            });
            self::fail('The error is lost');
        } catch (\DomainException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        self::assertSame($level, Mage::getConnection()->getTransactionLevel());
    }

    public function testTransactionGivesTheResultAndIsCountedByMagento(): void
    {
        $level = Mage::getConnection()->getTransactionLevel();
        self::assertSame($level + 1, Mage::transaction(static fn () => Mage::getConnection()->getTransactionLevel()));
        self::assertSame($level, Mage::db()->transactionLevel());
    }

    public function testEloquentModel(): void
    {
        $model = new class extends Model {
            protected $table = 'core_config_data';
            protected $primaryKey = 'config_id';
            protected $guarded = [];
            public $timestamps = false;
        };
        $row = $model->newQuery()->create(['scope' => 'default', 'scope_id' => 0, 'path' => 'mage/test/model', 'value' => '1']);
        self::assertGreaterThan(0, $row->config_id);
        $row->update(['value' => '2']);
        self::assertSame('2', $model->newQuery()->firstWhere('path', 'mage/test/model')->value);
    }

    public function testSchema(): void
    {
        self::assertTrue(DB2::schema()->hasTable('sales_order'));
        self::assertTrue(DB2::schema()->hasColumn('sales_order', 'grand_total'));
        self::assertFalse(DB2::schema()->hasTable('no_such_table'));
    }
}
