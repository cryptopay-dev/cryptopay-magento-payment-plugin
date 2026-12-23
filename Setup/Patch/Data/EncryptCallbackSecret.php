<?php

namespace Cryptopay\PaymentGateway\Setup\Patch\Data;

use Cryptopay\PaymentGateway\Model\OrderManager;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Version 1.0.0 stored the callback secret as plain text
 */
class EncryptCallbackSecret implements DataPatchInterface
{
    /** @var ModuleDataSetupInterface */
    private $moduleDataSetup;

    /** @var EncryptorInterface */
    private $encryptor;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EncryptorInterface $encryptor)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');
        $select = $connection->select()
            ->from($table, ['config_id', 'value'])
            ->where('path = ?', OrderManager::CALLBACK_SECRET_PATH);

        foreach ($connection->fetchPairs($select) as $configId => $value) {
            if ((string) $value === '' || OrderManager::isEncrypted($value)) {
                continue;
            }
            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => $configId]
            );
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
