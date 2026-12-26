<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

/*
 * Class TransactionCapture
 */

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\Processor\TransactionProcessor;

class TransactionCapture extends PaymentTransaction
{
    private const PARTIAL_CAPTURED_STATUS = 'ngenius_partially_captured';

    /**
     * Processing of API response
     *
     *
     * @throws NoSuchEntityException
     * @throws LocalizedException
     */
    protected function postProcess(string $responseEnc): ?array
    {
        $responseArray = json_decode($responseEnc, true);

        // Nothing is recorded unless the gateway confirms the capture. Throwing here stops
        // Magento from marking the invoice as paid.
        if (!is_array($responseArray)) {
            // The capture was sent and no readable reply came back: it may have been applied
            if (!$this->wasNotSent($responseEnc)) {
                throw new LocalizedException(
                    __(
                        'N-Genius did not confirm the capture, so the invoice has not been created. The capture '
                        . 'may still have been applied: check the transaction in the N-Genius portal before '
                        . 'retrying.'
                    )
                );
            }

            throw new LocalizedException(
                __('This invoice has not been captured: empty or invalid response from N-Genius.')
            );
        }

        if (isset($responseArray['errors']) && is_array($responseArray['errors'])) {
            throw new LocalizedException(
                __(
                    'This invoice has not been captured: %1',
                    $responseArray['errors'][0]['message'] ?? 'Unknown error'
                )
            );
        } else {
            $captures = $responseArray['_embedded']['cnp:capture'] ?? null;
            if (!is_array($captures) || $captures === [] || !is_array(end($captures))) {
                throw new LocalizedException(
                    __('This invoice has not been captured: N-Genius returned no capture transaction.')
                );
            }

            $transactionProcessor = new TransactionProcessor($responseArray);
            $totalCapturedAmount  = $transactionProcessor->getTotalCaptured();
            $lastTransaction      = $transactionProcessor->getLastCaptureTransaction();
            $transactionId        = $transactionProcessor->getTransactionId($lastTransaction);

            // Zero unless the capture is successful (or requested, for China UnionPay)
            if ($transactionProcessor->getTransactionAmount($lastTransaction) <= 0) {
                throw new LocalizedException(
                    __(
                        'The capture was not successful at N-Genius (state: %1), so it has not been recorded.',
                        (string)($lastTransaction['state'] ?? 'unknown')
                    )
                );
            }

            $currencyCode        = $lastTransaction['amount']['currencyCode'] ?? '';
            $totalCapturedAmount = ($totalCapturedAmount > 0) ? ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $totalCapturedAmount
            ) : 0;

            $lastCaptureState = (string)($lastTransaction['state'] ?? '');
            $capturedAmount   = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $transactionProcessor->getTransactionAmount($lastTransaction)
            );

            $collection = $this->coreFactory->create()->getCollection()->addFieldToFilter(
                'reference',
                (string)($responseArray['orderReference'] ?? '')
            );
            $orderItem  = $collection->getFirstItem();

            $storeId = $this->storeManager->getStore()->getId();

            if ($this->config->getCustomSuccessOrderStatus($storeId) != null) {
                $status = $this->config->getCustomSuccessOrderStatus($storeId);
            } else {
                $status = 'processing';
            }

            $authorisedAmount   = (float)$orderItem->getData('amount');
            $isPartiallyCaptured = $totalCapturedAmount > 0
                && $authorisedAmount > 0
                && $totalCapturedAmount < $authorisedAmount;

            if ($isPartiallyCaptured) {
                $status = self::PARTIAL_CAPTURED_STATUS;
            }

            $state = (string)($responseArray['state'] ?? '');

            // Only an existing row is updated: saving an unloaded model would insert a new one
            if ($orderItem->getId()) {
                $orderItem->setState($state);
                $orderItem->setStatus($status);
                $orderItem->setCapturedAmt($totalCapturedAmount);

                // KSA wallet metadata: direct capture responses typically omit the root level
                // isSaudiPaymentEnabled / isSamsungPayV2 flags, but may include the masked
                // virtual PAN under the root `paymentMethod` node. Only set fields that were
                // actually present in the response so existing DB values are preserved.
                foreach ($this->ksaWalletDataExtractor->extract($responseArray) as $field => $value) {
                    $orderItem->setData($field, $value);
                }

                $orderItem->save();
            }

            return [
                'result' => [
                    'total_captured' => $totalCapturedAmount,
                    'captured_amt'   => $totalCapturedAmount,
                    'last_captured_amt' => $capturedAmount,
                    'last_capture_state' => $lastCaptureState,
                    'state'          => $state,
                    'order_status'   => $status,
                    'payment_id'     => $transactionId
                ]
            ];
        }
    }
}
