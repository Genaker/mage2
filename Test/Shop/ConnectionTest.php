<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Illuminate\Database\QueryException;
use Mage;
use PHPUnit\Framework\TestCase;

/** One connection for Magento, this library and Laragento, also after it is lost or opened again */
class ConnectionTest extends TestCase
{
    private const PATH = 'mage/test/connection';

    protected function tearDown(): void
    {
        Mage::table('core_config_data')->where('path', self::PATH)->delete();
    }

    public function testMagentoOpensAnotherConnection(): void
    {
        $old = $this->idOfLaravel();
        Mage::getConnection()->closeConnection();

        self::assertSame($this->idOfMagento(), $this->idOfLaravel());
        self::assertNotSame($old, $this->idOfLaravel());
    }

    public function testLostConnectionIsOpenedAgain(): void
    {
        $old = $this->idOfLaravel();
        $this->lose();

        self::assertNotSame($old, $this->idOfLaravel());
        self::assertSame($this->idOfMagento(), $this->idOfLaravel());
    }

    public function testNothingIsRepeatedInTheMiddleOfATransaction(): void
    {
        $magento = Mage::getConnection();
        $magento->beginTransaction();
        $this->lose();
        try {
            $this->write();
            self::fail('The query was repeated without the first half of the transaction');
        } catch (QueryException $e) {
            self::assertSame(1, $magento->getTransactionLevel());
        } finally {
            // Magento still counts the lost transaction, so it gets one to roll back
            $magento->closeConnection();
            $magento->getConnection()->beginTransaction();
            $magento->rollBack();
        }
        self::assertFalse(Mage::table('core_config_data')->where('path', self::PATH)->exists());
    }

    public function testLaragentoUsesTheSameConnection(): void
    {
        if (!class_exists(\Laragento\DB::class) || !method_exists(\Laragento\DB::class, 'useConnection')) {
            self::markTestSkipped('Laragento is not installed');
        }
        \Laragento\DB::connectMagento(BP);
        $models = \Laragento\Models\CoreConfigDatum::where('path', self::PATH);
        self::assertSame(Mage::db()->getPdo(), $models->getConnection()->getPdo());

        Mage::getConnection()->beginTransaction();
        $this->write();
        self::assertSame(1, $models->count(), 'Laragento sees what is not saved yet');
        $models->getConnection()->rollBack();
        self::assertSame(0, Mage::getConnection()->getTransactionLevel());
        self::assertFalse(Mage::table('core_config_data')->where('path', self::PATH)->exists());
    }

    private function write(): void
    {
        Mage::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => self::PATH, 'value' => '1']);
    }

    private function isPostgres(): bool
    {
        return Mage::db()->getDriverName() === 'pgsql';
    }

    private function idOfLaravel(): int
    {
        return (int)Mage::db()->scalar($this->isPostgres() ? 'select pg_backend_pid()' : 'select connection_id()');
    }

    private function idOfMagento(): int
    {
        return (int)Mage::getConnection()->fetchOne($this->isPostgres() ? 'select pg_backend_pid()' : 'select connection_id()');
    }

    /** The server closes the connection, as after a restart or a long pause */
    private function lose(): void
    {
        try {
            $id = $this->idOfLaravel();
            Mage::getConnection()->getConnection()->exec($this->isPostgres() ? "select pg_terminate_backend($id)" : "kill $id");
        } catch (\PDOException $e) {
            self::assertNotEmpty($e->getMessage());
        }
    }
}
