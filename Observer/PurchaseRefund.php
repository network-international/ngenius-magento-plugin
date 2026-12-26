<?php

namespace NetworkInternational\NGenius\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Model\CoreFactory;

class PurchaseRefund implements ObserverInterface
{
    private CoreFactory $coreFactory;
    private Config $config;
    private StoreManagerInterface $storeManager;

    public function __construct(
        CoreFactory $coreFactory,
        Config $config,
        StoreManagerInterface $storeManager
    ) {
        $this->coreFactory  = $coreFactory;
        $this->config       = $config;
        $this->storeManager = $storeManager;
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $data       = $observer->getData();
        $creditMemo = $data['creditmemo'];
        $order      = $creditMemo->getOrder();

        if ($order->getPayment()->getMethodInstance()->getCode() !== Config::CODE) {
            return;
        }

        // An offline credit memo does not go to the gateway, so there is nothing to mirror. The
        // credit memo itself is always left exactly as the merchant created it.
        if (!$creditMemo->getDoTransaction()) {
            return;
        }

        $collection = $this->coreFactory->create()
            ->getCollection()
            ->addFieldToFilter('order_id', $order->getIncrementId());

        $orderItem = $collection->getFirstItem();
        $storeId   = $this->storeManager->getStore()->getId();

        if ($orderItem->getId() && $this->config->getIsNgeniusRefundStatus($storeId)) {
            $itemStatus = (string)$orderItem->getData('status');
            $itemState  = (string)$orderItem->getData('state');

            if ($itemState !== '' && $itemStatus !== '') {
                $order->setState($itemState);
                $order->setStatus($itemStatus);
            }
        }
        $order->save();
    }
}
