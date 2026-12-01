<?php

declare(strict_types=1);

namespace Core\Payment\Provider;

use Core\Exception\InvalidDataException;
use Core\Payment\Contract\CapturablePaymentProviderInterface;
use Core\Payment\Contract\ConfigurablePaymentProviderInterface;
use Core\Payment\Contract\CancellablePaymentProviderInterface;
use Core\Payment\Contract\LookupPaymentProviderInterface;
use Core\Payment\Dto\PaymentCaptureRequest;
use Core\Payment\Dto\PaymentMoney;
use Core\Payment\Dto\PaymentStartRequest;
use Core\Payment\Dto\PaymentStartResult;
use Core\Payment\Dto\PaymentWebhookRequest;
use Core\Payment\Dto\PaymentWebhookResult;
use Core\Payment\Enum\PaymentProviderStatus;
use Core\Payment\Exception\PaymentGatewayException;
use Core\Payment\Exception\PaymentProviderNotConfiguredException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Adapter PayU (REST v2.1): OAuth2 client_credentials → orders; webhook MD5(rawBody + secondKey); lookup
 * GET /api/v2_1/orders/{id}. Failures of start/lookup are classified (`PaymentGatewayException::$kind`), so the
 * host can tell a refusal from a result that may already exist at PayU (docs checked 2026-12-01).
 *
 * Optional `PaymentStartRequest::$metadata`: `customerIp`, `validityTime` (seconds), `language` (ISO 639-1),
 * `buyerFirstName`, `buyerLastName`, `buyerPhone`.
 */
final class PayUPaymentProvider implements CapturablePaymentProviderInterface, ConfigurablePaymentProviderInterface, LookupPaymentProviderInterface, CancellablePaymentProviderInterface
{
    public const CODE = 'payu';

    public function __construct(
        private readonly PayUConfig $config,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function startPayment(PaymentStartRequest $request): PaymentStartResult
    {
        $this->denyUnlessConfigured();
        $token = $this->accessToken();
        $amount = (string) $request->money->minorUnits();
        $extOrderId = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '_', $request->reference) ?? $request->reference, 0, 100);
        $customerIp = is_string($request->metadata['customerIp'] ?? null) ? $request->metadata['customerIp'] : '127.0.0.1';
        $language = is_string($request->metadata['language'] ?? null) && preg_match('/^[a-z]{2}$/', $request->metadata['language']) === 1 ? $request->metadata['language'] : 'pl';
        $buyer = ['email' => $request->customerEmail, 'language' => $language];
        foreach (['buyerFirstName' => 'firstName', 'buyerLastName' => 'lastName', 'buyerPhone' => 'phone'] as $key => $field) {
            if (is_string($request->metadata[$key] ?? null) && trim($request->metadata[$key]) !== '') {
                $buyer[$field] = trim($request->metadata[$key]);
            }
        }

        $payload = [
            'notifyUrl' => $request->webhookUrl,
            'continueUrl' => $request->returnUrl,
            'customerIp' => $customerIp,
            'merchantPosId' => $this->config->merchantPosId,
            'description' => $request->description,
            'currencyCode' => $request->money->currency,
            'totalAmount' => $amount,
            'extOrderId' => $extOrderId,
            'buyer' => $buyer,
            'products' => [['name' => $request->description, 'unitPrice' => $amount, 'quantity' => '1']],
        ];
        $validity = $request->metadata['validityTime'] ?? null;
        if (is_int($validity) && $validity > 0) {
            $payload['validityTime'] = (string) $validity;
        }

        // 302 is the normal hosted-page answer: never follow it, the JSON body carries orderId and redirectUri.
        $data = $this->call('orders', fn (): ResponseInterface => $this->httpClient->request('POST', $this->config->normalizedBaseUrl() . '/api/v2_1/orders', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'json' => $payload,
            'max_redirects' => 0,
        ]), [200, 201, 302]);

        $orderId = $data['orderId'] ?? null;
        if (!is_string($orderId) || trim($orderId) === '') {
            // A SUCCESS without orderId cannot be correlated — PayU may still hold the order (lookup by extOrderId in its panel).
            throw new PaymentGatewayException(PaymentGatewayException::UNKNOWN, 'Odpowiedź PayU (orders) nie zawiera orderId.');
        }
        $redirectUrl = $data['redirectUri'] ?? null;

        return new PaymentStartResult(
            providerCode: self::CODE,
            providerTransactionId: $orderId,
            status: PaymentProviderStatus::Pending,
            redirectUrl: is_string($redirectUrl) ? $redirectUrl : null,
            rawResponse: ['request' => $payload, 'response' => $data],
        );
    }

    public function handleWebhook(PaymentWebhookRequest $request): PaymentWebhookResult
    {
        $this->denyUnlessConfigured();
        $this->verifySignature($request);

        // Powiadomienie o zwrocie: {"orderId": "...", "refund": {"amount", "currencyCode", "status"}}.
        $refund = $request->payload['refund'] ?? null;
        if (is_array($refund)) {
            $orderId = $request->payload['orderId'] ?? null;
            if (!is_string($orderId) || trim($orderId) === '') {
                throw new InvalidDataException('Brak "orderId" w powiadomieniu o zwrocie PayU.');
            }
            $finalized = strtoupper(is_string($refund['status'] ?? null) ? $refund['status'] : '') === 'FINALIZED';

            return new PaymentWebhookResult(
                providerCode: self::CODE,
                providerTransactionId: $orderId,
                status: $finalized ? PaymentProviderStatus::Refunded : PaymentProviderStatus::Pending,
                paidMoney: $this->money($refund['amount'] ?? null, $refund['currencyCode'] ?? null),
                occurredAt: new \DateTimeImmutable(),
                rawPayload: $request->payload,
            );
        }

        $order = $request->payload['order'] ?? null;
        if (!is_array($order)) {
            throw new InvalidDataException('Brak obiektu "order" w webhooku PayU.');
        }
        $orderId = $order['orderId'] ?? null;
        if (!is_string($orderId) || trim($orderId) === '') {
            throw new InvalidDataException('Brak "order.orderId" w webhooku PayU.');
        }
        $status = $this->mapStatus(is_string($order['status'] ?? null) ? $order['status'] : '');

        return new PaymentWebhookResult(
            providerCode: self::CODE,
            providerTransactionId: $orderId,
            status: $status,
            // Kwota z podpisanego powiadomienia — host porównuje ją z oczekiwaną przed aktywacją.
            paidMoney: $this->money($order['totalAmount'] ?? null, $order['currencyCode'] ?? null),
            occurredAt: new \DateTimeImmutable(),
            rawPayload: $request->payload,
        );
    }

    public function lookup(string $providerTransactionId): PaymentWebhookResult
    {
        $this->denyUnlessConfigured();
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $providerTransactionId) !== 1) {
            throw new PaymentGatewayException(PaymentGatewayException::REJECTED, 'Niepoprawny identyfikator zamówienia PayU.');
        }
        $token = $this->accessToken();
        $data = $this->call('lookup', fn (): ResponseInterface => $this->httpClient->request('GET', $this->config->normalizedBaseUrl() . '/api/v2_1/orders/' . $providerTransactionId, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'max_redirects' => 0,
        ]), [200]);
        $order = $data['orders'][0] ?? null;
        if (!is_array($order) || ($order['orderId'] ?? null) !== $providerTransactionId) {
            throw new PaymentGatewayException(PaymentGatewayException::UNKNOWN, 'Odpowiedź PayU (lookup) nie opisuje tego zamówienia.');
        }

        return new PaymentWebhookResult(
            providerCode: self::CODE,
            providerTransactionId: $providerTransactionId,
            status: $this->mapStatus(is_string($order['status'] ?? null) ? $order['status'] : ''),
            paidMoney: $this->money($order['totalAmount'] ?? null, $order['currencyCode'] ?? null),
            occurredAt: new \DateTimeImmutable(),
            rawPayload: $data,
        );
    }

    /** DELETE /api/v2_1/orders/{id} — only for orders that are not COMPLETED (PayU refuses otherwise). */
    public function cancel(string $providerTransactionId): PaymentWebhookResult
    {
        $this->denyUnlessConfigured();
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $providerTransactionId) !== 1) {
            throw new PaymentGatewayException(PaymentGatewayException::REJECTED, 'Niepoprawny identyfikator zamówienia PayU.');
        }
        $token = $this->accessToken();
        $data = $this->call('cancel', fn (): ResponseInterface => $this->httpClient->request('DELETE', $this->config->normalizedBaseUrl() . '/api/v2_1/orders/' . $providerTransactionId, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'max_redirects' => 0,
        ]), [200]);
        if (($data['orderId'] ?? $providerTransactionId) !== $providerTransactionId) {
            throw new PaymentGatewayException(PaymentGatewayException::UNKNOWN, 'Odpowiedź PayU (cancel) dotyczy innego zamówienia.');
        }

        return new PaymentWebhookResult(
            providerCode: self::CODE,
            providerTransactionId: $providerTransactionId,
            status: PaymentProviderStatus::Cancelled,
            occurredAt: new \DateTimeImmutable(),
            rawPayload: $data,
        );
    }

    /**
     * Sends one request and classifies the outcome. `$ok` lists HTTP codes that carry a usable JSON body.
     *
     * @param callable(): ResponseInterface $send
     * @param list<int>                     $ok
     *
     * @return array<string, mixed>
     */
    private function call(string $operation, callable $send, array $ok): array
    {
        try {
            $response = $send();
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (HttpClientException $e) {
            throw new PaymentGatewayException(PaymentGatewayException::UNKNOWN, sprintf('PayU (%s): brak odpowiedzi — wynik nieznany.', $operation), null, null, $e);
        }
        $data = json_decode($content, true);
        $code = is_array($data) && is_array($data['status'] ?? null) && is_string($data['status']['statusCode'] ?? null) ? $data['status']['statusCode'] : null;
        if (in_array($status, $ok, true) && is_array($data) && (null === $code || 'SUCCESS' === $code)) {
            return $data;
        }
        $kind = match (true) {
            401 === $status, 403 === $status => PaymentGatewayException::CONFIGURATION,
            429 === $status => PaymentGatewayException::TRANSIENT,
            $status >= 400 && $status < 500 => PaymentGatewayException::REJECTED,
            // 5xx, HTML instead of JSON, 2xx with a business error: the operation may exist at PayU.
            default => PaymentGatewayException::UNKNOWN,
        };

        throw new PaymentGatewayException($kind, sprintf('PayU (%s): HTTP %d%s.', $operation, $status, null !== $code ? ' ' . $code : ''), $status, $code);
    }

    /** Kwota PayU jest w jednostkach minimalnych (grosze) jako string lub int. */
    private function money(mixed $amount, mixed $currency): ?PaymentMoney
    {
        if (!is_string($currency) || $currency === '' || !(is_int($amount) || (is_string($amount) && ctype_digit($amount)))) {
            return null;
        }

        return PaymentMoney::fromMinorUnits((int) $amount, strtoupper($currency));
    }

    public function capture(PaymentCaptureRequest $request): PaymentWebhookResult
    {
        $this->denyUnlessConfigured();
        $token = $this->accessToken();

        $this->httpClient->request('PUT', $this->config->normalizedBaseUrl() . '/api/v2_1/orders/' . $request->providerTransactionId . '/status', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'json' => ['orderId' => $request->providerTransactionId, 'orderStatus' => 'COMPLETED'],
        ])->getStatusCode();

        return new PaymentWebhookResult(
            providerCode: self::CODE,
            providerTransactionId: $request->providerTransactionId,
            status: PaymentProviderStatus::Paid,
            occurredAt: new \DateTimeImmutable(),
        );
    }

    private function accessToken(): string
    {
        try {
            $response = $this->httpClient->request('POST', $this->config->normalizedBaseUrl() . '/pl/standard/user/oauth/authorize', [
                'body' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->config->clientId,
                    'client_secret' => $this->config->clientSecret,
                ],
            ]);
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
        } catch (HttpClientException $e) {
            // Nothing was executed yet — a failed token request is safe to retry.
            throw new PaymentGatewayException(PaymentGatewayException::TRANSIENT, 'PayU (oauth): brak odpowiedzi.', null, null, $e);
        }
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;
        if (!is_string($token) || trim($token) === '') {
            $kind = in_array($status, [400, 401, 403], true) ? PaymentGatewayException::CONFIGURATION : PaymentGatewayException::TRANSIENT;

            throw new PaymentGatewayException($kind, sprintf('Nie udało się uzyskać tokenu OAuth2 PayU (HTTP %d).', $status), $status);
        }

        return $token;
    }

    private function verifySignature(PaymentWebhookRequest $request): void
    {
        $header = $request->headers['openpayu-signature'] ?? $request->headers['x-openpayu-signature'] ?? '';
        $params = [];
        foreach (explode(';', $header) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) === 2) {
                $params[trim($kv[0])] = trim($kv[1]);
            }
        }
        $received = $params['signature'] ?? '';
        $expected = md5($request->rawBody . $this->config->secondKey);
        if ($received === '' || !hash_equals($expected, $received)) {
            throw new InvalidDataException('Niepoprawny podpis webhooka PayU.');
        }
    }

    private function mapStatus(string $payuStatus): PaymentProviderStatus
    {
        return match (strtoupper($payuStatus)) {
            'COMPLETED' => PaymentProviderStatus::Paid,
            'CANCELED', 'CANCELLED' => PaymentProviderStatus::Cancelled,
            'WAITING_FOR_CONFIRMATION' => PaymentProviderStatus::AwaitingConfirmation,
            'REJECTED' => PaymentProviderStatus::Failed,
            default => PaymentProviderStatus::Pending,
        };
    }

    private function denyUnlessConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw PaymentProviderNotConfiguredException::forCode(self::CODE);
        }
    }
}
