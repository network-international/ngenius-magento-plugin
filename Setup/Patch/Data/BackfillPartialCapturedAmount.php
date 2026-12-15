<?php

namespace NetworkInternational\NGenius\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Release 1.4.2 stored only the amount of the most recent capture in captured_amt, while 1.5.0
 * treats it as the cumulative total. Without this backfill the partial-capture cron reads the
 * difference between the gateway total and the stored last capture as a brand new capture,
 * writes fake history and moves shipped or complete orders back to processing.
 *
 * Magento's own total_paid already holds the cumulative amount invoiced for these orders.
 */
class BackfillPartialCapturedAmount implements DataPatchInterface
{
    private const PARTIALLY_CAPTURED_STATE = 'PARTIALLY_CAPTURED';

    private ModuleDataSetupInterface $moduleDataSetup;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup)
    {
        $this->moduleDataSetup = $moduleDataSetup;
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $this->moduleDataSetup->startSetup();

        $ngeniusTable = $this->moduleDataSetup->getTable('ngenius_networkinternational_sales_order');
        $orderTable   = $this->moduleDataSetup->getTable('sales_order');

        if ($connection->isTableExists($ngeniusTable) && $connection->isTableExists($orderTable)) {
            $connection->query(
                "UPDATE {$ngeniusTable} AS n
                 INNER JOIN {$orderTable} AS o ON o.entity_id = n.entity_id
                 SET n.captured_amt = o.total_paid
                 WHERE n.state = :state
                   AND o.total_paid > n.captured_amt",
                ['state' => self::PARTIALLY_CAPTURED_STATE]
            );
        }

        $this->moduleDataSetup->endSetup();

        return $this;
    }
}
