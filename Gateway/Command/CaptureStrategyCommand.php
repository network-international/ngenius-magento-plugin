<?php

namespace NetworkInternational\NGenius\Gateway\Command;

use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Helper\ContextHelper;
use Magento\Payment\Gateway\Helper\SubjectReader;

/**
 * Payment process strategy for orders
 *
 * Class CaptureStrategyCommand
 */
class CaptureStrategyCommand implements CommandInterface
{
    /**
     * N-Genius capture
     */
    public const CAPTURE = 'settlement';

    private CommandPoolInterface $commandPool;

    /**
     * Constructor
     */
    public function __construct(
        CommandPoolInterface $commandPool
    ) {
        $this->commandPool = $commandPool;
    }

    /**
     * @inheritdoc
     */
    public function execute(array $commandSubject): void
    {
        $paymentDO = SubjectReader::readPayment($commandSubject);
        $command   = $this->getCommand($paymentDO);
        if ($command && $command !== "authorize" && $command !== "order") {
            $this->commandPool->get($command)->execute($commandSubject);
        } else {
            $payment = $paymentDO->getPayment();
            $payment->setIsTransactionPending(true);
        }
    }

    /**
     * Gets command name.
     *
     *
     * @return string||null
     */
    private function getCommand(PaymentDataObjectInterface $paymentDO): ?string
    {
        $payment = $paymentDO->getPayment();
        ContextHelper::assertOrderPayment($payment);

        if ($payment->getAuthorizationTransaction()) {
            return self::CAPTURE;
        }
        return null;
    }
}
