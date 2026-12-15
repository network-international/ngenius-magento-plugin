<?php

namespace NetworkInternational\NGenius\Gateway\Http\Client;

class TransactionFetch extends PaymentTransaction
{
    /**
     * Processing of API response
     *
     *
     */
    protected function postProcess(string $responseEnc): ?array
    {
        return json_decode($responseEnc, true);
    }
}
