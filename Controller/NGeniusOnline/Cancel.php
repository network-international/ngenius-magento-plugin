<?php

namespace NetworkInternational\NGenius\Controller\NGeniusOnline;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Service\NgeniusApiService;
use Psr\Log\LoggerInterface;

/**
 * Closes the unpaid order when the customer clicks "Continue Shopping" on the payment page.
 */
class Cancel implements HttpGetActionInterface
{
    /**
     * Gateway payment states in which the shopper has not started paying
     */
    private const UNPAID_GATEWAY_STATES = ['', 'STARTED'];

    public function __construct(
        private ResultFactory $resultFactory,
        private Session $checkoutSession,
        private OrderRepositoryInterface $orderRepository,
        private CartRepositoryInterface $quoteRepository,
        private ResourceConnection $resourceConnection,
        private Config $config,
        private RequestInterface $request,
        private NgeniusApiService $ngeniusApiService,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $order = $this->checkoutSession->getLastRealOrder();

        if ($this->isCancelTokenValid($order)
            && $order->getId()
            && $order->getPayment()->getMethod() === Config::CODE
            && $this->isNewOrder($order)
            && $this->isUnpaidAtGateway($order)
        ) {
            $connection = $this->resourceConnection->getConnection();

            // Matches only while no payment exists, so a paid order is never closed
            $unpaid = $connection->update(
                $connection->getTableName('ngenius_networkinternational_sales_order'),
                ['state' => 'CANCELLED'],
                ['order_id = ?' => $order->getIncrementId(), "payment_id = ''"]
            );

            if ($unpaid) {
                $storeId = (int)$order->getStoreId();
                $state   = $this->config->getCustomFailedOrderState($storeId) ?: Order::STATE_CLOSED;
                $status  = $this->config->getCustomFailedOrderStatus($storeId) ?: Order::STATE_CLOSED;

                $order->registerCancellation()->setState($state)->setStatus($status);
                $order->addCommentToStatusHistory(__('Customer returned from the payment page without paying.'));
                $this->orderRepository->save($order);

                $quote = $this->quoteRepository->get($order->getQuoteId());
                $quote->setIsActive(1)->setReservedOrderId(null);
                $this->quoteRepository->save($quote);
                $this->checkoutSession->replaceQuote($quote)->unsLastRealOrderId();

                $this->checkoutSession->unsNgeniusCancelToken();
                $this->checkoutSession->unsNgeniusCancelOrderId();
            }
        }

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('checkout/cart');
    }

    /**
     * The cancel link carries a token issued to this shopper's session for this order. A request
     * without it, such as a link followed from another site, must not change anything.
     */
    private function isCancelTokenValid(Order $order): bool
    {
        $expected = (string)$this->checkoutSession->getNgeniusCancelToken();
        $token    = (string)$this->request->getParam('token');

        return $expected !== ''
            && hash_equals($expected, $token)
            && (string)$this->checkoutSession->getNgeniusCancelOrderId() === (string)$order->getIncrementId();
    }

    /**
     * Whether the order is still waiting for its payment. An order placed at the checkout waits in
     * payment review whatever "Status of new order" is set to, so both are accepted.
     */
    private function isNewOrder(Order $order): bool
    {
        $newStates = [
            Order::STATE_PAYMENT_REVIEW,
            $this->config->getInitialOrderStatus((int)$order->getStoreId()),
        ];

        return in_array($order->getState(), $newStates, true);
    }

    /**
     * Asks the gateway for the current payment state, so an order that is being paid, or has been
     * paid, in another tab is never closed. When the state cannot be confirmed the order is left
     * for the reconciliation cron.
     */
    private function isUnpaidAtGateway(Order $order): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($connection->getTableName('ngenius_networkinternational_sales_order'), ['reference'])
            ->where('order_id = ?', $order->getIncrementId())
            ->where("payment_id = ''")
            ->limit(1);

        $reference = (string)$connection->fetchOne($select);
        if ($reference === '') {
            return false;
        }

        try {
            $result = $this->ngeniusApiService->getResponseAPI($reference, (int)$order->getStoreId());
        } catch (\Throwable $e) {
            $this->logger->info(
                'N-GENIUS: could not confirm the payment state before closing order '
                . $order->getIncrementId() . ': ' . $e->getMessage()
            );

            return false;
        }

        if (!is_array($result) || !isset($result['reference'])) {
            $this->logger->info(
                'N-GENIUS: could not confirm the payment state before closing order ' . $order->getIncrementId()
            );

            return false;
        }

        $state = (string)($result[NgeniusApiService::NGENIUS_EMBEDED]['payment'][0]['state'] ?? '');

        return in_array($state, self::UNPAID_GATEWAY_STATES, true);
    }
}
