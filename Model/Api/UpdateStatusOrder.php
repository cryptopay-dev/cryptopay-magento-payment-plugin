<?php

namespace Cryptopay\PaymentGateway\Model\Api;

use Cryptopay\PaymentGateway\Api\UpdateStatusOrderInterface;
use Cryptopay\PaymentGateway\Model\OrderManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Webapi\Rest\Request;
use Psr\Log\LoggerInterface;

class UpdateStatusOrder implements UpdateStatusOrderInterface
{

    /** @var OrderRepositoryInterface */
    private $_orderRepository;

    /** @var Request */
    protected $_request;

    /** @var OrderManager */
    private $_orderManager;

    /** @var LoggerInterface */
    private $_logger;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        Request                  $request,
        OrderManager             $orderManager,
        LoggerInterface          $logger
    )
    {
        $this->_orderRepository = $orderRepository;
        $this->_request = $request;
        $this->_orderManager = $orderManager;
        $this->_logger = $logger;
    }

    /**
     * Postback Cryptopay
     * @return string
     * @throws WebapiException
     */
    public function doUpdate()
    {
        $request = file_get_contents('php://input');
        $signature = $_SERVER['HTTP_X_CRYPTOPAY_SIGNATURE'] ?? '';
        $body = json_decode($request, true);
        $orderId = $this->_orderManager->getOrderId($body['data']['custom_id'] ?? null);
        $isLocked = false;

        try {
            if ($orderId) {
                $isLocked = $this->_orderManager->lock($orderId);
                if (!$isLocked) {
                    throw new \RuntimeException('The order is being updated by another request');
                }
            }

            // The order is needed before the check: every store may have its own secret
            $order = $orderId ? $this->loadOrder($orderId) : null;
            if (!$this->validateWebhook($request, $signature, $order ? $order->getStoreId() : null)) {
                throw new WebapiException(__('Webhook validation failed.'), 0, WebapiException::HTTP_FORBIDDEN);
            }

            if (!isset($body['type']) || $body['type'] !== 'Invoice') {
                return 'It is not Invoice';
            }

            if (!$order || !isset($body['data']['status']) || !$this->isOwnOrder($order, $body['data']['custom_id'])) {
                return 'Order not found';
            }

            return $this->updateOrderStatus($order, $body['data']);
        } catch (WebapiException $e) {
            throw $e;
        } catch (\Exception $e) {
            // The message is not logged: a database error may contain customer data
            $this->_logger->error(sprintf(
                'Cryptopay callback error: order %s, %s at %s:%d',
                $orderId ?: '-',
                get_class($e),
                $e->getFile(),
                $e->getLine()
            ));
            // Not 200, so that a failed update is visible in the callback history
            throw new WebapiException(__('Webhook receive error.'), 0, WebapiException::HTTP_INTERNAL_ERROR);
        } finally {
            if ($isLocked) {
                $this->_orderManager->unlock($orderId);
            }
        }
    }

    public function updateOrderStatus($order, $data)
    {
        $isOverpaid = isset($data['status_context']) && $data['status_context'] === 'overpaid';

        if ($data['status'] === 'completed' || $data['status'] === 'unresolved' && $isOverpaid) {
            if (!$this->validateAmount($order, $data)) {
                $this->rejectAmount($order, $data);
                return 'invalid amount';
            }
            // A repeated callback must not roll back an order that is already being processed
            if (!$this->_orderManager->isPaid($order)) {
                $order->getPayment()->setAdditionalInformation(OrderManager::PAID_KEY, true);
                if ($order->isCanceled()) {
                    // Magento cancels unpaid orders itself, the products may already be sold to somebody else
                    $order->addCommentToStatusHistory(
                        (string) __('Cryptopay: the order was paid after it had been cancelled, check it manually')
                    );
                } elseif (!$this->_orderManager->isProcessed($order)) {
                    $order->setStatus($this->_orderManager->getStatus($order, OrderManager::STATUS_COMPLETED));
                }
                $order->save();
            }
            return 'success';
        }

        if ($data['status'] === 'refunded') {
            $this->setFailedStatus($order);
            return 'success';
        }

        if ($data['status'] === 'cancelled' || $data['status'] === 'unresolved') {
            if ($this->_orderManager->isPending($order)) {
                $this->setFailedStatus($order);
            }
            return 'success';
        }

        // "new" needs no action: the order gets the pending status before the redirect to Cryptopay
        return 'ignored';
    }

    /**
     * The invoice amount comes from the buyer's browser, so it must be compared with the order
     */
    private function validateAmount($order, $data)
    {
        if (!isset($data['price_amount'], $data['price_currency']) || !is_numeric($data['price_amount'])) {
            return false;
        }

        return $order->getOrderCurrencyCode() === $data['price_currency']
            && (float) $order->getGrandTotal() <= (float) $data['price_amount'] + 0.000001;
    }

    private function rejectAmount($order, $data)
    {
        if ($this->_orderManager->isPending($order)) {
            $order->setStatus($this->_orderManager->getStatus($order, OrderManager::STATUS_FAILED));
        }

        $amount = isset($data['price_amount']) ? (float) $data['price_amount'] : '-';
        $currency = isset($data['price_currency'])
            ? preg_replace('/[^A-Za-z0-9]/', '', (string) $data['price_currency'])
            : '-';
        $order->addCommentToStatusHistory(
            (string) __('Cryptopay: invoice amount %1 %2 does not match the order, check the payment manually', $amount, $currency)
        );
        $order->save();
    }

    private function setFailedStatus($order)
    {
        if ($order->isCanceled()) {
            return;
        }
        $order->setStatus($this->_orderManager->getStatus($order, OrderManager::STATUS_FAILED))->save();
    }

    /**
     * Validate the webhook request
     */
    private function validateWebhook($body, $signature, $storeId)
    {
        $callbackSecret = $this->_orderManager->getCallbackSecret($storeId);
        if (trim($callbackSecret) === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $body, $callbackSecret);
        return hash_equals($expected, (string) $signature);
    }

    /**
     * @return \Magento\Sales\Api\Data\OrderInterface|null
     */
    private function loadOrder($orderId)
    {
        try {
            return $this->_orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    private function isOwnOrder($order, $customId)
    {
        return $this->_orderManager->isCryptopayOrder($order)
            && $this->_orderManager->isCustomIdValid($order, $customId);
    }
}
