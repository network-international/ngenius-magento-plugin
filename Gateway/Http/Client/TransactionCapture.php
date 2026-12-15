<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

/*
 * Class TransactionCapture
 */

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
     */
    protected function postProcess(string $responseEnc): ?array
    {
        $responseArray = json_decode($responseEnc, true);

        // An empty, invalid or scalar body cannot be processed. An empty array (not null) lets
        // CaptureValidator reject it with "Invalid capture transaction." instead of a TypeError.
        if (!is_array($responseArray)) {
            return [];
        }

        if (isset($responseArray['errors']) && is_array($responseArray['errors'])) {
            return null;
        } else {
            $transactionProcessor = new TransactionProcessor($responseArray);
            $totalCapturedAmount  = $transactionProcessor->getTotalCaptured();
            $lastTransaction      = $transactionProcessor->getLastCaptureTransaction();
            $transactionId        = $transactionProcessor->getTransactionId($lastTransaction);

            $currencyCode        = $lastTransaction['amount']['currencyCode'] ?? '';
            $totalCapturedAmount = ($totalCapturedAmount > 0) ? ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $totalCapturedAmount
            ) : 0;

            $capturedAmount = 0;
            $lastCaptureState = (string)($lastTransaction['state'] ?? '');
            if (isset($lastTransaction['state'])
                && ($lastTransaction['state'] == 'SUCCESS')
                && isset($lastTransaction['amount']['value'])
            ) {
                $capturedAmount = ValueFormatter::intToFloatRepresentation(
                    $currencyCode,
                    $transactionProcessor->getTransactionAmount($lastTransaction)
                );
                // Kept numeric on purpose: CaptureValidator formats it for display
            }

            $collection = $this->coreFactory->create()->getCollection()->addFieldToFilter(
                'reference',
                $responseArray['orderReference']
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

            $state = $responseArray['state'];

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
