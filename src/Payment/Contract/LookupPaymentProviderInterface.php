<?php

declare(strict_types=1);

namespace Core\Payment\Contract;

use Core\Payment\Dto\PaymentWebhookResult;

/**
 * Reads the current state of an operation from the operator (reconciliation when a notification is missing or the
 * start request ended with an unknown result). Read-only: never changes anything at the operator.
 */
interface LookupPaymentProviderInterface extends PaymentProviderInterface
{
    /** @throws \Core\Payment\Exception\PaymentGatewayException */
    public function lookup(string $providerTransactionId): PaymentWebhookResult;
}
