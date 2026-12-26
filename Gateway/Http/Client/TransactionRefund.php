<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

/*
 * Class TransactionRefund
 */

use Magento\Framework\Exception\LocalizedException;
use NetworkInternational\NGenius\Setup\Patch\Data\DataPatch;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\Processor\TransactionProcessor;

class TransactionRefund extends PaymentTransaction
{
    /**
     * Refund states that mean the gateway did not, and will not, refund the money
     */
    private const FAILED_REFUND_STATES = ['FAILED', 'DECLINED', 'REJECTED', 'CANCELLED'];

    /**
     * Processing of API response
     *
     *
     * @throws LocalizedException
     */
    protected function postProcess(string $responseEnc): ?array
    {
        $responseArray = json_decode($responseEnc, true);

        // Nothing is recorded unless the gateway accepts the refund. Throwing here stops Magento
        // from creating the credit memo.
        if (!is_array($responseArray)) {
            // The refund was sent and no readable reply came back: it may have been applied
            if (!$this->wasNotSent($responseEnc)) {
                throw new LocalizedException(
                    __(
                        'N-Genius did not confirm the refund, so no credit memo has been created. The refund '
                        . 'may still have been applied: check the transaction in the N-Genius portal before '
                        . 'retrying.'
                    )
                );
            }

            throw new LocalizedException(
                __('This invoice has not been refunded: empty or invalid response from N-Genius.')
            );
        }

        if (isset($responseArray['errors']) && is_array($responseArray['errors'])) {
            throw new LocalizedException(
                __(
                    'This invoice has not been refunded: '
                    . ($responseArray['errors'][0]['message'] ?? 'Unknown error')
                )
            );
        } else {
            $state = (string)($responseArray['state'] ?? '');

            $refunds    = $responseArray['_embedded']['cnp:refund'] ?? null;
            $hasRefunds = is_array($refunds) && $refunds !== [] && is_array(end($refunds));

            // An unsettled payment is reversed in full and the response lists no refund
            $isReversal = $state === 'REVERSED' && !$hasRefunds;

            if (!$hasRefunds && !$isReversal) {
                throw new LocalizedException(
                    __('This invoice has not been refunded: N-Genius returned no refund transaction.')
                );
            }

            $transactionProcessor = new TransactionProcessor($responseArray);

            $lastRefundTransaction = $hasRefunds ? $transactionProcessor->getLastRefundTransaction() : [];
            $lastRefundState       = strtoupper((string)($lastRefundTransaction['state'] ?? ''));

            // A refund the gateway has accepted but not finished yet is still recorded, as a
            // retry would refund the customer twice
            $hasFailed = $lastRefundState === '' || in_array($lastRefundState, self::FAILED_REFUND_STATES, true);

            if ($hasRefunds && $hasFailed) {
                throw new LocalizedException(
                    __(
                        'The refund was not successful at N-Genius (state: %1), so it has not been recorded.',
                        $lastRefundState !== '' ? $lastRefundState : 'unknown'
                    )
                );
            }

            $collection = $this->coreFactory->create()
                ->getCollection()
                ->addFieldToFilter('reference', (string)($responseArray['orderReference'] ?? ''));

            $orderItem = $collection->getFirstItem();

            $transactionId = $transactionProcessor->getTransactionID($lastRefundTransaction);

            $currencyCode = (string)($orderItem->getData('currency')
                ?: ($responseArray['amount']['currencyCode'] ?? ''));

            $capturedAmount     = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $transactionProcessor->getTotalCaptured()
            );
            $totalRefunded      = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $transactionProcessor->getTotalRefunded()
            );
            $lastRefundedAmount = $isReversal ? $totalRefunded : ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $transactionProcessor->getTransactionAmount($lastRefundTransaction)
            );

            $storedCapturedAmount = (float)$orderItem->getData('captured_amt');

            // Both gateway figures are running totals, so they are compared with each other. The
            // stored amount has already been reduced by earlier refunds. A purchase may list no
            // capture, in which case the whole payment was captured.
            $originalCapturedAmount = $capturedAmount > 0
                ? (float)$capturedAmount
                : (float)$orderItem->getData('amount');

            if ($totalRefunded <= 0) {
                $orderStatus       = $this->orderStatus[7]['status'];
                $remainingCaptured = $storedCapturedAmount;
            } elseif ($totalRefunded >= $originalCapturedAmount) {
                $orderStatus       = $this->orderStatus[7]['status'];
                $remainingCaptured = 0;
            } else {
                $orderStatus       = $this->orderStatus[8]['status'];
                $remainingCaptured = $originalCapturedAmount - $totalRefunded;
            }

            // Only an existing row is updated: saving an unloaded model would insert a new one
            if ($orderItem->getId()) {
                $orderItem->setCapturedAmt($remainingCaptured);
                $orderItem->setState(DataPatch::STATE);
                $orderItem->setStatus($orderStatus);
                $orderItem->save();
            }

            return [
                'result' => [
                    'total_refunded' => $totalRefunded,
                    'refunded_amt'   => $lastRefundedAmount,
                    'state'          => $state,
                    'order_status'   => $orderStatus,
                    'payment_id'     => $transactionId
                ]
            ];
        }
    }
}
