<?php

namespace NetworkInternational\NGenius\Block;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Block\ConfigurableInfo;
use Magento\Sales\Api\Data\OrderInterface;
use NetworkInternational\NGenius\Gateway\Http\Client\PaymentTransaction;
use NetworkInternational\NGenius\Gateway\Request\PaymentRequest;
use NetworkInternational\NGenius\Gateway\Request\TokenRequest;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

/**
 * Class Info
 */
class Ngenius extends ConfigurableInfo
{
    /**
     * @var \NetworkInternational\NGenius\Gateway\Request\PaymentRequest
     */
    public $paymentRequest;
    /**
     * @var \NetworkInternational\NGenius\Gateway\Http\Client\PaymentTransaction
     */
    public $paymentTransaction;
    protected Session $checkoutSession;

    protected OrderInterface $orderFactory;

    protected TokenRequest $tokenRequest;

    /**
     * @var Config
     */
    protected Config $config;

    protected ScopeConfigInterface $scopeConfig;

    /**
     * @var array|string[]
     */
    private array $allowedActions = ['PURCHASE', 'AUTH', 'SALE'];

    /**
     * Ngenius constructor.
     */
    public function __construct(
        OrderInterface $orderInterface,
        TokenRequest $tokenRequest,
        ScopeConfigInterface $scopeConfig,
        Session $checkoutSession,
        PaymentRequest $paymentRequest,
        PaymentTransaction $paymentTransaction
    ) {
        $this->checkoutSession    = $checkoutSession;
        $this->orderFactory       = $orderInterface;
        $this->tokenRequest       = $tokenRequest;
        $this->scopeConfig        = $scopeConfig;
        $this->paymentRequest     = $paymentRequest;
        $this->paymentTransaction = $paymentTransaction;
    }

    /**
     * Retrieves Pay Page URL
     *
     *
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     */
    public function getPaymentUrl(string $ngeniusPaymentAction): array
    {
        $checkoutSession = $this->checkoutSession;
        $return          = [];

        if ($incrementId = $checkoutSession->getLastRealOrderId()) {
            $order = $this->orderFactory->loadByIncrementId($incrementId);

            $storeId = $order->getStoreId();
            $amount  = ValueFormatter::floatToIntRepresentation(
                $order->getOrderCurrencyCode(),
                $order->getGrandTotal()
            );

            if (in_array($ngeniusPaymentAction, $this->allowedActions)) {
                $requestData = [
                    'token'   => $this->tokenRequest->getAccessToken($storeId),
                    'request' => $this->paymentRequest->getBuildArray(
                        $order,
                        $storeId,
                        $amount,
                        $ngeniusPaymentAction,
                        $order->getPayment()
                    )
                ];

                $data = $this->paymentTransaction->placeRequest($requestData);

                if (isset($data['payment_url'])) {
                    $return = ['url' => $data['payment_url']];
                } elseif (isset($data['message'])) {
                    $return = ['exception' => new LocalizedException(__($data['message']))];
                } else {
                    // A reply that cannot be read (gateway error page, empty body) is a failed order create
                    $return = [
                        'exception' => new LocalizedException(
                            __('The payment could not be started: empty or invalid response from N-Genius.')
                        )
                    ];
                }
            } else {
                $return = ['exception' => new LocalizedException(__('Invalid configuration.'))];
            }
        }

        return $return;
    }
}
