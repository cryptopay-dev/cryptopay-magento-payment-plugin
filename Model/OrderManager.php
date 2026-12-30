<?php

namespace Cryptopay\PaymentGateway\Model;

use Cryptopay\PaymentGateway\Model\Payment\Cryptopaymethod;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;

/**
 * Rules shared by the callback, the redirect to Cryptopay and the cancel page
 */
class OrderManager
{
    const CUSTOM_ID_PREFIX = 'magento_order_';

    const STATUS_PENDING = 'status_pending';
    const STATUS_COMPLETED = 'status_completed';
    const STATUS_FAILED = 'status_failed';

    const CALLBACK_SECRET_PATH = 'payment/cryptopay_paymentgateway/callback_secret';

    const CUSTOM_ID_KEY = 'cryptopay_custom_id';
    const PAID_KEY = 'cryptopay_paid';

    const LOCK_PREFIX = 'cryptopay_order_';
    const LOCK_TIMEOUT = 10;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var EncryptorInterface */
    private $encryptor;

    /** @var LockManagerInterface */
    private $lockManager;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        LockManagerInterface $lockManager
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->lockManager = $lockManager;
    }

    /**
     * Two callbacks may come at the same moment. The order must be read after the lock is taken,
     * then the second request sees the changes made by the first one.
     */
    public function lock($orderId)
    {
        return $this->lockManager->lock(self::LOCK_PREFIX . (int) $orderId, self::LOCK_TIMEOUT);
    }

    public function unlock($orderId)
    {
        $this->lockManager->unlock(self::LOCK_PREFIX . (int) $orderId);
    }

    /**
     * The secret may still be stored as plain text: set by an environment variable or not encrypted yet
     */
    public function getCallbackSecret($storeId = null)
    {
        $secret = (string) $this->scopeConfig->getValue(
            self::CALLBACK_SECRET_PATH,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return self::isEncrypted($secret) ? (string) $this->encryptor->decrypt($secret) : $secret;
    }

    /**
     * Magento stores encrypted values as "key version:cipher version:data"
     */
    public static function isEncrypted($value)
    {
        return preg_match('/^\d+:\d+:.+$/sD', (string) $value) === 1;
    }

    /**
     * The order id alone can be guessed, so custom_id also has a token.
     * The protect code itself must not be sent: it gives access to the guest order page.
     */
    public function createCustomId($order)
    {
        $id = $order->getId();
        $token = substr(hash_hmac('sha256', 'cryptopay_' . $id, (string) $order->getProtectCode()), 0, 32);

        return self::CUSTOM_ID_PREFIX . $id . '_' . $token;
    }

    /**
     * @return int|null
     */
    public function getOrderId($customId)
    {
        $pattern = '/^' . self::CUSTOM_ID_PREFIX . '([1-9][0-9]{0,9})(?:_[0-9a-f]{32})?$/D';
        if (!is_string($customId) || !preg_match($pattern, $customId, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    public function isCustomIdValid($order, $customId)
    {
        $expected = $order->getPayment()->getAdditionalInformation(self::CUSTOM_ID_KEY);
        if (!$expected) {
            // The order was sent to Cryptopay by version 1.0.0, without a token
            $expected = self::CUSTOM_ID_PREFIX . $order->getId();
        }

        return hash_equals((string) $expected, (string) $customId);
    }

    public function isCryptopayOrder($order)
    {
        return $order->getId()
            && $order->getPayment()
            && $order->getPayment()->getMethod() === Cryptopaymethod::CODE;
    }

    public function isPending($order)
    {
        return $order->getStatus() === $this->getStatus($order, self::STATUS_PENDING);
    }

    /**
     * A new order may have any status before the first redirect, after it only a pending order can be paid
     */
    public function canRedirect($order)
    {
        if ($this->isPaid($order) || $this->isProcessed($order) || $order->hasInvoices()
            || $order->getState() === Order::STATE_CANCELED) {
            return false;
        }

        return !$order->getPayment()->getAdditionalInformation(self::CUSTOM_ID_KEY) || $this->isPending($order);
    }

    /**
     * Orders paid with version 1.0.0 or confirmed by hand do not have the "paid" flag
     */
    public function isProcessed($order)
    {
        return in_array($order->getState(), [Order::STATE_COMPLETE, Order::STATE_CLOSED], true)
            || $order->getStatus() === Order::STATE_COMPLETE
            || $order->hasShipments();
    }

    public function isPaid($order)
    {
        return (bool) $order->getPayment()->getAdditionalInformation(self::PAID_KEY);
    }

    public function getStatus($order, $type)
    {
        return $this->scopeConfig->getValue(
            'payment/' . Cryptopaymethod::CODE . '/' . $type,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );
    }
}
