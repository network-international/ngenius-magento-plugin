<?php

namespace NetworkInternational\NGenius\Gateway\Validator;

use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Payment\Gateway\Validator\AbstractValidator;
use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Validate and processes order capture
 *
 * Class CaptureValidator
 */
class CaptureValidator extends AbstractValidator
{
    private const PARTIAL_CAPTURED_STATUS = 'ngenius_partially_captured';

    protected OrderRepositoryInterface $orderRepository;
    protected BuilderInterface $transactionBuilder;

    protected OrderFactory $orderFactory;

    /**
     * CaptureValidator constructor.
     */
    public function __construct(
        ResultInterfaceFactory $resultFactory,
        BuilderInterface $transactionBuilder,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository
    ) {
        $this->transactionBuilder = $transactionBuilder;
        $this->orderFactory       = $orderFactory;
        $this->orderRepository    = $orderRepository;
        parent::__construct($resultFactory);
    }

    /**
     * Performs validation of result code
     *
     * @param array $validationSubject The validation subject containing response and payment data.
     *
     * @return ResultInterface The validation result.
     */
    public function validate(array $validationSubject): ResultInterface
    {
        $response     = SubjectReader::readResponse($validationSubject);
        $paymentDO    = SubjectReader::readPayment($validationSubject);
        $payment      = $paymentDO->getPayment();
        $orderAdapter = $paymentDO->getOrder();

        $order = $this->orderRepository->get($orderAdapter->getId());

        if (!isset($response['result']) || !is_array($response['result'])) {
            return $this->createResult(
                false,
                [__('Invalid capture transaction.')]
            );
        } elseif (($response['result']['last_capture_state'] ?? '') !== 'SUCCESS') {
            return $this->createResult(
                false,
                [__('The capture was not successful at N-Genius, so it has not been recorded.')]
            );
        } else {
            $totalCapturedAmount = (float)($response['result']['captured_amt'] ?? 0);
            $lastCapturedAmount  = (float)($response['result']['last_captured_amt'] ?? $totalCapturedAmount);
            $isPartialCapture    = ($response['result']['order_status'] ?? '') === self::PARTIAL_CAPTURED_STATUS;

            $paymentData = [
                'Captured Amount'       => $order->getBaseCurrency()->formatTxt($totalCapturedAmount),
                'Captured This Request' => $order->getBaseCurrency()->formatTxt($lastCapturedAmount),
            ];
            $payment->setTransactionId($response['result']['payment_id']);
            $transaction = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($response['result']['payment_id'])
                ->setAdditionalInformation(
                    [Transaction::RAW_DETAILS => $paymentData]
                )
                ->setFailSafe(true)
                ->build(
                    TransactionInterface::TYPE_CAPTURE
                );
            $payment->addTransactionCommentsToOrder($transaction, null);

            if ($isPartialCapture) {
                $order->setState(Order::STATE_PROCESSING);
                $order->setStatus(self::PARTIAL_CAPTURED_STATUS);
                $historyMessage = __(
                    'Partial capture processed: %1 captured in this request. Total captured amount: %2.',
                    $order->getBaseCurrency()->formatTxt($lastCapturedAmount),
                    $order->getBaseCurrency()->formatTxt($totalCapturedAmount)
                );
            } else {
                $order->setState($order->canShip() ? Order::STATE_PROCESSING : Order::STATE_COMPLETE);
                $order->setStatus($response['result']['order_status']);
                $historyMessage = __(
                    'Capture processed successfully. Captured amount: %1.',
                    $order->getBaseCurrency()->formatTxt($lastCapturedAmount)
                );
            }

            $this->orderRepository->save($order);
            $order->addStatusToHistory(
                $response['result']['order_status'],
                $historyMessage,
                false
            );
            $this->orderRepository->save($order);

            return $this->createResult(true, []);
        }
    }
}
