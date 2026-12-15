<?php

namespace NetworkInternational\NGenius\Model\Aft;

use Magento\Payment\Model\InfoInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;

/**
 * Builds the AFT (Account Funding Transaction) payload for the
 * `aftInternationalData` node required in cross-border API requests.
 *
 * Field reference:
 *  senderName             – Billing First + Last   (30 chars AN)
 *  senderAddress          – Billing Street         (35 chars AN)
 *  senderCity             – Billing City           (35 chars AN)
 *  senderCountry          – Billing Country code
 *  recipientName          – Checkout user input    (30 chars AN)
 *  purposeOfPayment       – User input / Fallback  (12 chars AN)
 *  paymentFacilitatorName – Admin PayFac Name      (25 chars AN)
 *  accountOwnerFirstName  – Parsed Billing First   (35 chars AN)
 *  accountOwnerMiddleName – Parsed Billing Middle  (35 chars AN)
 *  accountOwnerLastName   – Parsed Billing Last    (35 chars AN)
 */
class AftTokenBuilder
{
    private Config $config;

    private NameParser $nameParser;

    public function __construct(Config $config, NameParser $nameParser)
    {
        $this->config     = $config;
        $this->nameParser = $nameParser;
    }

    /**
     * Returns the complete AFT payload map, or an empty array when AFT is disabled.
     *
     * @param InfoInterface $payment
     * @param int|null      $storeId
     * @return array
     */
    public function buildAftPayload(InfoInterface $payment, ?int $storeId = null): array
    {
        if (!$this->config->isAftEnabled($storeId)) {
            return [];
        }

        $order          = $payment->getOrder();
        $billingAddress = $order->getBillingAddress();

        // ── Recipient Name & Purpose of Payment (from checkout additional data) ──
        $recipientName = (string)($payment->getAdditionalInformation('aft_recipient_name') ?? '');
        $purposeInput  = (string)($payment->getAdditionalInformation('aft_purpose_of_payment') ?? '');

        $purposeOfPayment = trim($purposeInput) !== ''
            ? $purposeInput
            : $this->config->getFallbackPurpose($storeId);

        // ── Sender Name (Billing First + Last, max 30) ──
        $senderFullName = trim(
            $billingAddress->getFirstname() . ' ' . $billingAddress->getLastname()
        );
        $senderName = $this->nameParser->cleanAndTruncate($senderFullName, 30);

        // ── Sender Address (Street lines only, max 35) ──
        $streets    = $billingAddress->getStreet();
        $streetLine = is_array($streets) ? implode(' ', $streets) : (string)$streets;
        $senderAddress = $this->nameParser->cleanAndTruncate(trim($streetLine), 35);

        // ── Sender City & Country (separate API fields) ──
        $senderCity    = $this->nameParser->cleanAndTruncate((string)$billingAddress->getCity(), 35);
        $senderCountry = (string)$billingAddress->getCountryId();

        // ── Clean recipient / purpose ──
        $recipientNameClean = $this->nameParser->cleanAndTruncate($recipientName, 30);
        $purposeClean       = $this->nameParser->cleanAndTruncate($purposeOfPayment, 12);

        // ── Parsed Name Components ──
        $parsedNames = $this->nameParser->parseBillingName(
            (string)$billingAddress->getFirstname(),
            (string)$billingAddress->getMiddlename(),
            (string)$billingAddress->getLastname()
        );

        $payload = [
            'senderName'             => $senderName,
            'senderAddress'          => $senderAddress,
            'senderCity'             => $senderCity,
            'senderCountry'          => $senderCountry,
            'recipientName'          => $recipientNameClean,
            'purposeOfPayment'       => $purposeClean,
            'accountOwnerFirstName'  => $parsedNames['first'],
            'accountOwnerMiddleName' => $parsedNames['mid'],
            'accountOwnerLastName'   => $parsedNames['last'],
        ];

        // Only include paymentFacilitatorName when configured
        $payFacName = $this->nameParser->cleanAndTruncate($this->config->getPayFacName($storeId), 25);
        if ($payFacName !== '') {
            $payload['paymentFacilitatorName'] = $payFacName;
        }

        return $payload;
    }
}

