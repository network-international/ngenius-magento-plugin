<?php

namespace NetworkInternational\NGenius\Gateway\Request;

use Laminas\Http\Request;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Helper\Formatter;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Helper\Version;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

class VoidRequest implements BuilderInterface
{
    use Formatter;

    protected Config $config;

    protected TokenRequest $tokenRequest;

    protected StoreManagerInterface $storeManager;

    protected ResourceConnection $resourceConnection;

    /**
     * VoidRequest constructor.
     */
    public function __construct(
        Config $config,
        TokenRequest $tokenRequest,
        StoreManagerInterface $storeManager,
        ResourceConnection $resourceConnection
    ){
        $this->config             = $config;
        $this->tokenRequest       = $tokenRequest;
        $this->storeManager       = $storeManager;
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Builds ENV request
     *
     *
     * @throws LocalizedException
     */
    public function build(array $buildSubject): array
    {
        $paymentDO = SubjectReader::readPayment($buildSubject);
        $payment   = $paymentDO->getPayment();
        $order     = $paymentDO->getOrder();
        $storeId   = $order->getStoreId();

        $paymentResult = json_decode((string)$payment->getAdditionalInformation('paymentResult'));

        // A missing or malformed stored payload must fail cleanly, not as a PHP error
        $transactionId = is_object($paymentResult) ? ($paymentResult->reference ?? null) : null;
        $orderId       = is_object($paymentResult) ? ($paymentResult->orderReference ?? null) : null;

        if (!$transactionId || !$orderId) {
            throw new LocalizedException(__('No authorization transaction to proceed.'));
        }

        // Get order data from database to retrieve currency and amount
        $connection = $this->resourceConnection->getConnection();
        $tableName  = $this->resourceConnection->getTableName('ngenius_networkinternational_sales_order');

        $select = $connection->select()
            ->from($tableName)
            ->where('order_id = ?', $order->getOrderIncrementId())
            ->limit(1);

        $orderData = $connection->fetchRow($select);

        if (!$orderData) {
            throw new LocalizedException(__('Order item not found.'));
        }

        // Prevent duplicate void API calls for already reversed authorizations.
        if (strtoupper((string)($orderData['state'] ?? '')) === 'REVERSED') {
            throw new LocalizedException(
                __('This authorization is already voided. No additional void request was sent.')
            );
        }

        $currencyCode = $orderData['currency'];
        $requestData  = [];

        // Include amount in request body for SAR currency
        if ($currencyCode === 'SAR') {
            $amount      = ValueFormatter::floatToIntRepresentation($currencyCode, $orderData['amount']);
            $requestData = [
                'amount'              => [
                    'currencyCode' => $currencyCode,
                    'value'        => $amount
                ],
                'merchantDefinedData' => [
                    'pluginName'    => 'magento-2',
                    'pluginVersion' => Version::MODULE_VERSION
                ]
            ];
        }

        if ($this->config->isComplete($storeId)) {
            return [
                'token'   => $this->tokenRequest->getAccessToken($storeId),
                'request' => [
                    'data'   => $requestData,
                    'method' => Request::METHOD_PUT,
                    'uri'    => $this->config->getOrderVoidURL(
                        $orderId,
                        $transactionId,
                        $storeId
                    )
                ]
            ];
        } else {
            throw new LocalizedException(__('Invalid configuration.'));
        }
    }
}
