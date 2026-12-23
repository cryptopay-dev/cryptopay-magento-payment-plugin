<?php

namespace Cryptopay\PaymentGateway\Model\Api;

use Cryptopay\PaymentGateway\Api\UpdateStatusOrderInterface;
use Cryptopay\PaymentGateway\Model\OrderManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Webapi\Rest\Request;

class UpdateStatusOrder implements UpdateStatusOrderInterface
{

    /** @var OrderRepositoryInterface */
    private $_orderRepository;

    /** @var Request */
    protected $_request;

    /** @var OrderManager */
    private $_orderManager;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        Request                  $request,
        OrderManager             $orderManager
    )
    {
        $this->_orderRepository = $orderRepository;
        $this->_request = $request;
        $this->_orderManager = $orderManager;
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

        if (!$this->validateWebhook($request, $signature)) {
            throw new WebapiException(__('Webhook validation failed.'), 0, WebapiException::HTTP_FORBIDDEN);
        }

        try {
            $body = json_decode($request, true);

            if (!isset($body['type']) || $body['type'] !== 'Invoice') {
                return 'It is not Invoice';
            }

            if (!isset($body['data']['custom_id'], $body['data']['status'])) {
                return 'Order not found';
            }

            $data = $body['data'];
            $order = $this->findOrder($data['custom_id']);
            if (!$order) {
                return 'Order not found';
            }

            return $this->updateOrderStatus($order, $data);
        } catch (\Exception $e) {
            // Not 200, so that a failed update is visible in the callback history
            throw new WebapiException(__('Webhook receive error.'), 0, WebapiException::HTTP_INTERNAL_ERROR);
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
                if (!$this->_orderManager->isProcessed($order)) {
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
        $order->setStatus($this->_orderManager->getStatus($order, OrderManager::STATUS_FAILED))->save();
    }

    /**
     * Validate the webhook request
     */
    private function validateWebhook($body, $signature)
    {
        $callbackSecret = $this->_orderManager->getCallbackSecret();
        if (trim($callbackSecret) === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $body, $callbackSecret);
        return hash_equals($expected, (string) $signature);
    }

    /**
     * @return \Magento\Sales\Api\Data\OrderInterface|null
     */
    private function findOrder($customId)
    {
        $orderId = $this->_orderManager->getOrderId($customId);
        if (!$orderId) {
            return null;
        }

        try {
            $order = $this->_orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return $this->_orderManager->isCryptopayOrder($order)
            && $this->_orderManager->isCustomIdValid($order, $customId) ? $order : null;
    }
}
