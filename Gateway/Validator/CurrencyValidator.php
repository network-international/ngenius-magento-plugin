<?php

namespace NetworkInternational\NGenius\Gateway\Validator;

use Magento\Payment\Gateway\Validator\AbstractValidator;
use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use NetworkInternational\NGenius\Model\Config;

/**
 * Validates that the current quote currency is supported by N-Genius.
 */
class CurrencyValidator extends AbstractValidator
{
    private Config $config;

    public function __construct(
        ResultInterfaceFactory $resultFactory,
        Config $config
    ) {
        parent::__construct($resultFactory);
        $this->config = $config;
    }

    /**
     * Validates whether the currency is supported by N-Genius.
     *
     * @param array $validationSubject Contains 'currency' (string) and optionally 'storeId'.
     */
    public function validate(array $validationSubject): ResultInterface
    {
        $currencyCode = $validationSubject['currency'] ?? '';
        $storeId      = isset($validationSubject['storeId']) ? (int)$validationSubject['storeId'] : null;

        if ($currencyCode && !$this->config->isCurrencyCodeSupported($currencyCode, $storeId)) {
            return $this->createResult(
                false,
                [__('N-Genius does not support the currency: %1.', $currencyCode)]
            );
        }

        return $this->createResult(true);
    }
}

