<?php
namespace Cryptopay\PaymentGateway\Controller\Payment;

use Cryptopay\PaymentGateway\Model\OrderManager;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Checkout\Model\Session;

class Cancel extends Action {
    private $checkoutSession;
    private $orderManager;

    public function __construct(
        Context $context,
        Session $checkoutSession,
        OrderManager $orderManager
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->orderManager = $orderManager;
    }

    public function execute()
    {
        $orderId = (int) $this->_request->getParam('order_id');
        if ($orderId && $this->orderManager->lock($orderId)) {
            try {
                $this->cancelOrder($orderId);
            } finally {
                $this->orderManager->unlock($orderId);
            }
        }

        $this->_redirect('checkout/cart');
    }

    private function cancelOrder($orderId)
    {
        // Only the order placed in this browser session can be cancelled
        $order = $this->checkoutSession->getLastRealOrder();
        $isOwnOrder = (int) $order->getId() === $orderId;

        if ($isOwnOrder && $this->orderManager->isCryptopayOrder($order) && !$this->orderManager->isPaid($order)) {
            if ($this->orderManager->isPending($order)) {
                $order->setStatus($this->orderManager->getStatus($order, OrderManager::STATUS_FAILED))->save();
            }
            $this->checkoutSession->restoreQuote();
        }
    }
}
