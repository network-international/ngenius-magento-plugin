<?php

namespace NetworkInternational\NGenius\Cron;

use Exception;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Helper\Data;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Controller\NGeniusOnline\Payment;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Gateway\Http\Client\TransactionFetch;
use NetworkInternational\NGenius\Gateway\Http\TransferFactory;
use NetworkInternational\NGenius\Gateway\Request\TokenRequest;
use NetworkInternational\NGenius\Model\CoreFactory;
use NetworkInternational\NGenius\Service\OrderStatusService;
use Psr\Log\LoggerInterface;
use NetworkInternational\NGenius\Service\NgeniusApiService;

/**
 * Cron Driver
 *
 * Class UpdateOrder
 */
class UpdateOrder
{
    private Payment $ngeniusPaymentTools;

    private State $state;

    private LoggerInterface $logger;

    /**
     * UpdateOrder constructor.
     */
    public function __construct(
        ManagerInterface $messageManager,
        PageFactory $pageFactory,
        RequestInterface $request,
        Data $checkoutHelper,
        Config $config,
        TokenRequest $tokenRequest,
        StoreManagerInterface $storeManager,
        TransferFactory $transferFactory,
        TransactionFetch $transaction,
        CoreFactory $coreFactory,
        BuilderInterface $transactionBuilder,
        ResultFactory $resultRedirect,
        InvoiceService $invoiceService,
        TransactionFactory $transactionFactory,
        InvoiceSender $invoiceSender,
        OrderSender $orderSender,
        OrderFactory $orderFactory,
        LoggerInterface $logger,
        Session $checkoutSession,
        Product $productCollection,
        SerializerInterface $serializer,
        OrderRepositoryInterface $orderRepository,
        State $state,
        OrderStatusService $orderStatusService,
        NgeniusApiService $ngeniusApiService
    ) {
        $this->ngeniusPaymentTools = new Payment(
            $messageManager,
            $pageFactory,
            $request,
            $checkoutHelper,
            $config,
            $tokenRequest,
            $storeManager,
            $transferFactory,
            $transaction,
            $coreFactory,
            $transactionBuilder,
            $resultRedirect,
            $invoiceService,
            $transactionFactory,
            $invoiceSender,
            $orderSender,
            $orderFactory,
            $logger,
            $checkoutSession,
            $productCollection,
            $serializer,
            $orderRepository,
            $orderStatusService,
            $ngeniusApiService
        );
        $this->state               = $state;
        $this->logger              = $logger;
    }

    /**
     * Default execute function.
     *
     * @throws Exception
     */
    public function execute(): void
    {
        $this->state->emulateAreaCode(
            Area::AREA_FRONTEND,
            function () {
                try {
                    $this->logger->info('N-GENIUS cron started');
                    $this->ngeniusPaymentTools->cronTask();
                    $this->logger->info('N-GENIUS cron ended');
                } catch (Exception $ex) {
                    $this->logger->error($ex->getMessage());
                }
            }
        );
    }
}
