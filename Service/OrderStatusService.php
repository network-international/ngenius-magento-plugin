<?php

namespace NetworkInternational\NGenius\Service;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Gateway\Http\Client\TransactionFetch;
use NetworkInternational\NGenius\Gateway\Request\TokenRequest;
use NetworkInternational\NGenius\Model\Email\OrderSender;
use NetworkInternational\NGenius\Setup\Patch\Data\DataPatch;
use Ngenius\NgeniusCommon\Processor\ApiProcessor;
use Ngenius\NgeniusCommon\Processor\TransactionProcessor;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Psr\Log\LoggerInterface;

class OrderStatusService
{
    private const         STATE_PBL_STARTED  = 'PBL_STARTED';
    private const         NGENIUS_EMBEDED    = '_embedded';
    private const         NGENIUS_STARTED    = 'STARTED';
    private const         NGENIUS_AWAIT3DS   = 'AWAIT3DS';
    private const         NGENIUS_AWAIT_3DS  = 'AWAIT_3DS';
    private const         NGENIUS_PENDING    = 'PENDING';
    private const         NGENIUS_CANCELLED  = 'CANCELLED';
    private const         NGENIUS_FAILED     = 'FAILED';
    private const         NGENIUS_AUTHORISED = 'AUTHORISED';
    private const         NGENIUS_CAPTURED   = 'CAPTURED';
    private const         NGENIUS_PURCHASED  = 'PURCHASED';
    private const         NGENIUS_PARTIALLY_CAPTURED = 'PARTIALLY_CAPTURED';
    private const         PARTIAL_CAPTURED_STATUS = 'ngenius_partially_captured';
    private const         PARTIAL_CAPTURE_BATCH_SIZE = 5;
    /**
     * Gateway states in which the shopper may still complete the payment
     */
    private const         NGENIUS_PENDING_STATES = [
        self::NGENIUS_STARTED,
        self::NGENIUS_AWAIT3DS,
        self::NGENIUS_AWAIT_3DS,
        self::NGENIUS_PENDING,
    ];
    /**
     * How long an unfinished payment is left open before the cron closes the order
     */
    private const         PENDING_EXPIRY_HOURS = 24;

    /**
     * @var Config $config Configuration settings for the N-Genius gateway.
     */
    private Config $config;

    /**
     * @var OrderRepositoryInterface $orderRepository Repository for managing orders.
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var LoggerInterface $logger Logger for logging messages and errors.
     */
    private LoggerInterface $logger;

    /**
     * @var OrderFactory $orderFactory Factory for creating order instances.
     */
    private OrderFactory $orderFactory;

    /**
     * @var ResourceConnection $resourceConnection Provides access to the database connection.
     */
    private ResourceConnection $resourceConnection;

    /**
     * @var OrderSender $orderSender Sends order-related emails.
     */
    private OrderSender $orderSender;

    /**
     * @var string|null $ngeniusState Current state of the N-Genius payment process.
     */
    private ?string $ngeniusState = null;

    /**
     * @var InvoiceService $invoiceService Service for managing invoices.
     */
    private InvoiceService $invoiceService;

    /**
     * @var CheckoutSession $checkoutSession Manages the checkout session data.
     */
    private CheckoutSession $checkoutSession;

    /**
     * @var InvoiceSender $invoiceSender Sends invoice-related emails.
     */
    private InvoiceSender $invoiceSender;

    /**
     * @var BuilderInterface $transactionBuilder Builds payment transactions.
     */
    private BuilderInterface $transactionBuilder;

    /**
     * @var TransactionFactory $transactionFactory Factory for creating database transactions.
     */
    private TransactionFactory $transactionFactory;
    /**
     * @var true
     */
    /**
     * @var bool $error Indicates if an error occurred during processing.
     */
    private bool $error;

    /**
     * @var NgeniusApiService $ngeniusApiService Service for interacting with the N-Genius API.
     */
    private NgeniusApiService $ngeniusApiService;

    /**
     * @var ManagerInterface $messageManager Manages system messages for the user interface.
     */
    private ManagerInterface $messageManager;

    /**
     * @var string $errorMessage Stores error messages for logging or display.
     */
    private string $errorMessage;

    /**
     * @var InvoiceRepositoryInterface $invoiceRepository Repository for managing invoice entities.
     */
    private InvoiceRepositoryInterface $invoiceRepository;

    /**
     * @var KsaWalletDataExtractor $ksaWalletDataExtractor Extracts KSA wallet metadata from N-Genius responses.
     */
    private KsaWalletDataExtractor $ksaWalletDataExtractor;

    public function __construct(
        Config $config,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger,
        OrderFactory $orderFactory,
        Curl $curl,
        TokenRequest $tokenRequest,
        TransactionFetch $transaction,
        ResourceConnection $resourceConnection,
        InvoiceSender $invoiceSender,
        CheckoutSession $checkoutSession,
        InvoiceService $invoiceService,
        OrderSender $orderSender,
        BuilderInterface $transactionBuilder,
        TransactionFactory $transactionFactory,
        NgeniusApiService $ngeniusApiService,
        ManagerInterface $messageManager,
        InvoiceRepositoryInterface $invoiceRepository,
        ?KsaWalletDataExtractor $ksaWalletDataExtractor = null,
    ) {
        $this->config             = $config;
        $this->orderRepository    = $orderRepository;
        $this->logger             = $logger;
        $this->orderFactory       = $orderFactory;
        $this->resourceConnection = $resourceConnection;
        $this->invoiceSender      = $invoiceSender;
        $this->checkoutSession    = $checkoutSession;
        $this->invoiceService     = $invoiceService;
        $this->orderSender        = $orderSender;
        $this->transactionBuilder = $transactionBuilder;
        $this->transactionFactory = $transactionFactory;
        $this->ngeniusApiService  = $ngeniusApiService;
        $this->messageManager     = $messageManager;
        $this->invoiceRepository  = $invoiceRepository;
        $this->ksaWalletDataExtractor = $ksaWalletDataExtractor ?? new KsaWalletDataExtractor();
    }

    /**
     * Checks if the payment method for the given order is N-Genius.
     *
     * @param Order $order The order instance to check.
     *
     * @return bool True if the payment method is N-Genius, false otherwise.
     */
    public function isNgeniusPayment(Order $order): bool
    {
        return $order->getPayment() && $order->getPayment()->getMethod() === 'ngeniusonline';
    }

    /**
     * Sets the initial status and state for the given order.
     *
     * @param Order $order The order instance to update.
     */
    public function setInitialStatus(Order $order): void
    {
        $storeId       = $order->getStoreId();
        $initialStatus = $this->config->getInitialOrderStatus($storeId);
        $order->setState($initialStatus);
        $order->setStatus($initialStatus);
        $order->addCommentToStatusHistory(__('N-Genius payment initiated.'));
        $this->orderRepository->save($order);
    }

    /**
     * Retrieves the default status for N-Genius orders.
     *
     * @return string The default order status.
     */
    public function getDefaultStatus(): string
    {
        return DataPatch::getStatuses()[0]['status'];
    }

    /**
     * Retrieves the default state for PBL (Pay By Link) orders.
     *
     * @return string The default PBL state.
     */
    public function getDefaultPBLState(): string
    {
        return self::STATE_PBL_STARTED;
    }

    /**
     * Processes a list of normal orders, updating their state and status.
     * Interacts with the N-Genius API to handle payment processing.
     * Includes logging, error handling, and ensures no more than 5 orders
     * are processed in one execution to avoid timeouts.
     *
     * @param array $orderItems The list of order items to process.
     */
    public function processNormalOrders(array $orderItems): void
    {
        $counter = 0;
        foreach ($orderItems as $row) {
            if ($counter >= 5) {
                $this->logger->info("N-GENIUS: Breaking loop at 5 orders to avoid timeout");
                break;
            }

            $orderItem = is_array($row) ? new DataObject($row) : $row;

            // Kept so the row can be handed back to a later run while the payment is unfinished
            $originalState  = (string)$orderItem->getData('state');
            $originalStatus = (string)$orderItem->getData('status');
            $isFirstRun     = !$orderItem->getData('last_reconciled_at');
            $createdAt      = strtotime((string)$orderItem->getData('created_at'));
            $isExpired      = $createdAt === false
                || $createdAt < strtotime('-' . self::PENDING_EXPIRY_HOURS . ' hours');

            $orderItem->setData('state', 'cron');
            $orderItem->setData('status', 'cron');
            // Direct DB update for state/status
            $connection = $this->resourceConnection->getConnection();
            $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');
            $nid        = null;
            if (method_exists($orderItem, 'getNid')) {
                $nid = $orderItem->getNid();
            }
            if (!$nid && method_exists($orderItem, 'getData')) {
                $nid = $orderItem->getData('nid');
            }
            if (!$nid && property_exists($orderItem, 'nid')) {
                $nid = $orderItem->nid;
            }
            if ($nid) {
                $updateData = [
                    'state'  => 'cron',
                    'status' => 'cron',
                ];
                $where      = $connection->quoteInto('nid = ?', $nid);
                $connection->update($tableName, $updateData, $where);
            } else {
                $this->logger->error("N-GENIUS: processNormalOrders missing nid for direct DB update");
            }

            $orderRef    = (string)($orderItem->getData('reference') ?? $orderItem->getReference());
            $incrementId = (string)($orderItem->getData('order_id') ?? $orderItem->getOrderId());

            if ($incrementId === '' || $incrementId === '0') {
                $this->logger->info("N-GENIUS: Missing order increment ID");
                continue;
            }

            $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
            if (!$order->getId()) {
                $this->logger->info("N-GENIUS: Magento order not found for Increment ID: {$incrementId}");
                continue;
            }

            // Once the order itself is being updated the row is not handed back: processing
            // an order a second time could repeat emails, transactions and comments
            $isProcessing = false;

            try {
                // A row that is handed back is visited again on later runs: comment only once
                if ($isFirstRun) {
                    $order->addCommentToStatusHistory(__('This order is being processed by the cron.'));
                    $this->orderRepository->save($order);
                }

                $storeId  = (int)$order->getStoreId();
                $result   = $this->ngeniusApiService->getResponseAPI($orderRef, $storeId);
                $embedded = self::NGENIUS_EMBEDED;

                if ($result && isset($result[$embedded]['payment']) && is_array($result[$embedded]['payment'])) {
                    $action       = $result['action'] ?? '';
                    $apiProcessor = new ApiProcessor($result);
                    $paymentState = $apiProcessor->getPaymentResult()['state'] ?? '';
                    $this->logger->info('N-GENIUS: state is ' . $paymentState);

                    $isPending = in_array($paymentState, self::NGENIUS_PENDING_STATES, true);

                    if ($isPending && !$isExpired) {
                        // The shopper may still complete the payment: check again on a later run
                        $this->releaseForLaterRun($orderItem, $originalState, $originalStatus);
                        if ($isFirstRun) {
                            $order->addCommentToStatusHistory(
                                __(
                                    'N-Genius reports payment state %1. The order is kept open and will be '
                                    . 'checked again.',
                                    $paymentState
                                )
                            );
                            $this->orderRepository->save($order);
                        }
                        $counter++;
                        continue;
                    }

                    if ($isPending || $paymentState === self::NGENIUS_CANCELLED) {
                        $this->setNgeniusState(self::NGENIUS_FAILED);
                    } else {
                        $this->setNgeniusState($paymentState);
                    }

                    $isProcessing = true;
                    $this->processOrder($apiProcessor, $orderItem, $action);
                } else {
                    $this->logger->info(
                        sprintf('N-GENIUS: no payment found for order %s (reference %s)', $incrementId, $orderRef)
                    );
                    if ($isFirstRun) {
                        $order->addCommentToStatusHistory(__('N-GENIUS Payment result not found.'));
                        $this->orderRepository->save($order);
                    }
                    if (!$isExpired) {
                        $this->releaseForLaterRun($orderItem, $originalState, $originalStatus);
                    }
                }
                $counter++;
            } catch (\Exception $e) {
                $this->logger->info('N-GENIUS: exception ' . $e->getMessage());
                if ($isFirstRun || $isProcessing) {
                    $order->addCommentToStatusHistory(__('N-GENIUS: Exception ' . $e->getMessage()));
                    $this->orderRepository->save($order);
                }
                if (!$isExpired && !$isProcessing) {
                    $this->releaseForLaterRun($orderItem, $originalState, $originalStatus);
                }
            }
        }
    }

    /**
     * Hands a row back to the cron by restoring the state and status it was selected with, and
     * stamps it so the rows that have waited longest are checked first on the next run.
     */
    private function releaseForLaterRun(DataObject $orderItem, string $state, string $status): void
    {
        $nid = $orderItem->getData('nid');
        if (!$nid) {
            return;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $connection->update(
                $connection->getTableName('ngenius_networkinternational_sales_order'),
                [
                    'state'              => $state,
                    'status'             => $status,
                    'last_reconciled_at' => date('Y-m-d H:i:s'),
                ],
                $connection->quoteInto('nid = ?', $nid)
            );
            $orderItem->setData('state', $state);
            $orderItem->setData('status', $status);
        } catch (\Exception $e) {
            $this->logger->info('N-GENIUS: could not hand the order back to the cron: ' . $e->getMessage());
        }
    }

    /**
     * Reconciles partially captured orders with the gateway, recording captures made since
     * the last run (e.g. from the N-Genius portal).
     *
     * Unlike processNormalOrders(), rows are never marked as 'cron' first, so a failed fetch
     * leaves the row to be retried on the next run, and orders are never cancelled because
     * money has already been captured on them.
     *
     * @param array $orderItems The partially captured order rows to reconcile.
     */
    public function processPartiallyCapturedOrders(array $orderItems): void
    {
        $counter = 0;
        foreach ($orderItems as $row) {
            if ($counter >= self::PARTIAL_CAPTURE_BATCH_SIZE) {
                $this->logger->info(
                    "N-GENIUS: Breaking loop at " . self::PARTIAL_CAPTURE_BATCH_SIZE
                    . " partially captured orders to avoid timeout"
                );
                break;
            }

            $orderItem   = is_array($row) ? new DataObject($row) : $row;
            $orderRef    = (string)$orderItem->getData('reference');
            $incrementId = (string)$orderItem->getData('order_id');

            $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
            if (!$order->getId()) {
                $this->logger->info("N-GENIUS: Magento order not found for Increment ID: {$incrementId}");
                continue;
            }

            $counter++;
            // Stamp before the gateway call so a failing or unchanged order still goes to the
            // back of the queue and cannot starve the others
            $this->markReconciled($orderItem);
            try {
                $result = $this->ngeniusApiService->getResponseAPI($orderRef, (int)$order->getStoreId());
                $paymentState = $result[self::NGENIUS_EMBEDED]['payment'][0]['state'] ?? '';

                if ($paymentState === '') {
                    $this->logger->info(
                        "N-GENIUS: Payment result not found for partially captured order {$incrementId}, "
                        . "will retry on the next run"
                    );
                    continue;
                }

                $apiProcessor  = new ApiProcessor($result);
                $paymentResult = $apiProcessor->getPaymentResult();
                $paymentId     = $apiProcessor->getPaymentId();
                $this->setNgeniusState($paymentState);

                if ($paymentState === self::NGENIUS_PARTIALLY_CAPTURED || $paymentState === self::NGENIUS_CAPTURED) {
                    $capturedAmount = $this->orderSale($order, $paymentResult, $paymentId);
                    if ($capturedAmount === null) {
                        // Nothing captured since the last run
                        continue;
                    }

                    $this->updateTable(
                        [
                            'entity_id'    => $order->getId(),
                            'payment_id'   => $paymentId,
                            'status'       => $order->getStatus(),
                            'captured_amt' => $capturedAmount,
                        ],
                        $orderItem
                    );
                } else {
                    // e.g. refunded or the remaining authorisation reversed: record it, but
                    // leave the order for the merchant rather than cancelling captured funds
                    $order->addCommentToStatusHistory(
                        __(
                            'N-Genius reports payment state %1 for this partially captured order. '
                            . 'No automatic action was taken.',
                            $paymentState
                        )
                    );
                    $this->orderRepository->save($order);

                    $this->updateTable(
                        [
                            'entity_id'  => $order->getId(),
                            'payment_id' => $paymentId,
                        ],
                        $orderItem
                    );
                }
            } catch (\Exception $e) {
                $this->logger->info('N-GENIUS: exception ' . $e->getMessage());
                $order->addCommentToStatusHistory(__('N-GENIUS: Exception ' . $e->getMessage()));
                $this->orderRepository->save($order);
            }
        }
    }

    /**
     * Records that a partially captured row has just been reconciled, for the cron's rotation.
     */
    private function markReconciled(DataObject $orderItem): void
    {
        $nid = $orderItem->getData('nid');
        if (!$nid) {
            return;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $connection->update(
                $connection->getTableName('ngenius_networkinternational_sales_order'),
                ['last_reconciled_at' => date('Y-m-d H:i:s')],
                $connection->quoteInto('nid = ?', $nid)
            );
        } catch (\Exception $e) {
            $this->logger->info('N-GENIUS: could not stamp last_reconciled_at: ' . $e->getMessage());
        }
    }

    /**
     * Processes a list of Pay By Link (PBL) orders, updating their state and status.
     * Interacts with the N-Genius API to handle payment processing for PBL orders.
     * Includes logging, error handling, and skips non-N-Genius orders.
     *
     * @param array $pblOrderItems The list of PBL order items to process.
     */
    public function processPBLOrders(array $pblOrderItems): void
    {
        if ($pblOrderItems === []) {
            $this->logger->info("N-GENIUS PBL: No PBL orders to process");
            return;
        }

        $counter = 0;
        foreach ($pblOrderItems as $row) {
            $orderItem = is_array($row) ? new DataObject($row) : $row;

            try {
                $orderRef    = (string)($orderItem->getData('reference') ?? $orderItem->getReference());
                $incrementId = (string)($orderItem->getData('order_id') ?? $orderItem->getOrderId());
                $this->logger->info("N-GENIUS PBL: Processing order {$incrementId}");
                $order     = $this->orderFactory->create()->loadByIncrementId($incrementId);
                $createdAt = strtotime((string)($orderItem->getData('created_at') ?? $orderItem->getCreatedAt()));

                if (!$order->getId()) {
                    $this->logger->info("N-GENIUS PBL: Magento order not found for Increment ID: {$incrementId}");
                    continue;
                }

                if (!$this->isNgeniusPayment($order)) {
                    $this->logger->info("N-GENIUS PBL: Skipping non-Ngenius order: {$incrementId}");
                    continue;
                }

                $storeId = (int)$order->getStoreId();
                $result  = $this->ngeniusApiService->getResponseAPI($orderRef, $storeId);

                if ($result && isset($result[self::NGENIUS_EMBEDED]['payment'][0])) {
                    $apiProcessor = new ApiProcessor($result);
                    $paymentState = $apiProcessor->getPaymentResult()['state'] ?? '';
                    $action       = $result['action'] ?? '';
                    $this->logger->info('N-GENIUS: state is ' . $paymentState);
                    $isAbandoned      = $apiProcessor->isPaymentAbandoned();
                    $isOlderThan3Days = $createdAt < strtotime('-3 days');

                    if (!$isAbandoned || $isOlderThan3Days) {
                        $this->processOrder($apiProcessor, $orderItem, $action);
                    }
                } else {
                    $this->logger->info("N-GENIUS PBL: Payment result not found");
                    $order->addCommentToStatusHistory(__('N-GENIUS Payment result not found.'));
                    $this->orderRepository->save($order);

                    $orderItem->setData('state', 'cron');
                    $orderItem->setData('status', 'cron');
                }

                $counter++;
            } catch (\Exception $e) {
                $this->logger->info('N_GENIUS PBL: Exception ' . $e->getMessage());
                if (isset($order) && $order->getId()) {
                    $order->addCommentToStatusHistory(__('N-GENIUS PBL: Exception ' . $e->getMessage()));
                    $this->orderRepository->save($order);
                }
            }
        }
    }

    /**
     * Handles the capture payment process.
     *
     * @param Order $order The order instance.
     * @param ApiProcessor $apiProcessor The API processor instance.
     * @param string $paymentId The payment ID.
     * @param string $action The action to be performed.
     * @param array $dataTable The data table for storing results.
     *
     * @return array The updated data table.
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getCapturePayment(
        Order $order,
        ApiProcessor $apiProcessor,
        string $paymentId,
        string $action,
        array $dataTable
    ): array {
        $paymentResult = $apiProcessor->getPaymentResult();
        // A partially captured payment has its own branch below. The shared library counts it as
        // a confirmed payment from 1.4.0, so it is excluded here to keep that branch in use.
        $isPartiallyCaptured = $this->ngeniusState === self::NGENIUS_PARTIALLY_CAPTURED;
        if (!$isPartiallyCaptured && $apiProcessor->isPaymentConfirmed()) {
            $order->setState(Order::STATE_PROCESSING);
            $order->setStatus(Order::STATE_PROCESSING);
            $this->orderRepository->save($order);
            $this->orderSender->send($order, true);

            if ($action === "AUTH") {
                $this->orderAuthorize($order, $paymentResult, $paymentId);
            } elseif ($action === "SALE" || $action === 'PURCHASE') {
                $dataTable['captured_amt'] = $this->orderSale($order, $paymentResult, $paymentId);
            }
            $dataTable['status'] = $order->getStatus();
        } elseif (in_array($this->ngeniusState, self::NGENIUS_PENDING_STATES, true)) {
            $dataTable['status'] = Order::STATE_PENDING_PAYMENT;
        } elseif ($isPartiallyCaptured) {
            $capturedAmount = $this->orderSale($order, $paymentResult, $paymentId);
            if ($capturedAmount !== null) {
                $dataTable['captured_amt'] = $capturedAmount;
            }
            $dataTable['status'] = self::PARTIAL_CAPTURED_STATUS;
        } else {
            // Authorisation has failed - cancel order
            // Reverse reserved stock
            $this->error        = true;
            $this->errorMessage = 'Result Code: ' . ($paymentResult['authResponse']['resultCode'] ?? 'FAILED')
                . ' Reason: ' . ($paymentResult['authResponse']['resultMessage'] ?? 'Unknown');
            $this->checkoutSession->restoreQuote();

            $payment        = $order->getPayment();
            $formattedPrice = $order->getBaseCurrency()->formatTxt($order->getGrandTotal());

            $paymentData = [
                'Card Type'   => $paymentResult['paymentMethod']['name'] ?? '',
                'Card Number' => $paymentResult['paymentMethod']['pan'] ?? '',
                'Amount'      => $formattedPrice
            ];

            $trans = $this->transactionBuilder;

            $transaction = $trans->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($paymentId)
                ->setAdditionalInformation(
                    [Transaction::RAW_DETAILS => $paymentData]
                )
                ->setFailSafe(true)
                // Build method creates the transaction and returns the object
                ->build(TransactionInterface::TYPE_CAPTURE);

            $payment->addTransactionCommentsToOrder(
                $transaction,
                $this->errorMessage
            );

            $payment->setParentTransactionId(null);
            $payment->save();
            $this->orderRepository->save($order);

            $transactionSave = $this->transactionFactory->create()->addObject($transaction);
            $transactionSave->save();
            $transactionId = $transaction->getTransactionId();
            $this->updateInvoice($order, false);

            $payment->setAdditionalInformation(['raw_details_info' => json_encode($paymentResult)]);

            $storeId = $order->getStoreId();

            if ($this->config->getCustomFailedOrderStatus($storeId) != null) {
                $status = $this->config->getCustomFailedOrderStatus($storeId);
            } else {
                $status = Order::STATE_CLOSED;
            }

            if ($this->config->getCustomFailedOrderState($storeId) != null) {
                $state = $this->config->getCustomFailedOrderState($storeId);
            } else {
                $state = Order::STATE_CLOSED;
            }

            $dataTable['status'] = $status;

            $order->cancel();
            $this->orderRepository->save($order);

            $order->setState($state);
            $order->setStatus($status);
            $this->orderRepository->save($order);

            $order->addCommentToStatusHistory('The payment on order has failed.')
                ->setIsCustomerNotified(false);
            $this->orderRepository->save($order);
        }

        return $dataTable;
    }

    /**
     * Authorizes the order payment.
     *
     * @param Order $order The order instance.
     * @param array $paymentResult The payment result data.
     * @param string $paymentId The payment ID.
     *
     * @throws Exception
     * @throws NoSuchEntityException
     */
    public function orderAuthorize(Order $order, array $paymentResult, string $paymentId): void
    {
        if ($this->ngeniusState == self::NGENIUS_AUTHORISED) {
            $payment = $order->getPayment();
            $payment->setLastTransId($paymentId);
            $payment->setTransactionId($paymentId);
            $payment->setAdditionalInformation('paymentResult', json_encode($paymentResult));
            $payment->setIsTransactionClosed(false);
            $formatedPrice = $order->getBaseCurrency()->formatTxt($order->getGrandTotal());

            $paymentData = [
                'Card Type'   => $paymentResult['paymentMethod']['name'] ?? '',
                'Card Number' => $paymentResult['paymentMethod']['pan'] ?? '',
                'Amount'      => $formatedPrice
            ];

            $transactionBuilder = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($paymentId)
                ->setAdditionalInformation(
                    [Transaction::RAW_DETAILS => $paymentData]
                )->setAdditionalInformation(
                    ['paymentResult' => json_encode($paymentResult)]
                )
                ->setFailSafe(true)
                ->build(
                    TransactionInterface::TYPE_AUTH
                );

            $payment->addTransactionCommentsToOrder($transactionBuilder, null);
            $payment->setParentTransactionId(null);
            $payment->save();

            $message = 'The payment has been approved and the authorized amount is ' . $formatedPrice;

            $this->updateOrderStatus($order, null, $message);
        }
    }

    /**
     * Updates the order status.
     *
     * @param Order $order The order instance.
     * @param string|null $status The new status for the order.
     * @param string $message The message to be added to the order history.
     *
     * @throws NoSuchEntityException If the entity does not exist.
     */
    private function updateOrderStatus(
        Order $order,
        ?string $status,
        string $message,
        bool $allowCustomSuccessStatus = true
    ): void
    {
        //Check For Custom Order Status on Payment Complete
        $storeId = $order->getStoreId();

        if ($allowCustomSuccessStatus && $this->config->getCustomSuccessOrderStatus($storeId) != null) {
            $status = $this->config->getCustomSuccessOrderStatus($storeId);
        }

        if ($allowCustomSuccessStatus && $this->config->getCustomSuccessOrderState($storeId) != null) {
            $order->setState($this->config->getCustomSuccessOrderState($storeId));
        }

        $order->addStatusToHistory($status, $message, true);
        $this->orderRepository->save($order);
    }

    /**
     * Capture/Sale path (matches controller orderSale).
     *
     * @param object $order The order instance.
     * @param array $paymentResult The payment result data.
     * @param string $paymentId The payment ID.
     *
     * @return float|null The captured amount or null if the state is not captured or purchased.
     */
    public function orderSale(Order $order, array $paymentResult, string $paymentId): ?float
    {
        if (
            $this->ngeniusState !== self::NGENIUS_CAPTURED
            && $this->ngeniusState !== self::NGENIUS_PURCHASED
            && $this->ngeniusState !== self::NGENIUS_PARTIALLY_CAPTURED
        ) {
            return null;
        }

        $grandTotal       = (float)$order->getGrandTotal();
        $existingCaptured = $this->getStoredCapturedAmount($order);
        $gatewayCaptured  = $this->getGatewayCapturedTotal($order, $paymentResult);
        $isPartialCapture = $this->ngeniusState === self::NGENIUS_PARTIALLY_CAPTURED;

        if ($isPartialCapture) {
            $capturedAmount = min($gatewayCaptured, $grandTotal);
        } else {
            // PURCHASE responses may carry no individual capture entries
            $capturedAmount = $gatewayCaptured > 0 ? $gatewayCaptured : $grandTotal;
        }
        $historyAmount = round(max($capturedAmount - $existingCaptured, 0), 4);

        // Already recorded by the admin capture or an earlier cron run: nothing new to add
        if ($historyAmount <= 0 && ($existingCaptured > 0 || $isPartialCapture)) {
            return null;
        }

        $payment = $order->getPayment();
        $payment->setLastTransId($paymentId);
        $payment->setTransactionId($paymentId);
        // Key/value form: the array form replaces everything already stored on the payment
        $payment->setAdditionalInformation('paymentResult', json_encode($paymentResult));
        $payment->setIsTransactionClosed(false);

        $formatted = $order->getBaseCurrency()->formatTxt($historyAmount);

        $paymentData = [
            'Card Type'   => $paymentResult['paymentMethod']['name'] ?? '',
            'Card Number' => $paymentResult['paymentMethod']['pan'] ?? '',
            'Amount'      => $formatted,
        ];

        // Key the Magento transaction by the gateway capture, as CaptureValidator does, so the
        // same capture recorded by the admin flow and by cron resolves to a single transaction
        $transactionId = $this->getLastCaptureId($paymentResult) ?: ($paymentResult['reference'] ?? $paymentId);

        $transactionBuilder = $this->transactionBuilder
            ->setPayment($payment)
            ->setOrder($order)
            ->setTransactionId($transactionId)
            ->setAdditionalInformation([Transaction::RAW_DETAILS => $paymentData])
            ->setAdditionalInformation(['paymentResult' => json_encode($paymentResult)])
            ->setFailSafe(true)
            ->build(TransactionInterface::TYPE_CAPTURE);

        $payment->addTransactionCommentsToOrder($transactionBuilder, null);
        $payment->setParentTransactionId(null);
        $payment->save();

        if ($isPartialCapture && $capturedAmount < $grandTotal) {
            $order->setState(Order::STATE_PROCESSING);
            $message = 'Partial capture processed. Captured amount in this transaction is '
                . $formatted
                . '. Total captured amount is '
                . $order->getBaseCurrency()->formatTxt($capturedAmount)
                . '.';
            $this->updateOrderStatus($order, self::PARTIAL_CAPTURED_STATUS, $message, false);
        } else {
            $message = 'The payment has been approved and the captured amount is ' . $formatted;
            $targetStatus = $order->canShip() ? Order::STATE_PROCESSING : Order::STATE_COMPLETE;
            $this->updateOrderStatus($order, $targetStatus, $message);
        }

        // Partial invoices are created by Magento's own invoice/capture flow; only the gateway
        // knows the amount of a partial capture, not which items it covers
        if (!$isPartialCapture) {
            $this->updateInvoice($order, true, $transactionId);
        }

        return $capturedAmount;
    }

    /**
     * Reads the currently stored captured amount for an order from the custom N-Genius table.
     */
    private function getStoredCapturedAmount(Order $order): float
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');
        $select     = $connection->select()
            ->from($tableName, ['captured_amt'])
            ->where('order_id = ?', $order->getIncrementId())
            ->limit(1);

        $capturedAmount = $connection->fetchOne($select);

        return $capturedAmount !== false ? (float)$capturedAmount : 0.0;
    }

    /**
     * Sums the successful captures on the payment, converted from minor units.
     *
     * The payment's own amount.value is the authorised total, not what was captured, so the
     * individual captures under _embedded['cnp:capture'] are used instead.
     */
    private function getGatewayCapturedTotal(Order $order, array $paymentResult): float
    {
        $capturedMinorUnits = (new TransactionProcessor($paymentResult))->getTotalCaptured();
        if ($capturedMinorUnits <= 0) {
            return 0.0;
        }

        $currencyCode = $paymentResult['amount']['currencyCode'] ?? $order->getOrderCurrencyCode();

        return (float)ValueFormatter::intToFloatRepresentation(
            (string)$currencyCode,
            (int)round($capturedMinorUnits)
        );
    }

    /**
     * Gets the gateway id of the most recent capture on the payment, or '' if there is none.
     */
    private function getLastCaptureId(array $paymentResult): string
    {
        $captures = $paymentResult[self::NGENIUS_EMBEDED][ApiProcessor::NGENIUS_CAPTURE_LITERAL] ?? null;
        if (!is_array($captures) || $captures === []) {
            return '';
        }

        $transactionProcessor = new TransactionProcessor($paymentResult);

        return $transactionProcessor->getTransactionID($transactionProcessor->getLastCaptureTransaction());
    }

    /**
     * Processes the order based on the provided data.
     *
     * @param ApiProcessor $apiProcessor The API processor instance.
     * @param object $orderItem The order item being processed.
     * @param string $action The action to be performed on the order.
     */
    public function processOrder(
        ApiProcessor $apiProcessor,
        object $orderItem,
        string $action,
    ): void {
        $dataTable   = [];
        $incrementId = $orderItem->getOrderId();
        if (!$incrementId) {
            return;
        }

        $paymentId = $apiProcessor->getPaymentId();

        $order   = $this->orderFactory->create()->loadByIncrementId($incrementId);
        $storeId = $order->getStoreId();

        if (!$order->getId()) {
            // Update the DB directly since DataObject has no save()
            $connection = $this->resourceConnection->getConnection();
            $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');
            $nid        = null;
            if (method_exists($orderItem, 'getNid')) {
                $nid = $orderItem->getNid();
            }
            if (!$nid && method_exists($orderItem, 'getData')) {
                $nid = $orderItem->getData('nid');
            }
            if (!$nid && property_exists($orderItem, 'nid')) {
                $nid = $orderItem->nid;
            }
            if ($nid) {
                $updateData = [
                    'payment_id' => $paymentId,
                    'state'      => $this->ngeniusState,
                    'status'     => $this->ngeniusState,
                ];
                $where      = $connection->quoteInto('nid = ?', $nid);
                $connection->update($tableName, $updateData, $where);
            } else {
                $this->logger->error("N-GENIUS: processOrder missing nid for direct DB update");
            }
            return;
        }

        if ($order->getStatus() === $this->config->getCustomSuccessOrderStatus($storeId)) {
            return;
        }

        $dataTable = $this->getCapturePayment(
            $order,
            $apiProcessor,
            $paymentId,
            $action,
            $dataTable
        );

        $dataTable['entity_id']  = $order->getId();
        $dataTable['payment_id'] = $paymentId;

        // Extract KSA wallet metadata (isSaudiPaymentEnabled / isSamsungPayV2 / maskedVirtualPan)
        // from the order level response. Missing fields (non-KSA / UAE orders) are simply
        // omitted, preserving whatever value already exists in the database.
        $dataTable = array_merge(
            $dataTable,
            $this->ksaWalletDataExtractor->extract($apiProcessor->getResponse())
        );

        $this->updateTable($dataTable, $orderItem);
    }

    /**
     * Updates the invoice for the order.
     *
     * @param InvoiceInterface|Invoice $invoice The invoice instance.
     * @param string|null $transactionId The transaction ID for the invoice.
     * @param object $order The order instance.
     */
    public function doUpdateInvoice(
        InvoiceInterface|Invoice $invoice,
        ?string $transactionId,
        object $order
    ): void {
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
        $invoice->setTransactionId($transactionId);
        $invoice->pay();
        $this->invoiceRepository->save($invoice);
        $transactionSave = $this->transactionFactory->create()->addObject($invoice)->addObject(
            $invoice->getOrder()
        );
        $transactionSave->save();

        if ($this->config->getInvoiceSend()) {
            try {
                $this->invoiceSender->send($invoice);
                $order->addStatusHistoryComment(
                    __('Notified the customer about invoice #%1.', $invoice->getIncrementId())
                )->setIsCustomerNotified(true)->save();
            } catch (\Exception $e) {
                $this->messageManager->addError(__('We can\'t send the invoice email right now.'));
            }
        }
    }

    /**
     * Updates the invoice for the given order.
     *
     * @param object $order The order instance.
     * @param bool $flag Indicates whether to update or cancel the invoice.
     * @param string|null $transactionId The transaction ID for the invoice.
     */
    public function updateInvoice(object $order, bool $flag, ?string $transactionId = null): void
    {
        if ($order->hasInvoices()) {
            if ($flag === false) {
                foreach ($order->getInvoiceCollection() as $invoice) {
                    $invoice->cancel()->save();
                }
            } else {
                foreach ($order->getInvoiceCollection() as $invoice) {
                    // Paying an already paid invoice again double counts the order's paid totals
                    if ((int)$invoice->getState() === Invoice::STATE_OPEN) {
                        $this->doUpdateInvoice($invoice, $transactionId, $order);
                    }
                }
            }
        } elseif ($flag) {
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->register();
            $payment = $order->getPayment();
            $payment->setCreatedInvoice($invoice);
            $order->setPayment($payment);
            $this->doUpdateInvoice($invoice, $transactionId, $order);
        }
    }

    /**
     * Updates the database table with the provided data.
     *
     * @param array $data The data to be updated in the table.
     * @param object $orderItem The order item associated with the data.
     *
     * @return bool Returns true if the update was successful, false otherwise.
     */
    public function updateTable(array $data, object $orderItem): bool
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');

            $nid = null;
            if (method_exists($orderItem, 'getNid')) {
                $nid = $orderItem->getNid();
            }
            if (!$nid && method_exists($orderItem, 'getData')) {
                $nid = $orderItem->getData('nid');
            }
            if (!$nid && property_exists($orderItem, 'nid')) {
                $nid = $orderItem->nid;
            }
            if (!$nid) {
                $this->logger->error("N-GENIUS: updateTable missing nid");
                return false;
            }

            $updateData = [
                'entity_id'  => $data['entity_id'] ?? null,
                'state'      => $this->ngeniusState ?? null,
                'status'     => $data['status'] ?? null,
                'payment_id' => $data['payment_id'] ?? null,
            ];
            if (isset($data['captured_amt'])) {
                $updateData['captured_amt'] = $data['captured_amt'];
            }

            // KSA wallet metadata: only write keys that were actually extracted from the
            // response so that existing DB values are preserved (safety rule) when a given
            // response payload omits the root level flags (e.g. direct capture responses).
            foreach (
                [
                    KsaWalletDataExtractor::FIELD_IS_SAUDI_PAYMENT_ENABLED,
                    KsaWalletDataExtractor::FIELD_IS_SAMSUNG_PAY_V2,
                    KsaWalletDataExtractor::FIELD_MASKED_VIRTUAL_PAN,
                ] as $ksaField
            ) {
                if (array_key_exists($ksaField, $data)) {
                    $updateData[$ksaField] = $data[$ksaField];
                }
            }

            $updateData = array_filter(
                $updateData,
                static fn($v) => $v !== null
            );

            $where  = $connection->quoteInto('nid = ?', $nid);
            $result = $connection->update($tableName, $updateData, $where);

            $this->logger->info("N-GENIUS: Updated table nid={$nid}, affected rows: {$result}");
            return true;
        } catch (\Exception $e) {
            $this->logger->error("N-GENIUS: Failed to update table: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Gets the current N-Genius state.
     */
    public function getNgeniusState(): ?string
    {
        return $this->ngeniusState ?? null;
    }

    /**
     * Sets the N-Genius state.
     */
    public function setNgeniusState(string $state): void
    {
        $this->ngeniusState = $state;
    }

    /**
     * Gets the error status of the API interaction.
     *
     * @return string|null The error status or null if not set.
     */
    public function getIsError(): ?string
    {
        return $this->error ?? null;
    }
}
