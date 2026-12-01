<?php

declare(strict_types=1);

namespace Core\Payment\Exception;

use Core\Exception\InvalidDataException;

/**
 * Classified operator failure. Hosts decide on the next step by `kind`, never by message text:
 *
 * - `rejected`      — the operator refused the operation (validation, business rule, unknown order); nothing was
 *                     executed, a corrected request may be sent as a new operation;
 * - `configuration` — authentication or POS mismatch (401/403, missing token); fix the configuration, do not retry;
 * - `transient`     — the request was refused before execution (HTTP 429), safe to retry later with backoff;
 * - `unknown`       — the operation may have been executed (timeout, transport error, 5xx, non-JSON body);
 *                     recover by looking the operation up, never by sending a new one blindly.
 *
 * Extends InvalidDataException so existing hosts catching it keep working.
 */
final class PaymentGatewayException extends InvalidDataException
{
    public const REJECTED = 'rejected';
    public const CONFIGURATION = 'configuration';
    public const TRANSIENT = 'transient';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $operatorCode = null,
        ?\Exception $previous = null,
    ) {
        parent::__construct('payment', $message, 502, $previous);
    }

    public function mayHaveExecuted(): bool
    {
        return self::UNKNOWN === $this->kind;
    }
}
