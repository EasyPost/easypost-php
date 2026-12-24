<?php

namespace EasyPost;

use EasyPost\Exception\General\InvalidParameterException;
use EasyPost\Util\InternalUtil;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class UrlPathTest extends TestCase
{
    /**
     * Build a client whose Guzzle instance records each request instead of sending it.
     *
     * @param \ArrayObject<int, array<mixed>> $history
     * @param string $body
     * @return EasyPostClient
     */
    private function getRecordingClient(
        \ArrayObject $history,
        string $body = '{"object": "Webhook", "id": "hook_123"}'
    ): EasyPostClient {
        $responses = array_fill(0, 10, new Response(200, [], $body));
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $client = new EasyPostClient('EZTK_dummy');
        $client->httpClient = new Client(['handler' => $stack]);

        return $client;
    }

    /**
     * @param \ArrayObject<int, array<mixed>> $history
     * @return array<int, string>
     */
    private function requestLines(\ArrayObject $history): array
    {
        return array_map(
            fn ($entry) => $entry['request']->getMethod() . ' ' . $entry['request']->getUri()->getPath(),
            $history->getArrayCopy()
        );
    }

    public function testEncodePathSegment(): void
    {
        $this->assertSame('shp_123', InternalUtil::encodePathSegment('shp_123'));
        $this->assertSame('..%2Fapi_keys', InternalUtil::encodePathSegment('../api_keys'));
        $this->assertSame('a%3Fb%23c%5Cd%252e', InternalUtil::encodePathSegment('a?b#c\\d%2e'));
        $this->assertSame('123456', InternalUtil::encodePathSegment(123456));
    }

    public function testEncodePathSegmentRejectsDotSegments(): void
    {
        foreach (['', '.', '..'] as $value) {
            try {
                InternalUtil::encodePathSegment($value);
                $this->fail("Expected InvalidParameterException for \"{$value}\"");
            } catch (InvalidParameterException $error) {
                $this->assertStringContainsString('Invalid path parameter', $error->getMessage());
            }
        }
    }

    public function testIdsCannotChangeTheRequestPath(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);

        $client->webhook->delete('../api_keys/ak_123');
        $client->webhook->retrieve('%2e%2e/api_keys/ak_123');
        $client->claim->cancel('../api_keys/ak_123');
        $client->insurance->refund('wh_1?x=1#frag');
        $client->referralCustomer->updateEmail('../api_keys/ak_123', 'new@example.com');
        $client->event->retrievePayload('evt_1', '../../api_keys');

        $this->assertSame([
            'DELETE /v2/webhooks/..%2Fapi_keys%2Fak_123',
            'GET /v2/webhooks/%252e%252e%2Fapi_keys%2Fak_123',
            'POST /v2/claims/..%2Fapi_keys%2Fak_123/cancel',
            'POST /v2/insurances/wh_1%3Fx%3D1%23frag/refund',
            'PUT /v2/referral_customers/..%2Fapi_keys%2Fak_123',
            'GET /v2/events/evt_1/payloads/..%2F..%2Fapi_keys',
        ], $this->requestLines($history));
    }

    public function testReportTypeAndIdCannotChangeTheRequestPath(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);

        $client->report->create(['type' => '../api_keys']);
        $client->report->all(['type' => '%2e%2e/api_keys']);
        $client->report->retrieve('../api_keys/ak_123');
        $client->report->create(['type' => 'payment_log']);

        $this->assertSame([
            'POST /v2/reports/..%2Fapi_keys',
            'GET /v2/reports/%252e%252e%2Fapi_keys',
            'GET /v2/reports/..%2Fapi_keys%2Fak_123',
            'POST /v2/reports/payment_log',
        ], $this->requestLines($history));
    }

    public function testDotSegmentReportTypesAreRejectedBeforeAnyRequest(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);

        // The last one is only a dot segment once the namespace has been stripped
        foreach (['', '.', '..', 'x\\..'] as $type) {
            try {
                $client->report->create(['type' => $type]);
                $this->fail("Expected InvalidParameterException for \"{$type}\"");
            } catch (InvalidParameterException $error) {
                $this->assertStringContainsString('Invalid path parameter', $error->getMessage());
            }
        }

        $this->assertCount(0, $history);
    }

    public function testFedExAccountNumberCannotChangeTheRequestPath(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);
        $accountNumber = '../api_keys/ak_123';

        $client->fedexRegistration->registerAddress($accountNumber, []);
        $client->fedexRegistration->requestPin($accountNumber, 'SMS', []);
        $client->fedexRegistration->validatePin($accountNumber, []);
        $client->fedexRegistration->submitInvoice($accountNumber, []);

        $this->assertSame([
            'POST /v2/fedex_registrations/..%2Fapi_keys%2Fak_123/address',
            'POST /v2/fedex_registrations/..%2Fapi_keys%2Fak_123/pin',
            'POST /v2/fedex_registrations/..%2Fapi_keys%2Fak_123/pin/validate',
            'POST /v2/fedex_registrations/..%2Fapi_keys%2Fak_123/invoice',
        ], $this->requestLines($history));
    }

    public function testPaymentMethodIdCannotChangeTheRequestPath(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient(
            $history,
            '{"id": "cust_123", "primary_payment_method": {"id": "../api_keys/ak_123", "object": "CreditCard"}}'
        );

        $client->billing->fundWallet('100', 'primary');
        $client->billing->deletePaymentMethod('primary');

        $this->assertSame([
            'GET /v2/payment_methods',
            'POST /v2/credit_cards/..%2Fapi_keys%2Fak_123/charges',
            'GET /v2/payment_methods',
            'DELETE /v2/credit_cards/..%2Fapi_keys%2Fak_123',
        ], $this->requestLines($history));
    }

    public function testUnencodedDotSegmentsAreRejectedBeforeAnyRequest(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);

        $paths = [
            '/webhooks/../api_keys',
            '/webhooks/./x',
            '/webhooks/%2e%2E/x',
            '/webhooks/.%2e/x',
            '/webhooks\\..\\x',
            '/webhooks//x',
            '/webhooks/',
        ];
        foreach ($paths as $path) {
            try {
                $client->makeApiCall('get', $path);
                $this->fail("Expected InvalidParameterException for \"{$path}\"");
            } catch (InvalidParameterException $error) {
                $this->assertStringContainsString('Invalid path', $error->getMessage());
            }
        }
        $this->assertCount(0, $history);

        $client->makeApiCall('get', '/shipments/shp_123?next=/../x');
        $this->assertCount(1, $history);
    }

    public function testDotSegmentIdsAreRejectedBeforeAnyRequest(): void
    {
        $history = new \ArrayObject();
        $client = $this->getRecordingClient($history);

        foreach (['..', '.'] as $id) {
            try {
                $client->webhook->delete($id);
                $this->fail("Expected InvalidParameterException for \"{$id}\"");
            } catch (InvalidParameterException $error) {
                $this->assertStringContainsString('Invalid path parameter', $error->getMessage());
            }
        }

        $this->assertCount(0, $history);
    }
}
