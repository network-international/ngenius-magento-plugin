<?php

namespace NetworkInternational\NGenius\Gateway\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Encryption\EncryptorInterface;
use NetworkInternational\NGenius\Model\CoreFactory;
use Magento\Framework\App\ResourceConnection;

/**
 * NGenius config class to define the plugin's abilities
 *
 * Class Config
 */
class Config extends \Magento\Payment\Gateway\Config\Config
{
    /*
     * Payment code
     */

    public const CODE = 'ngeniusonline';
    /*
     * Config tags
     */
    public const ENVIRONMENT             = 'environment';
    public const ACTIVE                  = 'active';
    public const OUTLET_REF              = 'outlet_ref';
    public const OUTLET_REF_2            = 'outlet_ref_2';
    public const OUTLET_REF_2_CURRENCIES = 'outlet_ref_2_currencies';
    public const API_KEY                 = 'api_key';
    public const PAYMENT_ACTION          = 'ngenius_payment_action';
    public const UAT_IDENTITY_URL        = 'uat_identity_url';
    public const LIVE_IDENTITY_URL       = 'live_identity_url';
    public const UAT_API_URL             = 'uat_api_url';
    public const LIVE_API_URL            = 'live_api_url';
    public const TOKEN_ENDPOINT          = '/identity/auth/access-token';
    public const ORDER_ENDPOINT          = 'order_endpoint';
    public const PAYBYLINK_ENDPOINT      = 'paybylink_endpoint';
    public const FETCH_ENDPOINT          = 'fetch_endpoint';
    public const CAPTURE_ENDPOINT        = 'capture_endpoint';
    public const REFUND_ENDPOINT         = 'refund_endpoint';
    public const VOID_ENDPOINT           = 'void_auth_endpoint';
    public const DEBUG                   = 'debug';
    public const DEBUG_CRON              = 'debug_cron';
    public const HTTP_VERSION            = 'http_version';
    public const SUCCESS_ORDER_STATE     = 'success_order_state';
    public const SUCCESS_ORDER_STATUS    = 'success_order_status';
    public const FAILED_ORDER_STATE      = 'failed_order_state';
    public const FAILED_ORDER_STATUS     = 'failed_order_status';
    public const INVOICE_EMAIL           = 'invoice_email';
    public const ORDER_EMAIL             = 'order_email';
    public const INITIAL_ORDER_STATUS    = 'ngenius_initial_order_status';
    public const REFUND_STATUS           = 'refund_statuses';
    public const AFT_ENABLED             = 'aft_enabled';
    public const AFT_PAYFAC_NAME         = 'payfac_name';
    public const AFT_FALLBACK_PURPOSE    = 'fallback_purpose';

    /**
     * Values written by Magento's encryptor start with "<key version>:<cipher version>:".
     * An N-Genius API key is base64 and never contains a colon.
     */
    private const ENCRYPTED_VALUE_PATTERN = '/^\d+:\d+:/';

    private ResourceConnection $resourceConnection;

    private EncryptorInterface $encryptor;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        CoreFactory $coreFactory,
        ResourceConnection $resourceConnection,
        string $pathPattern = \Magento\Payment\Gateway\Config\Config::DEFAULT_PATH_PATTERN,
        ?string $methodCode = null,
        ?EncryptorInterface $encryptor = null,
    ) {
        \Magento\Payment\Gateway\Config\Config::__construct($scopeConfig, $methodCode, $pathPattern);
        $this->resourceConnection = $resourceConnection;
        $this->encryptor          = $encryptor ?? ObjectManager::getInstance()->get(EncryptorInterface::class);
    }

    /**
     * Check is active.
     *
     *
     */
    public function isActive(?int $storeId = null): bool
    {
        return (bool)$this->getValue(Config::ACTIVE, $storeId);
    }

    /**
     * Get payment action.
     *
     *
     */
    public function getPaymentAction(?int $storeId = null): string
    {
        return $this->getValue(Config::PAYMENT_ACTION, $storeId);
    }

    /**
     * Check is complete.
     *
     *
     */
    public function isComplete(?int $storeId = null): bool
    {
        $complete = false;
        if (!in_array($this->getApiKey($storeId), ['', '0'], true) && !in_array($this->getOutletReferenceId($storeId), ['', '0'], true)) {
            $complete = true;
        }

        return $complete;
    }

    /**
     * Gets Api Key.
     *
     *
     */
    public function getApiKey(?int $storeId = null): string
    {
        $value = (string)$this->getValue(Config::API_KEY, $storeId);

        // The key is stored encrypted. A key saved by an earlier release, or set in plain text in
        // env.php or an environment variable, is returned as it is.
        if (preg_match(self::ENCRYPTED_VALUE_PATTERN, $value) === 1) {
            return (string)$this->encryptor->decrypt($value);
        }

        return $value;
    }

    /**
     * Gets Outlet Reference ID.
     *
     *
     */
    public function getOutletReferenceId(?int $storeId = null): string
    {
        return $this->getValue(Config::OUTLET_REF, $storeId);
    }

    /**
     * Gets token request URL.
     *
     *
     */
    public function getTokenRequestURL(?int $storeId = null): string
    {
        return $this->getApiUrl($storeId) . self::TOKEN_ENDPOINT;
    }

    /**
     * Gets API URL.
     *
     *
     */
    public function getApiUrl(?int $storeId = null): string
    {
        $value = Config::UAT_API_URL;

        if ($this->getEnvironment($storeId) === "live") {
            $value = Config::LIVE_API_URL;
        }

        return $this->getValue($value, $storeId);
    }

    /**
     * Gets value of configured environment. Possible values: live or uat.
     *
     *
     */
    public function getEnvironment(?int $storeId = null): string
    {
        return $this->getValue(Config::ENVIRONMENT, $storeId);
    }

    /**
     * Gets initial order status setting.
     *
     *
     */
    public function getInitialOrderStatus(?int $storeId = null): string
    {
        return $this->getValue(self::INITIAL_ORDER_STATUS, $storeId);
    }

    /**
     * Gets order request URL.
     *
     *
     */
    public function getOrderRequestURL(?int $storeId, string $action, string $currencyCode): string
    {
        $outlet2ReferenceId         = $this->getValue(self::OUTLET_REF_2, $storeId);
        $outlet2ReferenceCurrencies = $this->getValue(self::OUTLET_REF_2_CURRENCIES, $storeId) ?? '';
        $outlet2ReferenceCurrencies = explode(',', $outlet2ReferenceCurrencies);

        if ($outlet2ReferenceId && in_array($currencyCode, $outlet2ReferenceCurrencies)) {
            $endpoint = sprintf(
                $this->getValue(Config::ORDER_ENDPOINT, $storeId),
                $this->getOutletReference2Id($storeId)
            );
        } else {
            $endpoint = sprintf(
                $this->getValue(Config::ORDER_ENDPOINT, $storeId),
                $this->getOutletReferenceId($storeId)
            );
        }

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets Outlet Reference 2 ID.
     *
     *
     */
    public function getOutletReference2Id(?int $storeId = null): string
    {
        return $this->getValue(self::OUTLET_REF_2, $storeId);
    }

    /**
     * Gets PayByLink URL.
     *
     *
     */
    public function getPayByLinkUrl(?int $storeId, string $action, string $currencyCode): string
    {
        $outlet2ReferenceId         = $this->getValue(self::OUTLET_REF_2, $storeId);
        $outlet2ReferenceCurrencies = $this->getValue(self::OUTLET_REF_2_CURRENCIES, $storeId) ?? '';
        $outlet2ReferenceCurrencies = explode(',', $outlet2ReferenceCurrencies);

        if ($outlet2ReferenceId && in_array($currencyCode, $outlet2ReferenceCurrencies)) {
            $endpoint = sprintf(
                $this->getValue(Config::PAYBYLINK_ENDPOINT, $storeId),
                $this->getOutletReference2Id($storeId)
            );
        } else {
            $endpoint = sprintf(
                $this->getValue(Config::PAYBYLINK_ENDPOINT, $storeId),
                $this->getOutletReferenceId($storeId)
            );
        }

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets fetch URL.
     *
     *
     */
    public function getFetchRequestURL(string $orderRef, ?int $storeId = null): string
    {
        $endpoint = sprintf(
            $this->getValue(Config::FETCH_ENDPOINT, $storeId),
            $this->getTrueOutletReferenceId($orderRef, $storeId),
            $orderRef
        );

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets true outlet ID for order from Magento DB
     *
     *
     */
    private function getTrueOutletReferenceId(string $orderRef, ?int $storeId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName  = $this->resourceConnection->getTableName('ngenius_networkinternational_sales_order');

        $select = $connection->select()
            ->from($tableName, ['currency'])
            ->where('reference = ?', $orderRef)
            ->limit(1);

        $orderData    = $connection->fetchRow($select);
        $currencyCode = $orderData['currency'] ?? '';

        $outlet2ReferenceId         = $this->getValue(self::OUTLET_REF_2, $storeId);
        $outlet2ReferenceCurrencies = $this->getValue(self::OUTLET_REF_2_CURRENCIES, $storeId) ?? '';
        $outlet2ReferenceCurrencies = explode(',', $outlet2ReferenceCurrencies);

        $trueOutletReference = $this->getOutletReferenceId($storeId);

        if ($outlet2ReferenceId && in_array($currencyCode, $outlet2ReferenceCurrencies)) {
            $trueOutletReference = $outlet2ReferenceId;
        }

        return $trueOutletReference;
    }

    /**
     * Checks debug on.
     *
     *
     */
    public function isDebugOn(?int $storeId = null): bool
    {
        return (bool)$this->getValue(Config::DEBUG, $storeId);
    }

    /**
     * Checks debug cron on.
     *
     *
     */
    public function isDebugCron(?int $storeId = null): bool
    {
        return (bool)$this->getValue(Config::DEBUG_CRON, $storeId);
    }

    /**
     * Gets capture URL.
     *
     *
     */
    public function getOrderCaptureURL(string $orderRef, string $paymentRef, ?int $storeId = null): string
    {
        $endpoint = sprintf(
            $this->getValue(Config::CAPTURE_ENDPOINT, $storeId),
            $this->getTrueOutletReferenceId($orderRef, $storeId),
            $orderRef,
            $paymentRef
        );

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets refund URL.
     *
     *
     */
    public function getOrderRefundURL(
        string $orderRef,
        string $paymentRef,
        string $transactionId,
        ?int $storeId = null
    ): string {
        $endpoint = sprintf(
            $this->getValue(Config::REFUND_ENDPOINT, $storeId),
            $this->getTrueOutletReferenceId($orderRef, $storeId),
            $orderRef,
            $paymentRef,
            $transactionId
        );

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets void URL.
     *
     *
     */
    public function getOrderVoidURL(string $orderRef, string $paymentRef, ?int $storeId = null): string
    {
        $endpoint = sprintf(
            $this->getValue(Config::VOID_ENDPOINT, $storeId),
            $this->getTrueOutletReferenceId($orderRef, $storeId),
            $orderRef,
            $paymentRef
        );

        $endpoint = str_replace('//', '/', $endpoint);

        return $this->getApiUrl($storeId) . $endpoint;
    }

    /**
     * Gets selected http version value..
     *
     *
     */
    public function getHttpVersion(?int $storeId = null): string
    {
        return (string) ($this->getValue(Config::HTTP_VERSION, $storeId) ?? '1.1');
    }

    /**
     * Gets selected custom success order state
     *
     *
     */
    public function getCustomSuccessOrderState(?int $storeId = null): ?string
    {
        return $this->getValue(Config::SUCCESS_ORDER_STATE, $storeId);
    }

    /**
     * Gets selected custom success order status
     *
     *
     */
    public function getCustomSuccessOrderStatus(?int $storeId = null): ?string
    {
        return $this->getValue(Config::SUCCESS_ORDER_STATUS, $storeId);
    }

    /**
     * Gets selected custom failed order state
     *
     *
     */
    public function getCustomFailedOrderState(?int $storeId = null): ?string
    {
        return $this->getValue(Config::FAILED_ORDER_STATE, $storeId);
    }

    /**
     * Gets selected custom failed order status
     *
     *
     */
    public function getCustomFailedOrderStatus(?int $storeId = null): ?string
    {
        return $this->getValue(Config::FAILED_ORDER_STATUS, $storeId);
    }

    /**
     * Gets Invoice Sender
     *
     *
     */
    public function getInvoiceSend(?int $storeId = null): ?bool
    {
        return $this->getValue(Config::INVOICE_EMAIL, $storeId);
    }

    /**
     * Gets Order Sender Timing
     *
     *
     */
    public function getEmailSend(?int $storeId = null): ?bool
    {
        return $this->getValue(Config::ORDER_EMAIL, $storeId);
    }

    /**
     * Gets N-Genius Refund Status
     *
     *
     */
    public function getIsNgeniusRefundStatus(?int $storeId = null): ?bool
    {
        return $this->getValue(Config::REFUND_STATUS, $storeId);
    }

    /**
     * Checks if AFT (Account Funding Transaction) is enabled.
     */
    public function isAftEnabled(?int $storeId = null): bool
    {
        return (bool)$this->getValue(Config::AFT_ENABLED, $storeId);
    }

    /**
     * Gets the PayFac Name (max 25 chars).
     */
    public function getPayFacName(?int $storeId = null): string
    {
        return (string)$this->getValue(Config::AFT_PAYFAC_NAME, $storeId);
    }

    /**
     * Gets the fallback Purpose of Payment string (max 12 chars).
     */
    public function getFallbackPurpose(?int $storeId = null): string
    {
        $value = (string)$this->getValue(Config::AFT_FALLBACK_PURPOSE, $storeId);
        return $value !== '' ? $value : 'FUNDING';
    }
}
