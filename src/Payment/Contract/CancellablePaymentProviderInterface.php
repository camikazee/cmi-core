<?php

declare(strict_types=1);

namespace Core\Payment\Contract;

use Core\Payment\Dto\PaymentWebhookResult;

/**
 * Cancels an operation that has not been paid yet (e.g. the host cancelled the order). A paid operation cannot be
 * cancelled this way — the operator refuses (`PaymentGatewayException::REJECTED`); the host then looks it up.
 */
interface CancellablePaymentProviderInterface extends PaymentProviderInterface
{
    /** @throws \Core\Payment\Exception\PaymentGatewayException */
    public function cancel(string $providerTransactionId): PaymentWebhookResult;
}
