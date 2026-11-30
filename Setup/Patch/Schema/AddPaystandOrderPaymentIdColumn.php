<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Setup\Patch\Schema;

use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Adds `paystand_payment_id` to `sales_order`. Admin capture stores the
 * capture Payment id there.
 */
class AddPaystandOrderPaymentIdColumn implements SchemaPatchInterface
{
    private const COLUMN = 'paystand_payment_id';

    /** @var SchemaSetupInterface */
    private $schemaSetup;

    public function __construct(SchemaSetupInterface $schemaSetup)
    {
        $this->schemaSetup = $schemaSetup;
    }

    public function apply()
    {
        $this->schemaSetup->startSetup();
        $connection = $this->schemaSetup->getConnection();
        $table = $this->schemaSetup->getTable('sales_order');
        if (!$connection->tableColumnExists($table, self::COLUMN)) {
            $connection->addColumn($table, self::COLUMN, [
                'type' => Table::TYPE_TEXT,
                'length' => 64,
                'nullable' => true,
                'comment' => 'Paystand payment id of the Admin capture'
            ]);
        }
        $this->schemaSetup->endSetup();

        return $this;
    }

    /** @return array<string> */
    public static function getDependencies(): array
    {
        return [AddPaystandPreauthColumns::class];
    }

    /** @return array<string> */
    public function getAliases(): array
    {
        return [];
    }
}
