<?php

namespace App\Services\Payment;

/**
 * Implemented by gateways that can refund a verified transaction via API.
 * Most Iranian gateways gate automated refunds behind special merchant access,
 * so gateways that don't implement this fall back to a manual refund.
 */
interface SupportsRefund
{
    /**
     * Refund a transaction. True = the gateway accepted it, false = it refused. Throws when no
     * usable answer came: the money may have moved (see OrderRefund).
     */
    public function refund(string $identifier, int $amountToman): bool;
}
