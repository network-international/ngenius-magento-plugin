<?php

namespace NetworkInternational\NGenius\Gateway\Request;

use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Helper\Formatter;
use Magento\Store\Model\StoreManagerInterface;
use NetworkInternational\NGenius\Gateway\Config\Config;
use NetworkInternational\NGenius\Helper\Version;
use NetworkInternational\NGenius\Model\Aft\AftTokenBuilder;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusUtilities;

class PaymentRequest implements BuilderInterface
{
    use Formatter;

    protected Config $config;

    protected TokenRequest $tokenRequest;

    protected StoreManagerInterface $storeManager;

    protected Session $checkoutSession;

    protected UrlInterface $urlBuilder;

    protected AftTokenBuilder $tokenBuilder;

    /**
     * PaymentRequest constructor.
     */
    public function __construct(
        Config $config,
        TokenRequest $tokenRequest,
        StoreManagerInterface $storeManager,
        Session $checkoutSession,
        UrlInterface $urlBuilder,
        AftTokenBuilder $tokenBuilder
    ) {
        $this->config        = $config;
        $this->tokenRequest  = $tokenRequest;
        $this->storeManager  = $storeManager;
        $this->checkoutSession = $checkoutSession;
        $this->urlBuilder    = $urlBuilder;
        $this->tokenBuilder  = $tokenBuilder;
    }

    /**
     * Builds ENV request
     *
     *
     * @throws CouldNotSaveException
     */
    public function build(array $buildSubject): array
    {
        $paymentDO = SubjectReader::readPayment($buildSubject);
        $paymentDO->getPayment()->setIsTransactionPending(true);
        $order       = $paymentDO->getOrder();
        $storeId     = $order->getStoreId();
        $formatPrice = $this->formatPrice(SubjectReader::readAmount($buildSubject));
        $amount      = ValueFormatter::floatToIntRepresentation($order->getCurrencyCode(), $formatPrice);

        if ($this->config->isComplete($storeId)) {
            $this->setTableData($order);

            return [
                'token'   => $this->tokenRequest->getAccessToken($storeId),
                'request' => $this->getBuildArray($order, $storeId, $amount, null, $paymentDO->getPayment())
            ];
        } else {
            throw new CouldNotSaveException(__('Invalid configuration.'));
        }
    }

    /**
     * Set Table Data
     *
     * @param object $order
     */
    protected function setTableData($order): void
    {
        $data = [
            'order_id' => $order->getOrderIncrementId(),
            'currency' => $order->getCurrencyCode(),
            'amount'   => $order->getGrandTotalAmount()
        ];
        $this->checkoutSession->setTableData($data);
    }

    /**
     * Gets array of data for API request
     *
     * @param object                                    $order
     * @param int                                       $storeId
     * @param float                                     $amount
     * @param string|null                               $action
     * @param \Magento\Payment\Model\InfoInterface|null $payment
     */
    public function getBuildArray($order, $storeId, $amount, $action = null, $payment = null): array
    {
        $currencyCode = $order->getOrderCurrencyCode();
        $countryCode  = $order->getBillingAddress()->getCountryId();
        $utilities    = new NgeniusUtilities();
        // The cancel link only works for the shopper it was issued to: the token is kept in
        // their session and checked when they come back from the payment page
        $cancelToken = bin2hex(random_bytes(16));
        $this->checkoutSession->setNgeniusCancelToken($cancelToken);
        $this->checkoutSession->setNgeniusCancelOrderId((string)$order->getRealOrderId());
        $cancelUrl   = $this->urlBuilder->getDirectUrl(
            "networkinternational/ngeniusonline/cancel/token/" . $cancelToken
        );

        $data = [
            'action'                 => $action,
            'amount'                 => [
                'currencyCode' => $currencyCode,
                'value'        => $amount,
            ],
            'merchantAttributes'     => [
                'redirectUrl'          => $this->urlBuilder->getDirectUrl(
                    "networkinternational/ngeniusonline/payment"
                ),
                'skipConfirmationPage' => true,
                'cancelUrl'            => $cancelUrl,
                'cancelText'           => (string)__('Continue Shopping')
            ],
            'merchantOrderReference' => $order->getRealOrderId(),
            'emailAddress'           => $order->getBillingAddress()->getEmail(),
            'billingAddress'         => [
                'firstName'   => $order->getBillingAddress()->getFirstName(),
                'lastName'    => $order->getBillingAddress()->getLastName(),
                'address1'    => $order->getBillingAddress()->getStreetLine(1),
                'address2'    => $order->getBillingAddress()->getStreetLine(2),
                'city'        => $order->getBillingAddress()->getCity(),
                'stateCode'   => $order->getBillingAddress()->getRegion(),
                'postalCode'  => $order->getBillingAddress()->getPostcode(),
                'countryCode' => $countryCode,

            ],
            'phoneNumber'            => [
                'countryCode' => $utilities->getCountryTelephonePrefix($countryCode),
                'subscriber'  => $order->getBillingAddress()->getTelephone(),
            ],
            'merchantDefinedData'    => [
                'pluginName'    => 'magento-2',
                'pluginVersion' => Version::MODULE_VERSION
            ]
        ];

        // Inject AFT token payload when AFT is enabled and a payment model is available
        if ($payment !== null) {
            $aftPayload = $this->tokenBuilder->buildAftPayload($payment, $storeId);
            if (!empty($aftPayload)) {
                $data['aftInternationalData'] = $aftPayload;
            }
        }

        return [
            'data'   => $data,
            'method' => \Laminas\Http\Request::METHOD_POST,
            'uri'    => $this->config->getOrderRequestURL($storeId, $action, $currencyCode),
        ];
    }
}
