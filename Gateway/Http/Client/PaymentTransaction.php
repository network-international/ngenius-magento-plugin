<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Model\CoreFactory;
use NetworkInternational\NGenius\Service\KsaWalletDataExtractor;
use NetworkInternational\NGenius\Setup\Patch\Data\DataPatch;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;

class PaymentTransaction implements ClientInterface
{
    protected Session $checkoutSession;
    /**
     * @var array|\string[][]
     */
    protected array $orderStatus;
    protected ManagerInterface $messageManager;
    protected Config $config;
    protected StoreManagerInterface $storeManager;
    protected CoreFactory $coreFactory;
    protected OrderRepositoryInterface $orderRepository;
    protected KsaWalletDataExtractor $ksaWalletDataExtractor;

    /**
     * PaymentTransaction constructor.
     */
    public function __construct(
        Logger $logger,
        Session $checkoutSession,
        ManagerInterface $messageManager,
        Config $config,
        StoreManagerInterface $storeManager,
        CoreFactory $coreFactory,
        OrderRepositoryInterface $orderRepository,
        ?KsaWalletDataExtractor $ksaWalletDataExtractor = null
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->orderStatus     = DataPatch::getStatuses();
        $this->messageManager  = $messageManager;
        $this->config          = $config;
        $this->storeManager    = $storeManager;
        $this->coreFactory     = $coreFactory;
        $this->orderRepository = $orderRepository;
        $this->ksaWalletDataExtractor = $ksaWalletDataExtractor ?? new KsaWalletDataExtractor();
    }

    /**
     * Places request to gateway. Returns result as ENV array
     *
     *
     * @throws NoSuchEntityException
     */
    public function placeRequest(array|TransferInterface $requestData): ?array
    {
        if (is_array($requestData)) {
            $token  = $requestData['token'];
            $url    = $requestData['request']['uri'];
            $data   = $requestData['request']['data'];
            $method = $requestData['request']['method'];
        } else {
            $token  = $requestData->getHeaders()['Token'];
            $url    = $requestData->getUri();
            $data   = $requestData->getBody();
            $method = $requestData->getMethod();
        }

        $storeId             = $this->storeManager->getStore()->getId();
        $ngeniusHttpTransfer = new NgeniusHTTPTransfer($url, $this->config->getHttpVersion($storeId));
        $ngeniusHttpTransfer->setPaymentHeaders($token);
        $ngeniusHttpTransfer->setMethod($method);
        $ngeniusHttpTransfer->setData($data);

        $response = NgeniusHTTPCommon::placeRequest($ngeniusHttpTransfer);

        return $this->postProcess($response);
    }

    /**
     * Processing of API response
     *
     *
     * @throws Exception
     */
    protected function postProcess(string $responseEnc): ?array
    {
        $response = json_decode($responseEnc);
        if (isset($response->_links->payment->href)) {
            $sessionData = $this->checkoutSession->getData();

            $amount       = $response->amount->value;
            $currencyCode = $response->amount->currencyCode;

            $data = [
                'reference' => $response->reference ?? '',
                'action'    => $response->action ?? '',
                'amount'    => ValueFormatter::intToFloatRepresentation($currencyCode, $amount),
                'state'     => $response->_embedded->payment[0]->state ?? '',
                'status'    => $this->orderStatus[0]['status'],
                'order_id'  => $sessionData['last_real_order_id'],
                'entity_id' => $sessionData['last_order_id'],
                'currency'  => $response->amount->currencyCode,
            ];

            // Extract KSA wallet metadata (isSaudiPaymentEnabled / isSamsungPayV2 /
            // maskedVirtualPan) from the order level response. Missing fields
            // (non-KSA / UAE orders) are simply omitted.
            $responseArray = json_decode($responseEnc, true);
            if (is_array($responseArray)) {
                $data = array_merge($data, $this->ksaWalletDataExtractor->extract($responseArray));
            }

            $connection = $this->coreFactory->create()->getResource()->getConnection();
            $tableName  = $connection->getTableName('ngenius_networkinternational_sales_order');

            $connection->insert($tableName, $data);

            $this->checkoutSession->setPaymentURL($response->_links->payment->href);

            return ['payment_url' => $response->_links->payment->href];
        } elseif (isset($response->errors)) {
            return ['message' => 'Message: ' . $response->message . ': ' . $response->errors[0]->message];
        } else {
            return null;
        }
    }

    /**
     * Whether an unreadable reply shows that the request never reached N-Genius.
     *
     * The library returns the transport error text instead of a response body. Only a failure to
     * resolve the host (cURL error 6), a failure to connect (cURL error 7) and a timeout while
     * still connecting (cURL error 28 with a connect-phase message) are treated as not sent. Any
     * other unreadable reply, including an empty body and a timeout while waiting for the
     * response, may follow a request that N-Genius has applied.
     *
     * @param string $responseEnc The reply, or the transport error text, returned by the library
     *
     * @return bool
     */
    protected function wasNotSent(string $responseEnc): bool
    {
        if (preg_match('/^cURL error (6|7):/', $responseEnc) === 1) {
            return true;
        }

        return preg_match(
            '/^cURL error 28: (Connection timed out|Connection timeout|connect\(\) timed out'
            . '|Resolving timed out|Failed to connect)/i',
            $responseEnc
        ) === 1;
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
}
