<?php

namespace NetworkInternational\NGenius\Controller\NGeniusOnline;

use Exception;
use Magento\Framework\DataObject;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Helper\Data;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Validation\ValidationException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Gateway\Http\Client\TransactionFetch;
use NetworkInternational\NGenius\Gateway\Http\TransferFactory;
use NetworkInternational\NGenius\Gateway\Request\TokenRequest;
use NetworkInternational\NGenius\Model\CoreFactory;
use NetworkInternational\NGenius\Service\NgeniusApiService;
use NetworkInternational\NGenius\Service\OrderStatusService;
use NetworkInternational\NGenius\Setup\Patch\Data\DataPatch;
use Ngenius\NgeniusCommon\Processor\ApiProcessor;
use Psr\Log\LoggerInterface;

/**
 * Class Payment
 *
 * Payment Controller responsible for payment post processing
 */
class Payment implements HttpGetActionInterface
{
    /**
     * N-Genius states
     */
    public const NGENIUS_STARTED    = 'STARTED';
    public const NGENIUS_PENDING    = 'PENDING';
    public const NGENIUS_AWAIT3DS   = 'AWAIT3DS';
    public const NGENIUS_AWAIT_3DS  = 'AWAIT_3DS';
    public const NGENIUS_CANCELLED  = 'CANCELLED';
    public const NGENIUS_AUTHORISED = 'AUTHORISED';
    public const NGENIUS_PURCHASED  = 'PURCHASED';
    public const NGENIUS_CAPTURED   = 'CAPTURED';
    public const NGENIUS_PARTIALLY_CAPTURED = 'PARTIALLY_CAPTURED';
    public const NGENIUS_FAILED     = 'FAILED';
    public const NGENIUS_VOIDED     = 'VOIDED';

    public const NGENIUS_EMBEDED = "_embedded";
    protected Config $config;

    protected TokenRequest $tokenRequest;

    protected StoreManagerInterface $storeManager;

    protected TransferFactory $transferFactory;

    protected TransactionFetch $transaction;

    protected CoreFactory $coreFactory;

    protected BuilderInterface $transactionBuilder;

    protected ResultFactory $resultRedirect;

    /**
     * @var error flag
     */
    protected ?string $error = null;

    protected InvoiceService $invoiceService;

    protected TransactionFactory $transactionFactory;

    protected InvoiceSender $invoiceSender;

    /**
     * @var DataPatch::getStatuses()
     */
    protected array $orderStatus;

    protected ?string $ngeniusState;

    protected OrderSender $orderSender;

    protected OrderFactory $orderFactory;

    protected LoggerInterface $logger;

    protected Session $checkoutSession;

    /**
     *
     * @var ProductRepository
     */
    protected ProductRepository $productRepository;

    protected RequestInterface $request;

    protected PageFactory $pageFactory;
    protected SerializerInterface $serializer;
    protected ManagerInterface $messageManager;
    protected Data $checkoutHelper;
    protected OrderRepositoryInterface $orderRepository;
    private string $errorMessage = 'There is an error with the payment';

    private OrderStatusService $orderStatusService;
    private NgeniusApiService $ngeniusApiService;

    /**
     * Payment constructor.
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
        OrderStatusService $orderStatusService,
        NgeniusApiService $ngeniusApiService
    ) {
        $this->request            = $request;
        $this->checkoutHelper     = $checkoutHelper;
        $this->pageFactory        = $pageFactory;
        $this->messageManager     = $messageManager;
        $this->config             = $config;
        $this->tokenRequest       = $tokenRequest;
        $this->storeManager       = $storeManager;
        $this->transferFactory    = $transferFactory;
        $this->transaction        = $transaction;
        $this->coreFactory        = $coreFactory;
        $this->transactionBuilder = $transactionBuilder;
        $this->resultRedirect     = $resultRedirect;
        $this->invoiceService     = $invoiceService;
        $this->transactionFactory = $transactionFactory;
        $this->invoiceSender      = $invoiceSender;
        $this->orderSender        = $orderSender;
        $this->orderFactory       = $orderFactory;
        $this->logger             = $logger;
        $this->orderStatus        = DataPatch::getStatuses();
        $this->checkoutSession    = $checkoutSession;
        $this->serializer         = $serializer;
        $this->orderRepository    = $orderRepository;
        $this->orderStatusService = $orderStatusService;
        $this->ngeniusApiService  = $ngeniusApiService;
    }

    /**
     * Default execute function.
     */
    public function execute(): mixed
    {
        $resultRedirectFactory = $this->resultRedirect->create(ResultFactory::TYPE_REDIRECT);

        $storeId = $this->storeManager->getStore()->getId();

        if ($this->config->isDebugCron($storeId)) {
            $this->messageManager->addErrorMessage(
                __(
                    'This is a cron debugging test, the order is still in pending.'
                )
            );

            return $resultRedirectFactory->setPath('checkout/onepage/success');
        }

        $orderRef = $this->request->getParam('ref');

        $orderItems = $this->fetchOrder('reference', $orderRef);
        if ($orderItems !== []) {
            $orderItem = reset($orderItems);

            $order = $this->orderFactory->create()->loadByIncrementId((string)($orderItem['order_id'] ?? ''));

            // The order was closed (by the cron or by the shopper) before this return: it must
            // not be shown as successful and must not be reopened
            if ($order->getId() && $this->isClosedWithoutPayment($order)) {
                $this->handleReturnForClosedOrder($order, (string)$orderRef, (int)$storeId);

                return $resultRedirectFactory->setPath('checkout/cart');
            }

            // A payment that was still in progress on an earlier return is checked again
            $wasPending = in_array(
                (string)($orderItem['state'] ?? ''),
                [self::NGENIUS_STARTED, self::NGENIUS_AWAIT3DS, self::NGENIUS_AWAIT_3DS, self::NGENIUS_PENDING],
                true
            );

            if (!empty($orderItem['payment_id']) && !$wasPending) {
                return $resultRedirectFactory->setPath('checkout/onepage/success');
            }

            if ($orderRef) {
                // No access token (gateway unreachable, timeout or rejected key) is a failed fetch:
                // the order is left as it is for the cron
                $fetchFailed = false;
                try {
                    $result = $this->ngeniusApiService->getResponseAPI($orderRef, $storeId);
                } catch (LocalizedException $e) {
                    $this->logger->info(
                        'N-GENIUS: could not fetch the payment for reference ' . $orderRef . ': ' . $e->getMessage()
                    );
                    $result      = false;
                    $fetchFailed = true;
                }

                $embedded = self::NGENIUS_EMBEDED;
                if ($result && isset($result[$embedded]['payment']) && is_array($result[$embedded]['payment'])) {
                    $action = $result['action'] ?? '';

                    $apiProcessor = new ApiProcessor($result);

                    $ngeniusState = $this->ngeniusApiService->getNgeniusState();
                    $apiProcessor->processPaymentAction($action, $ngeniusState);

                    $orderItemObject = new DataObject($orderItem);
                    $this->orderStatusService->setNgeniusState($ngeniusState);
                    $this->orderStatusService->processOrder($apiProcessor, $orderItemObject, $action);
                }
                if ($fetchFailed
                    || $this->ngeniusApiService->getIsError()
                    || $this->orderStatusService->getIsError()
                ) {
                    $this->messageManager->addErrorMessage(
                        __(
                            'Failed! There is an issue with your payment transaction. '
                            . $this->errorMessage
                        )
                    );

                    return $resultRedirectFactory->setPath('checkout/cart');
                } else {
                    return $resultRedirectFactory->setPath('checkout/onepage/success');
                }
            } else {
                return $resultRedirectFactory->setPath('checkout');
            }
        }
        return $resultRedirectFactory->setPath('checkout');
    }

    /**
     * Whether the order was cancelled or closed without any payment being recorded on it.
     */
    private function isClosedWithoutPayment(Order $order): bool
    {
        if ($order->isCanceled()) {
            return true;
        }

        $storeId = (int)$order->getStoreId();

        // A new order waiting for its payment is never treated as closed, whatever state the
        // store has chosen for failed orders
        if ($order->getState() === (string)$this->config->getValue(Config::INITIAL_ORDER_STATUS, $storeId)) {
            return false;
        }

        $closedStates = array_filter([Order::STATE_CLOSED, $this->config->getCustomFailedOrderState($storeId)]);

        return (float)$order->getTotalPaid() <= 0
            && (float)$order->getTotalRefunded() <= 0
            && in_array($order->getState(), $closedStates, true);
    }

    /**
     * A shopper has come back from the payment page for an order that is already closed. A
     * closed order cannot be reopened, so a payment that went through is flagged for the merchant.
     */
    private function handleReturnForClosedOrder(Order $order, string $orderRef, int $storeId): void
    {
        $paymentState = '';

        try {
            $result = $orderRef !== '' ? $this->ngeniusApiService->getResponseAPI($orderRef, $storeId) : false;
            if (is_array($result)) {
                $paymentState = (string)($result[self::NGENIUS_EMBEDED]['payment'][0]['state'] ?? '');
            }
        } catch (\Throwable $e) {
            $this->logger->info(
                'N-GENIUS: could not check the payment state for closed order '
                . $order->getIncrementId() . ': ' . $e->getMessage()
            );
        }

        if (in_array($paymentState, ApiProcessor::NGENIUS_STATES_SUCCESS, true)) {
            $this->logger->warning(
                sprintf(
                    'N-GENIUS: payment state %s received for order %s (reference %s) after the order was closed',
                    $paymentState,
                    $order->getIncrementId(),
                    $orderRef
                )
            );
            $order->addCommentToStatusHistory(
                __(
                    'N-Genius reports payment state %1 after this order was closed. Manual action is needed: '
                    . 'refund or reverse the payment in the N-Genius portal, or create a new order for it.',
                    $paymentState
                )
            );
            $this->orderRepository->save($order);

            $this->messageManager->addErrorMessage(
                __(
                    'Your payment was received, but order %1 had already been closed. '
                    . 'Please contact us and quote this order number.',
                    $order->getIncrementId()
                )
            );

            return;
        }

        $this->messageManager->addErrorMessage(
            __('This order has been closed and was not paid. Please place your order again.')
        );
    }

    /**
     * Fetch order details.
     *
     *
     */
    public function fetchOrder(string $key, string $value): array
    {
        $connection = $this->coreFactory->create()->getResource()->getConnection();
        $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');

        $select = $connection->select()
            ->from($tableName)
            ->where($key . ' = ?', $value);

        return $connection->fetchAll($select);
    }

    /**
     * Get payment id from payment response
     *
     *
     * @return false|string
     */
    public function getPaymentId(array $paymentResult): bool|string
    {
        if (isset($paymentResult['_id'])) {
            $paymentIdArr = explode(':', $paymentResult['_id']);
            return end($paymentIdArr);
        }

        return "";
    }

    /**
     * Cron Task.
     */
    public function cronTask(): void
    {
        $connection = $this->coreFactory->create()->getResource()->getConnection();
        $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');

        $startedOrdersSelect = $connection->select()
            ->from($tableName)
            ->where(
                'state IN (?)',
                [
                    self::NGENIUS_STARTED,
                    self::NGENIUS_AWAIT3DS,
                    self::NGENIUS_AWAIT_3DS,
                    self::NGENIUS_PENDING,
                ]
            )
            ->where('created_at <= ?', date('Y-m-d H:i:s', strtotime('-1 hour')))
            // Unfinished payments are handed back to a later run, so take the least recently
            // checked first (never-checked rows have NULL and sort first)
            ->order('last_reconciled_at ASC')
            ->order('nid ASC');

        $orderRows = $connection->fetchAll($startedOrdersSelect);

        // Kept apart from pending orders: these must not get the one-shot 'cron' marker and
        // must not use up the pending orders' per-run batch
        $partiallyCapturedSelect = $connection->select()
            ->from($tableName)
            ->where('state = ?', self::NGENIUS_PARTIALLY_CAPTURED)
            ->where('created_at <= ?', date('Y-m-d H:i:s', strtotime('-1 hour')))
            // Least recently reconciled first (never-reconciled rows have NULL and sort first),
            // so the per-run batch rotates through every order instead of the newest few
            ->order('last_reconciled_at ASC')
            ->order('nid ASC');

        $partiallyCapturedRows = $connection->fetchAll($partiallyCapturedSelect);

        $pblOrdersSelect = $connection->select()
            ->from($tableName)
            ->where('state = ?', $this->orderStatusService->getDefaultPBLState())
            ->where('created_at <= ?', date('Y-m-d H:i:s', strtotime('-1 hour')))
            ->order('nid DESC');

        $pblOrderRows = $connection->fetchAll($pblOrdersSelect);

        $orderItems    = array_map(fn($row) => new \Magento\Framework\DataObject($row), $orderRows);
        $pblOrderItems = array_map(fn($row) => new \Magento\Framework\DataObject($row), $pblOrderRows);

        if ($orderItems !== []) {
            $this->logger->info("N-GENIUS: Found " . count($orderItems) . " unprocessed normal order(s)");
            $this->orderStatusService->processNormalOrders($orderItems);
        } else {
            $this->logger->info("N-GENIUS: No normal orders found for cron");
        }

        if ($partiallyCapturedRows !== []) {
            $this->logger->info(
                "N-GENIUS: Found " . count($partiallyCapturedRows) . " partially captured order(s) to reconcile"
            );
            $this->orderStatusService->processPartiallyCapturedOrders($partiallyCapturedRows);
        } else {
            $this->logger->info("N-GENIUS: No partially captured orders found for cron");
        }

        if ($pblOrderItems !== []) {
            $this->logger->info("N-GENIUS: Found " . count($pblOrderItems) . " unprocessed PBL order(s)");
            $this->orderStatusService->processPBLOrders($pblOrderItems);
        } else {
            $this->logger->info("N-GENIUS: No PBL orders found for cron");
        }
    }
}
