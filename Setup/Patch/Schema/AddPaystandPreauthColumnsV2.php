<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Setup\Patch\Schema;

use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Adds the hold cart total and the order capture Payment id. A separate patch, because an install
 * that already ran AddPaystandPreauthColumns does not run it again.
 */
class AddPaystandPreauthColumnsV2 implements SchemaPatchInterface
{
    private const CART_TOTAL = 'paystand_preauth_cart_total';
    private const ORDER_PAYMENT_ID = 'paystand_payment_id';

    /**
     * @var SchemaSetupInterface
     */
    private $schemaSetup;

    public function __construct(SchemaSetupInterface $schemaSetup)
    {
        $this->schemaSetup = $schemaSetup;
    }

    public function apply()
    {
        $this->schemaSetup->startSetup();
        foreach (['quote', 'sales_order'] as $tableName) {
            $this->addColumn($tableName, self::CART_TOTAL, [
                'type' => Table::TYPE_DECIMAL,
                'length' => '12,4',
                'nullable' => true,
                'comment' => 'Cart total the hold was placed for'
            ]);
        }
        // The quote already has paystand_payment_id. Admin capture stores the capture Payment id on the order.
        $this->addColumn('sales_order', self::ORDER_PAYMENT_ID, [
            'type' => Table::TYPE_TEXT,
            'length' => 64,
            'nullable' => true,
            'comment' => 'Paystand payment id of the Admin capture'
        ]);
        $this->schemaSetup->endSetup();

        return $this;
    }

    public static function getDependencies(): array
    {
        return [AddPaystandPreauthColumns::class];
    }

    public function getAliases(): array
    {
        return [];
    }

    private function addColumn(string $tableName, string $column, array $definition): void
    {
        $connection = $this->schemaSetup->getConnection();
        $table = $this->schemaSetup->getTable($tableName);
        if ($connection->tableColumnExists($table, $column)) {
            return;
        }
        $connection->addColumn($table, $column, $definition);
    }
}
