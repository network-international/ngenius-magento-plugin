<?php

namespace NetworkInternational\NGenius\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Payment\Model\InfoInterface;

/**
 * Captures AFT-specific additional data submitted at checkout and stores it
 * on the payment model so it can be retrieved later by the TokenBuilder.
 *
 * Observed event: payment_method_assign_data_ngeniusonline
 */
class PaymentDataAssignObserver implements ObserverInterface
{
    /** Keys we accept from the checkout additional_data payload */
    private const AFT_FIELDS = [
        'aft_recipient_name',
        'aft_purpose_of_payment',
    ];

    /**
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        /** @var \Magento\Framework\DataObject $data */
        $data = $observer->getEvent()->getData('data');

        /** @var InfoInterface $paymentInfo */
        $paymentInfo = $observer->getEvent()->getData('payment_model');

        if (!$data || !$paymentInfo) {
            return;
        }

        $additionalData = $data->getData('additional_data');

        if (!is_array($additionalData)) {
            return;
        }

        foreach (self::AFT_FIELDS as $field) {
            if (array_key_exists($field, $additionalData)) {
                $paymentInfo->setAdditionalInformation(
                    $field,
                    $additionalData[$field]
                );
            }
        }
    }
}

