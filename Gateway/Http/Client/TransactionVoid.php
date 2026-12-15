<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\Message\ManagerInterface;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Model\CoreFactory;
use NetworkInternational\NGenius\Model\ResourceModel\Core\CollectionFactory;

/*
 * Class TransactionVoid
 */

class TransactionVoid extends PaymentTransaction
{
    /**
     * @var CollectionFactory $collectionFactory Factory for creating Core collection instances.
     */
    private CollectionFactory $collectionFactory;
    private OrderFactory $orderFactory;
    private Builder $transactionBuilder;

    public function __construct(
        Logger $logger,
        Session $checkoutSession,
        ManagerInterface $messageManager,
        OrderFactory $orderFactory,
        Builder $transactionBuilder,
        Config $config,
        StoreManagerInterface $storeManager,
        CoreFactory $coreFactory,
        OrderRepositoryInterface $orderRepository,
        CollectionFactory $collectionFactory,
    ) {
        $this->orderFactory       = $orderFactory;
        $this->transactionBuilder = $transactionBuilder;
        $this->collectionFactory  = $collectionFactory;
        parent::__construct(
            $logger,
            $checkoutSession,
            $messageManager,
            $config,
            $storeManager,
            $coreFactory,
            $orderRepository
        );
    }

    /**
     * Processing of API request body
     *
     *
     */
    protected function preProcess(array $data): string
    {
        return json_encode($data);
    }

    /**
     * Processing of API response
     *
     *
     * @throws Exception
     */
    protected function postProcess(string $responseEnc): array
    {
        $response = json_decode($responseEnc, true);

        if (isset($response['errors']) && is_array($response['errors'])) {
            return [];
        } else {
            $collection = $this->collectionFactory->create()
                ->addFieldToFilter('reference', $response['orderReference']);

            $orderItem = $collection->getFirstItem();

            $state        = isset($response['state']) ? $response['state'] : '';
            $order_status = ($state == 'REVERSED') ? $this->orderStatus[9]['status'] : '';

            $orderItem->setState($state);
            $orderItem->setStatus($order_status);
            $orderItem->save();

            $trans = $this->transactionBuilder;

            $order   = $this->orderFactory->create()->loadByIncrementId($orderItem->getData('order_id'));
            $payment = $order->getPayment();
            $payment->setAdditionalInformation(['voidResponse' => $responseEnc]);
            $payment->setAmountAuthorized(0.00);

            $transaction = $trans->setPayment($payment)
                ->setOrder($order)
                ->setFailSafe(true)
                ->build(TransactionInterface::TYPE_VOID);

            $message = __('The authorised amount has been voided');
            $payment->addTransactionCommentsToOrder($transaction, $message);
            $payment->save();

            $order->setStatus('ngenius_auth_reversed');
            $order->setState(Order::STATE_CLOSED);
            $order->setShouldCloseParentTransaction(true);
            $this->orderRepository->save($order);
        }

        return [];
    }
}
