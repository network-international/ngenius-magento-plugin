<?php

namespace NetworkInternational\NGenius\Observer;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockManagementInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\ObjectManagerInterface;

class ProductSaveAfter implements ObserverInterface
{
    // phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
    // phpcs:disable PSR2.Classes.PropertyDeclaration.Underscore
    protected ObjectManagerInterface $objectManager;
    protected ProductQty $productQty;
    protected \Magento\CatalogInventory\Api\StockManagementInterface $stockManagement;
    /**
     * @var $stockRegistry
     */
    protected \Magento\CatalogInventory\Api\StockRegistryInterface $stockRegistry;
    /**
     *
     * @var $productCollection
     */
    protected \Magento\Catalog\Model\Product $productCollection;
    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    public function __construct(
        \Magento\Framework\ObjectManagerInterface $objectManager,
        \Magento\Checkout\Model\Session $checkoutSession,
        ProductQty $productQty,
        StockManagementInterface $stockManagement,
        StockRegistryInterface $stockRegistry,
        \Magento\Catalog\Model\Product $productCollection
    ) {
        $this->objectManager     = $objectManager;
        $this->checkoutSession   = $checkoutSession;
        $this->productQty        = $productQty;
        $this->stockManagement   = $stockManagement;
        $this->stockRegistry     = $stockRegistry;
        $this->productCollection = $productCollection;
    }

    /**
     * Customer register event handler
     *
     *
     */
    public function execute(Observer $observer): void
    {
        $lastRealOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastRealOrder->getPayment() && $lastRealOrder->getData('state') === 'new' && ($lastRealOrder->getData(
            'status'
        ) === "payment_review")
        ) {
            $this->checkoutSession->restoreQuote();

            //Reset
            foreach ($lastRealOrder->getAllVisibleItems() as $item) {
                $product_id = $this->productCollection->getIdBySku($item->getSku());
                $qty        = $item->getQtyOrdered();
                $this->stockManagement->backItemQty($product_id, $qty, "NULL");
            }
        }
    }
}
