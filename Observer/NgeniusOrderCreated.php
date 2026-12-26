<?php

namespace NetworkInternational\NGenius\Observer;

use Exception;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use NetworkInternational\NGenius\Model\CoreFactory;
use NetworkInternational\NGenius\Service\NgeniusApiService;
use NetworkInternational\NGenius\Service\OrderDataFormatter;
use NetworkInternational\NGenius\Service\OrderStatusService;
use Psr\Log\LoggerInterface;

class NgeniusOrderCreated implements ObserverInterface
{
    public $ngeniusCoreRepository;
    private OrderStatusService $orderStatusService;

    private NgeniusApiService $ngeniusApiService;

    private OrderDataFormatter $orderDataFormatter;

    private CoreFactory $ngeniusCoreFactory;

    private LoggerInterface $logger;

    private State $appState;

    /**
     * Constructor
     */
    public function __construct(
        OrderStatusService $orderStatusService,
        NgeniusApiService $ngeniusApiService,
        OrderDataFormatter $orderDataFormatter,
        CoreFactory $coreFactory,
        LoggerInterface $logger,
        State $appState
    ) {
        $this->orderStatusService = $orderStatusService;
        $this->ngeniusApiService  = $ngeniusApiService;
        $this->orderDataFormatter = $orderDataFormatter;
        $this->ngeniusCoreFactory = $coreFactory;
        $this->logger             = $logger;
        $this->appState           = $appState;
    }

    /**
     * Execute observer logic
     *
     *
     * @throws CouldNotSaveException
     * @throws Exception
     */
    public function execute(Observer $observer): void
    {
        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();

        if (!$this->orderStatusService->isNgeniusPayment($order) || $this->isFrontendOrder()) {
            return;
        }

        $this->orderStatusService->setInitialStatus($order);

        $invoiceData = $this->orderDataFormatter->format($order);

        try {
            $response = $this->ngeniusApiService->createInvoice($order, $invoiceData);
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
            throw new CouldNotSaveException(__($e->getMessage()));
        }

        if (!$this->ngeniusApiService->isValidResponse($response)) {
            $this->logger->error(
                sprintf(
                    'N-GENIUS: invalid pay by link response for order %s (code: %s, message: %s)',
                    $order->getIncrementId(),
                    is_scalar($response['code'] ?? null) ? $response['code'] : 'n/a',
                    is_scalar($response['message'] ?? null) ? $response['message'] : 'n/a'
                )
            );
            throw new CouldNotSaveException(
                __('N-Genius returned an invalid response while creating the payment link. See the log for details.')
            );
        }

        $this->saveNgeniusOrder($order, $response);
    }

    /**
     * Check if the order is from the frontend
     */
    private function isFrontendOrder(): bool
    {
        try {
            $areaCode = $this->appState->getAreaCode();
            if ($areaCode === Area::AREA_ADMINHTML) {
                return false;
            }
        } catch (LocalizedException $e) {
            $this->logger->error($e->getMessage());
        }

        return true;
    }

    /**
     * Save Ngenius order
     *
     *
     * @throws Exception
     */
    private function saveNgeniusOrder(Order $order, array $response): void
    {
        $data = [
            'reference' => $response['orderReference'],
            'action'    => $response['transactionType'],
            'amount'    => $order->getGrandTotal(),
            'state'     => $this->orderStatusService->getDefaultPBLState(),
            'status'    => $this->orderStatusService->getDefaultStatus(),
            'order_id'  => $order->getIncrementId(),
            'entity_id' => $order->getEntityId(),
            'currency'  => $order->getOrderCurrencyCode(),
        ];

        $model = $this->ngeniusCoreFactory->create();
        $model->addData($data);

        try {
            $this->ngeniusCoreRepository->save($model);
        } catch (Exception $e) {
            $this->logger->error('Error saving Ngenius order: ' . $e->getMessage());
            throw new CouldNotSaveException(__('Unable to save Ngenius order.'));
        }
    }
}
