<?php

namespace NetworkInternational\NGenius\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Earlier releases stored the API key as plain text. The key is now encrypted when it is saved,
 * so this encrypts the values that are already stored, in every scope.
 *
 * Values that are already encrypted are left alone, so the patch is safe to run more than once.
 */
class EncryptApiKey implements DataPatchInterface
{
    private const API_KEY_PATH = 'payment/ngeniusonline/api_key';

    private const ENCRYPTED_VALUE_PATTERN = '/^\d+:\d+:/';

    private ModuleDataSetupInterface $moduleDataSetup;

    private EncryptorInterface $encryptor;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EncryptorInterface $encryptor)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor       = $encryptor;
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

        $configTable = $this->moduleDataSetup->getTable('core_config_data');

        if ($connection->isTableExists($configTable)) {
            $select = $connection->select()
                ->from($configTable, ['config_id', 'value'])
                ->where('path = ?', self::API_KEY_PATH);

            foreach ($connection->fetchAll($select) as $row) {
                $value = (string)($row['value'] ?? '');

                if ($value === '' || preg_match(self::ENCRYPTED_VALUE_PATTERN, $value) === 1) {
                    continue;
                }

                $connection->update(
                    $configTable,
                    ['value' => $this->encryptor->encrypt($value)],
                    ['config_id = ?' => (int)$row['config_id']]
                );
            }
        }

        $this->moduleDataSetup->endSetup();

        return $this;
    }
}
