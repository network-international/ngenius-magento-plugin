<?php

namespace NetworkInternational\NGenius\Service;

/**
 * Class KsaWalletDataExtractor
 *
 * Safely extracts KSA wallet related metadata (Saudi payment / Samsung Pay V2 flags and the
 * masked virtual PAN) from N-Genius API response payloads.
 *
 * Handles both known response shapes:
 *  - Order level responses (AUTH / PURCHASE / GET order), where the flags live at the JSON
 *    root and the masked virtual pan is nested under `_embedded.payment[0].paymentMethod`.
 *  - Direct payment / capture responses (PUT / POST .../captures), where the masked virtual
 *    pan lives at the JSON root under `paymentMethod` and the root level flags are typically
 *    absent.
 *
 * All extraction uses null-coalescing so that missing keys (non-wallet / UAE orders) never
 * trigger undefined index notices, warnings or exceptions.
 */
class KsaWalletDataExtractor
{
    public const NGENIUS_EMBEDED = '_embedded';

    /**
     * Column name for the "is Saudi payment enabled" flag.
     */
    public const FIELD_IS_SAUDI_PAYMENT_ENABLED = 'is_saudi_payment_enabled';

    /**
     * Column name for the "is Samsung Pay V2" flag.
     */
    public const FIELD_IS_SAMSUNG_PAY_V2 = 'is_samsung_pay_v2';

    /**
     * Column name for the masked virtual PAN.
     */
    public const FIELD_MASKED_VIRTUAL_PAN = 'masked_virtual_pan';

    /**
     * Extracts KSA wallet metadata from any incoming N-Genius response array.
     *
     * The returned array only ever contains keys with non-null values, so it can be safely
     * merged/array_filter'd into an update payload without overwriting existing database
     * values with null when a field is absent from the current response (e.g. a capture
     * response that omits the root level KSA flags).
     *
     * @param array $response Raw, decoded N-Genius API response.
     *
     * @return array{
     *     is_saudi_payment_enabled?: bool,
     *     is_samsung_pay_v2?: bool,
     *     masked_virtual_pan?: string
     * }
     */
    public function extract(array $response): array
    {
        $data = [];

        $isSaudiPaymentEnabled = $response['isSaudiPaymentEnabled'] ?? null;
        if ($isSaudiPaymentEnabled !== null) {
            $data[self::FIELD_IS_SAUDI_PAYMENT_ENABLED] = (bool)$isSaudiPaymentEnabled;
        }

        $isSamsungPayV2 = $response['isSamsungPayV2'] ?? null;
        if ($isSamsungPayV2 !== null) {
            $data[self::FIELD_IS_SAMSUNG_PAY_V2] = (bool)$isSamsungPayV2;
        }

        $maskedVirtualPan = $this->extractMaskedVirtualPan($response);
        if ($maskedVirtualPan !== null) {
            $data[self::FIELD_MASKED_VIRTUAL_PAN] = $maskedVirtualPan;
        }

        return $data;
    }

    /**
     * Extracts the masked virtual PAN, checking both the order level embedded payment
     * structure and the direct payment/capture root `paymentMethod` structure.
     *
     * @param array $response Raw, decoded N-Genius API response.
     *
     * @return string|null
     */
    private function extractMaskedVirtualPan(array $response): ?string
    {
        $embedded = self::NGENIUS_EMBEDED;

        $maskedVirtualPan = $response[$embedded]['payment'][0]['paymentMethod']['maskedVirtualPan']
            ?? $response['paymentMethod']['maskedVirtualPan']
            ?? null;

        return $maskedVirtualPan !== null ? (string)$maskedVirtualPan : null;
    }
}

