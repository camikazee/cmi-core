<?php

declare(strict_types=1);

namespace Core\Tests\Payment;

use Core\Payment\Dto\PaymentMoney;
use Core\Payment\Dto\PaymentStartRequest;
use Core\Payment\Dto\PaymentWebhookRequest;
use Core\Payment\Enum\PaymentProviderStatus;
use Core\Payment\Exception\PaymentGatewayException;
use Core\Payment\Provider\PayUConfig;
use Core\Payment\Provider\PayUPaymentProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * PayU REST v2.1 (docs checked 2026-12-01): create order (302 + JSON, no redirect following), lookup, failure
 * classification and notification signature against independent vectors (md5sum of literal bytes, not the helper).
 */
final class PayUOrderTest extends TestCase
{
    private const SECOND_KEY = 'b6ca15b0d1020e8094d9b5f8d163db54'; // public sandbox POS 300746 (PayU docs)

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $calls = [];

    /** @param list<MockResponse> $responses after the OAuth response */
    private function provider(array $responses): PayUPaymentProvider
    {
        $queue = [new MockResponse('{"access_token":"tok","token_type":"bearer","expires_in":43199}'), ...$responses];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $this->calls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($queue) ?? throw new \LogicException('unexpected request');
        });

        return new PayUPaymentProvider(new PayUConfig('300746', 'secret', '300746', self::SECOND_KEY), $client);
    }

    private function start(PayUPaymentProvider $p): \Core\Payment\Dto\PaymentStartResult
    {
        return $p->startPayment(new PaymentStartRequest('0f1c2d3e-0000-7000-8000-000000000001', PaymentMoney::fromMinorUnits(99900), 'Zamówienie Z-1', 'anna@roza.test',
            'https://shop.test/panel-klienta/zamowienie/1', 'https://shop.test/zamowienie/platnosc/payu',
            ['customerIp' => '203.0.113.5', 'validityTime' => 86400, 'language' => 'en', 'buyerFirstName' => 'Anna']));
    }

    public function testCreateOrderReads302JsonWithoutFollowingTheRedirect(): void
    {
        $p = $this->provider([new MockResponse('{"status":{"statusCode":"SUCCESS"},"redirectUri":"https://secure.snd.payu.com/pay/?orderId=ORD1","orderId":"ORD1","extOrderId":"x"}', [
            'http_code' => 302, 'response_headers' => ['Location: https://secure.snd.payu.com/pay/?orderId=ORD1'],
        ])]);
        $r = $this->start($p);

        self::assertSame('ORD1', $r->providerTransactionId);
        self::assertSame('https://secure.snd.payu.com/pay/?orderId=ORD1', $r->redirectUrl);
        self::assertSame(PaymentProviderStatus::Pending, $r->status);
        self::assertSame('https://secure.snd.payu.com/pl/standard/user/oauth/authorize', $this->calls[0]['url']);
        $order = $this->calls[1];
        self::assertSame('https://secure.snd.payu.com/api/v2_1/orders', $order['url']);
        self::assertSame(0, $order['options']['max_redirects']);
        $body = json_decode((string) $order['options']['body'], true);
        self::assertSame('99900', $body['totalAmount'], 'kwota w groszach jako string');
        self::assertSame('PLN', $body['currencyCode']);
        self::assertSame('300746', $body['merchantPosId']);
        self::assertSame('86400', $body['validityTime']);
        self::assertSame(['email' => 'anna@roza.test', 'language' => 'en', 'firstName' => 'Anna'], $body['buyer']);
        self::assertSame('203.0.113.5', $body['customerIp']);
    }

    /** @return iterable<string, array{MockResponse, string}> */
    public static function failures(): iterable
    {
        yield 'validation 400' => [new MockResponse('{"status":{"statusCode":"ERROR_VALUE_INVALID"}}', ['http_code' => 400]), PaymentGatewayException::REJECTED];
        yield 'duplicate extOrderId' => [new MockResponse('{"status":{"statusCode":"ERROR_ORDER_NOT_UNIQUE"}}', ['http_code' => 400]), PaymentGatewayException::REJECTED];
        yield 'pos mismatch 403' => [new MockResponse('{"status":{"statusCode":"ERROR_VALUE_INVALID"}}', ['http_code' => 403]), PaymentGatewayException::CONFIGURATION];
        yield 'rate limit 429' => [new MockResponse('', ['http_code' => 429]), PaymentGatewayException::TRANSIENT];
        yield 'server error 500' => [new MockResponse('{"status":{"statusCode":"ERROR_INTERNAL"}}', ['http_code' => 500]), PaymentGatewayException::UNKNOWN];
        yield 'html instead of json' => [new MockResponse('<html>Pay</html>', ['http_code' => 200]), PaymentGatewayException::UNKNOWN];
        yield '200 with business error' => [new MockResponse('{"status":{"statusCode":"ERROR_INTERNAL"}}', ['http_code' => 200]), PaymentGatewayException::UNKNOWN];
        yield 'success without orderId' => [new MockResponse('{"status":{"statusCode":"SUCCESS"},"redirectUri":"https://x"}', ['http_code' => 302]), PaymentGatewayException::UNKNOWN];
        yield 'timeout' => [new MockResponse([new TransportException('timeout')]), PaymentGatewayException::UNKNOWN];
    }

    /** @dataProvider failures */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testCreateOrderFailuresAreClassified(MockResponse $response, string $kind): void
    {
        try {
            $this->start($this->provider([$response]));
            self::fail('expected PaymentGatewayException');
        } catch (PaymentGatewayException $e) {
            self::assertSame($kind, $e->kind);
            self::assertSame(PaymentGatewayException::UNKNOWN === $kind, $e->mayHaveExecuted());
        }
    }

    public function testRejectedCredentialsAreAConfigurationError(): void
    {
        $client = new MockHttpClient([new MockResponse('{"error":"invalid_client"}', ['http_code' => 401])]);
        $p = new PayUPaymentProvider(new PayUConfig('300746', 'wrong', '300746', self::SECOND_KEY), $client);
        try {
            $this->start($p);
            self::fail('expected PaymentGatewayException');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::CONFIGURATION, $e->kind);
            self::assertStringNotContainsString('wrong', $e->getMessage(), 'bez sekretów w komunikacie');
        }
    }

    public function testLookupReturnsStatusAndAmount(): void
    {
        $p = $this->provider([new MockResponse('{"orders":[{"orderId":"ORD1","extOrderId":"x","status":"COMPLETED","totalAmount":"99900","currencyCode":"PLN"}],"status":{"statusCode":"SUCCESS"}}')]);
        $r = $p->lookup('ORD1');

        self::assertSame(PaymentProviderStatus::Paid, $r->status);
        self::assertSame(99900, $r->paidMoney?->minorUnits());
        self::assertSame('GET', $this->calls[1]['method']);
        self::assertSame('https://secure.snd.payu.com/api/v2_1/orders/ORD1', $this->calls[1]['url']);
    }

    public function testLookupOfUnknownStatusStaysPendingAndForeignOrderIsUnknown(): void
    {
        $p = $this->provider([new MockResponse('{"orders":[{"orderId":"ORD1","status":"NEW","totalAmount":"99900","currencyCode":"PLN"}],"status":{"statusCode":"SUCCESS"}}')]);
        self::assertSame(PaymentProviderStatus::Pending, $p->lookup('ORD1')->status, 'NEW (przykład z dokumentacji) nie jest zapłatą');

        $p = $this->provider([new MockResponse('{"orders":[{"orderId":"OTHER","status":"COMPLETED"}],"status":{"statusCode":"SUCCESS"}}')]);
        $this->expectException(PaymentGatewayException::class);
        $p->lookup('ORD1');
    }

    public function testLookupRejectsMalformedIdBeforeAnyRequest(): void
    {
        $p = $this->provider([]);
        try {
            $p->lookup('../orders');
            self::fail('expected PaymentGatewayException');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::REJECTED, $e->kind);
            self::assertSame([], $this->calls);
        }
    }

    public function testNotificationSignatureMatchesIndependentVector(): void
    {
        // printf '%s' '<body><second key>' | md5sum → 4027d4579d77895200f2aeed3d126464
        $raw = '{"order":{"orderId":"WZHF5FFDRJ140731GUEST000P01","extOrderId":"0f1c2d3e","status":"COMPLETED","totalAmount":"21000","currencyCode":"PLN","merchantPosId":"300746"}}';
        $p = new PayUPaymentProvider(new PayUConfig('300746', 'secret', '300746', self::SECOND_KEY), new MockHttpClient());
        $r = $p->handleWebhook(new PaymentWebhookRequest('payu', ['openpayu-signature' => 'sender=checkout;signature=4027d4579d77895200f2aeed3d126464;algorithm=MD5;content=DOCUMENT'], (array) json_decode($raw, true), $raw));

        self::assertSame(PaymentProviderStatus::Paid, $r->status);
        self::assertSame(21000, $r->paidMoney?->minorUnits());
    }

    public function testSignatureCoversRawBytesNotReEncodedJson(): void
    {
        // Ten sam JSON z inną spacją: podpis z surowych bajtów nie pasuje do ponownie zakodowanego body.
        $raw = '{"order": {"orderId":"WZHF5FFDRJ140731GUEST000P01","extOrderId":"0f1c2d3e","status":"COMPLETED","totalAmount":"21000","currencyCode":"PLN","merchantPosId":"300746"}}';
        $p = new PayUPaymentProvider(new PayUConfig('300746', 'secret', '300746', self::SECOND_KEY), new MockHttpClient());
        $this->expectException(\Core\Exception\InvalidDataException::class);
        $p->handleWebhook(new PaymentWebhookRequest('payu', ['openpayu-signature' => 'sender=checkout;signature=4027d4579d77895200f2aeed3d126464;algorithm=MD5'], (array) json_decode($raw, true), $raw));
    }

    public function testMoneyFromMinorUnitsUsesIntegerArithmetic(): void
    {
        self::assertSame('92233720368547758.07', PaymentMoney::fromMinorUnits(PHP_INT_MAX)->amount);
        self::assertSame('0.05', PaymentMoney::fromMinorUnits(5)->amount);
    }

    public function testCancelDeletesTheOrderAndClassifiesRefusal(): void
    {
        $p = $this->provider([new MockResponse('{"orderId":"ORD1","extOrderId":"x","status":{"statusCode":"SUCCESS"}}')]);
        self::assertSame(PaymentProviderStatus::Cancelled, $p->cancel('ORD1')->status);
        self::assertSame(['DELETE', 'https://secure.snd.payu.com/api/v2_1/orders/ORD1'], [$this->calls[1]['method'], $this->calls[1]['url']]);

        // Zamówienie już opłacone: PayU odmawia — host sprawdza stan lookupem, zamiast zakładać anulowanie.
        $this->calls = [];
        $p = $this->provider([new MockResponse('{"status":{"statusCode":"ERROR_ORDER_NOT_CANCELABLE"}}', ['http_code' => 400])]);
        try {
            $p->cancel('ORD1');
            self::fail('expected PaymentGatewayException');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::REJECTED, $e->kind);
        }
        $this->calls = [];
        $p = $this->provider([new MockResponse([new TransportException('timeout')])]);
        try {
            $p->cancel('ORD1');
            self::fail('expected PaymentGatewayException');
        } catch (PaymentGatewayException $e) {
            self::assertTrue($e->mayHaveExecuted());
        }
    }

    public function testNotificationSignedWithSha256IsAcceptedAndUnknownAlgorithmRejected(): void
    {
        $raw = '{"order":{"orderId":"ORD256","status":"COMPLETED","totalAmount":"100","currencyCode":"PLN"}}';
        $p = new PayUPaymentProvider(new PayUConfig('300746', 'secret', '300746', self::SECOND_KEY), new MockHttpClient());
        $sig = hash('sha256', $raw . self::SECOND_KEY);
        $r = $p->handleWebhook(new PaymentWebhookRequest('payu', ['openpayu-signature' => 'sender=checkout;signature=' . $sig . ';algorithm=SHA-256;content=DOCUMENT'], (array) json_decode($raw, true), $raw));
        self::assertSame(PaymentProviderStatus::Paid, $r->status);

        // Podpis MD5 przy deklarowanym SHA-256 — nie przechodzi (algorytm z nagłówka nie jest ignorowany).
        try {
            $p->handleWebhook(new PaymentWebhookRequest('payu', ['openpayu-signature' => 'signature=' . md5($raw . self::SECOND_KEY) . ';algorithm=SHA-256'], (array) json_decode($raw, true), $raw));
            self::fail('MD5 przyjęty jako SHA-256');
        } catch (\Core\Exception\InvalidDataException) {
        }
        $this->expectException(\Core\Exception\InvalidDataException::class);
        $p->handleWebhook(new PaymentWebhookRequest('payu', ['openpayu-signature' => 'signature=' . $sig . ';algorithm=CRC32'], (array) json_decode($raw, true), $raw));
    }

    public function testCaptureFailsLoudlyWhenPayuRefuses(): void
    {
        $p = $this->provider([new MockResponse('{"status":{"statusCode":"ERROR_ORDER_NOT_UNIQUE"}}', ['http_code' => 400])]);
        try {
            $p->capture(new \Core\Payment\Dto\PaymentCaptureRequest('ORD1'));
            self::fail('odmowa PayU potraktowana jak odbiór');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::REJECTED, $e->kind);
        }
    }

    public function testTokenIsReusedWithinTheProcessOnlyWhenEnabled(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
            ++$calls;

            return str_contains($url, '/oauth/') ? new MockResponse('{"access_token":"tok-' . $calls . '","expires_in":43199}')
                : new MockResponse('{"orders":[{"orderId":"ORD1","status":"PENDING","totalAmount":"100","currencyCode":"PLN"}],"status":{"statusCode":"SUCCESS"}}');
        });
        $reuse = new PayUPaymentProvider(new PayUConfig('reuse-client', 'secret', '300746', self::SECOND_KEY), $client, true);
        $reuse->lookup('ORD1');
        $reuse->lookup('ORD1');
        self::assertSame(3, $calls, 'jeden token na dwa sprawdzenia');

        $calls = 0;
        $fresh = new PayUPaymentProvider(new PayUConfig('fresh-client', 'secret', '300746', self::SECOND_KEY), $client);
        $fresh->lookup('ORD1');
        $fresh->lookup('ORD1');
        self::assertSame(4, $calls, 'bez włączenia — token przy każdym wywołaniu');
    }
}
