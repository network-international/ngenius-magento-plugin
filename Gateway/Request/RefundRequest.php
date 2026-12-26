<?php

namespace NetworkInternational\NGenius\Gateway\Request;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Helper\Formatter;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Helper\Version;
use NetworkInternational\NGenius\Model\CoreFactory;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\Processor\RefundProcessor;

/**
 * Class responsible for generating refund request structure
 *
 * Class RefundRequest
 */
class RefundRequest implements BuilderInterface
{
    use Formatter;

    protected Config $config;

    protected TokenRequest $tokenRequest;

    protected StoreManagerInterface $storeManager;

    protected CoreFactory $coreFactory;

    protected OrderInterface $orderInterface;

    /**
     * RefundRequest constructor.
     */
    public function __construct(
        Config $config,
        TokenRequest $tokenRequest,
        StoreManagerInterface $storeManager,
        CoreFactory $coreFactory,
        OrderInterface $orderInterface
    ) {
        $this->config         = $config;
        $this->tokenRequest   = $tokenRequest;
        $this->storeManager   = $storeManager;
        $this->coreFactory    = $coreFactory;
        $this->orderInterface = $orderInterface;
    }

    /**
     * Builds ENV request
     *
     *
     * @throws \Magento\Framework\Exception\CouldNotSaveException
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function build(array $buildSubject): array
    {
        $paymentDO = SubjectReader::readPayment($buildSubject);
        $payment   = $paymentDO->getPayment();
        $order     = $paymentDO->getOrder();
        $storeId   = $order->getStoreId();

        $paymentResult = json_decode($payment->getAdditionalInformation('paymentResult'));

        $transactionId  = $paymentResult->reference;
        $orderReference = $paymentResult->orderReference;

        if (!$transactionId) {
            throw new LocalizedException(__('No capture transaction to proceed refund.'));
        }

        $incrementId = $order->getOrderIncrementId();

        $order_details = $this->orderInterface->loadByIncrementId($incrementId);

        $formatPrice  = $this->formatPrice(SubjectReader::readAmount($buildSubject));
        $currencyCode = $order_details->getOrderCurrencyCode();
        $amount       = ValueFormatter::floatToIntRepresentation($currencyCode, $formatPrice);

        $token = $this->tokenRequest->getAccessToken($storeId);
        list($refund_url, $method, $error) = $this->getRefundUrl($token, $orderReference, (int)$amount);

        if ($error) {
            throw new LocalizedException(__($error));
        }

        if ($this->config->isComplete($storeId)) {
            return [
                'token'   => $token,
                'request' => [
                    'data'   => [
                        'amount'              => [
                            'currencyCode' => $currencyCode,
                            'value'        => $amount
                        ],
                        'merchantDefinedData' => [
                            'pluginName'    => 'magento-2',
                            'pluginVersion' => Version::MODULE_VERSION
                        ]
                    ],
                    'method' => $method,
                    'uri'    => $refund_url
                ]
            ];
        } else {
            throw new LocalizedException(__('Invalid configuration.'));
        }
    }

    /**
     * Retrieves the refund object response and processes refund URL
     *
     *
     * @return array Get response from api for order ref code end
     * Get response from api for order ref code end
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getRefundUrl(string $token, string $order_ref, ?int $amount = null): array
    {
        $method = "POST";

        $response = $this->getResponseApi($token, $order_ref);

        if (isset($response->errors)) {
            return [null, null, $response->errors[0]->message];
        }

        // A reply that cannot be read (network failure, timeout, gateway error page) stops the
        // refund before anything is sent
        $payment = is_object($response) ? ($response->_embedded->payment[0] ?? null) : null;

        if (!is_object($payment)) {
            throw new LocalizedException(
                __('This invoice has not been refunded: empty or invalid response from N-Genius.')
            );
        }

        $refund_url = RefundProcessor::extractUrl($payment);

        // Before settlement the gateway may offer only a reversal (cnp:cancel) and no refund link.
        // The library no longer returns that link (1.4.0), so it is chosen here, and only when the
        // payment has no refund link and no capture to build one from. A store still running an
        // older library may be handed the reversal link directly.
        $reversalUrl   = $payment->_links->{'cnp:cancel'}->href ?? null;
        $paymentAmount = $payment->amount->value ?? null;
        $onlyReversal  = ($payment->state ?? '') === 'PURCHASED'
            && !isset($payment->_links->{'cnp:refund'}->href)
            && !isset($payment->_embedded->{'cnp:capture'}[0]);
        $isReversal    = $reversalUrl !== null && ($onlyReversal || $refund_url === $reversalUrl);

        if ($isReversal) {
            $refund_url = $reversalUrl;
        }

        if (!$refund_url) {
            // Typically the retry of a reversal that N-Genius applied without confirming it
            if (($payment->state ?? '') === 'REVERSED') {
                throw new LocalizedException(
                    __(
                        'N-Genius reports this payment as already reversed, so nothing has been sent. Check the '
                        . 'transaction in the N-Genius portal and record the refund with an offline credit memo.'
                    )
                );
            }

            throw new LocalizedException(__('Refund data not found.'));
        }

        // A reversal always returns the whole payment. A smaller credit memo must not be
        // recorded against it.
        if ($isReversal && $amount !== null && $paymentAmount !== null && $amount < (int)$paymentAmount) {
            throw new LocalizedException(
                __(
                    'This payment has not been settled yet, so N-Genius can only reverse it in full. '
                    . 'Refund the full amount, or refund part of it once the payment has settled.'
                )
            );
        }

        return [$refund_url, $method, null];
    }

    /**
     * Gets API response
     *
     *
     * @throws NoSuchEntityException
     */
    public function getResponseApi(
        string $token,
        string $order_ref
    ): mixed {
        $url = $this->config->getFetchRequestURL($order_ref);

        $storeId             = $this->storeManager->getStore()->getId();
        $ngeniusHttpTransfer = new NgeniusHTTPTransfer($url, $this->config->getHttpVersion($storeId));
        $ngeniusHttpTransfer->setMethod('GET');
        $ngeniusHttpTransfer->setPaymentHeaders($token);
        $response = NgeniusHTTPCommon::placeRequest($ngeniusHttpTransfer);

        return json_decode($response);
    }
}
