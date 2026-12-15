<?php

namespace NetworkInternational\NGenius\Model;

use Magento\Directory\Helper\Data;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Store\Model\ScopeInterface;
use NetworkInternational\NGenius\Model\Config\OutletCurrencies;
use Psr\Log\LoggerInterface;

class Config
{
    public const METHOD_CODE = 'ngeniusonline';
    private LoggerInterface $logger;
    private ScopeConfigInterface $scopeConfig;
    private Data $directoryHelper;
    /**
     * Currency codes supported by Ngenius methods: every currency the gateway can process.
     * Orders in currencies not routed to outlet 2 use the primary outlet.
     *
     * @var string[]
     */
    private array $supportedCurrencyCodes = OutletCurrencies::CURRENCIES;

    public function __construct(LoggerInterface $logger, ScopeConfigInterface $scopeConfig, Data $directoryHelper)
    {
        $this->logger          = $logger;
        $this->scopeConfig     = $scopeConfig;
        $this->directoryHelper = $directoryHelper;
    }

    private int $storeId;

    /**
     * Set the store ID.
     */
    public function setStoreId(int $storeId): self
    {
        $this->storeId = $storeId;

        return $this;
    }

    private string $methodCode;

    /**
     * Set the payment method.
     */
    public function setMethod(string|MethodInterface $method): self
    {
        if ($method instanceof MethodInterface) {
            $this->methodCode = $method->getCode();
        } elseif (is_string($method)) {
            $this->methodCode = $method;
        }

        return $this;
    }

    /**
     * Store ID Getter
     */
    public function getStoreId(): int
    {
        return $this->storeId;
    }

    /**
     * Check whether specified currency code is supported
     *
     *
     */
    public function isCurrencyCodeSupported(string $code, ?int $storeId = null): bool
    {
        $pre = __METHOD__ . ' : ';
        $this->logger->debug($pre . "bof and code: {$code}");

        $supported = in_array($code, $this->getSupportedCurrencyCodes($storeId), true);

        $this->logger->debug($pre . "eof and supported : " . ($supported ? 'yes' : 'no'));

        return $supported;
    }

    /**
     * Currencies N-Genius is offered for: the built-in defaults plus every currency the merchant
     * has routed to the optional second outlet.
     *
     * @return string[]
     */
    public function getSupportedCurrencyCodes(?int $storeId = null): array
    {
        $codes = $this->supportedCurrencyCodes;

        $outlet2 = (string)$this->scopeConfig->getValue(
            'payment/' . self::METHOD_CODE . '/outlet_ref_2',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($outlet2 !== '' && $outlet2 !== '0') {
            $outletCurrencies = (string)$this->scopeConfig->getValue(
                'payment/' . self::METHOD_CODE . '/outlet_ref_2_currencies',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
            foreach (explode(',', $outletCurrencies) as $currency) {
                $currency = strtoupper(trim($currency));
                if ($currency !== '') {
                    $codes[] = $currency;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Check whether method available for checkout or not
     *
     *
     */
    public function isMethodAvailable(?string $methodCode = null): bool
    {
        $methodCode = $methodCode ?: $this->methodCode;

        return $this->isMethodActive($methodCode);
    }

    /**
     * Check whether method active in configuration and supported for merchant country or not
     *
     * @param string $method Method code
     *
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function isMethodActive(string $method): bool
    {
        $isEnabled = $this->scopeConfig->isSetFlag(
            "payment/{$method}/active",
            ScopeInterface::SCOPE_STORE,
            $this->storeId
        );

        return $this->isMethodSupportedForCountry($method) && $isEnabled;
    }

    /**
     * Is Method Supported For Country
     *
     * Check whether method supported for specified country or not
     * Use $methodCode and merchant country by default
     *
     *
     */
    public function isMethodSupportedForCountry(?string $method = null, ?string $countryCode = null): bool
    {
        if ($method === null) {
            $method = $this->getMethodCode();
        }

        if ($countryCode === null) {
            $countryCode = $this->getMerchantCountry();
        }

        return in_array($method, $this->getCountryMethods($countryCode));
    }

    /**
     * Payment method instance code getter
     */
    public function getMethodCode(): string
    {
        return $this->methodCode;
    }

    /**
     * Return merchant country code, use default country if it not specified in General settings
     */
    public function getMerchantCountry(): ?string
    {
        return $this->directoryHelper->getDefaultCountry($this->storeId);
    }

    /**
     * Return list of allowed methods for specified country iso code
     *
     * @param string|null $countryCode 2-letters iso code
     *
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function getCountryMethods(?string $countryCode = null): array
    {
        $countryMethods = [
            'other' => [
                self::METHOD_CODE,
            ],

        ];
        if ($countryCode === null) {
            return $countryMethods;
        }

        return $countryMethods[$countryCode] ?? $countryMethods['other'];
    }

    /**
     * Get payment action configuration value
     */
    public function getPaymentAction(): ?string
    {
        return $this->scopeConfig->getValue(
            'payment/' . self::METHOD_CODE . '/payment_action',
            ScopeInterface::SCOPE_STORE,
            $this->storeId
        );
    }
}
