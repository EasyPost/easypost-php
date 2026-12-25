<?php

namespace EasyPost;

use EasyPost\Constant\Constants;
use EasyPost\Test\Mocking\MockingUtility;
use EasyPost\Test\Mocking\MockRequest;
use EasyPost\Test\Mocking\MockRequestMatchRule;
use EasyPost\Test\Mocking\MockRequestResponseInfo;
use EasyPost\Util\InternalUtil;
use PHPUnit\Framework\TestCase;

class RequestorEncodingTest extends TestCase
{
    private function getMockClient(): EasyPostClient
    {
        $mockingUtility = new MockingUtility([
            new MockRequest(
                new MockRequestMatchRule('post', '/v2\/shipments$/'),
                new MockRequestResponseInfo(200, '{}')
            ),
        ]);

        return new EasyPostClient(
            (string)getenv('EASYPOST_TEST_API_KEY'),
            Constants::TIMEOUT,
            Constants::API_BASE,
            $mockingUtility
        );
    }

    public function testEmptyArrayRemainsArrayInRequestBody(): void
    {
        $client = $this->getMockClient();
        $requestPayload = null;

        $client->subscribeToRequestHook(function (array $args) use (&$requestPayload): void {
            $requestPayload = $args['request_body'];
        });

        $client->makeApiCall('post', '/shipments', [
            'shipment' => [
                'options' => [],
            ],
        ]);

        $this->assertIsArray($requestPayload);
        $this->assertArrayHasKey('shipment', $requestPayload);
        $this->assertArrayHasKey('options', $requestPayload['shipment']);
        $this->assertSame([], $requestPayload['shipment']['options']);
    }

    public function testEmptyStdClassBecomesEmptyJsonObjectInRequestBody(): void
    {
        $client = $this->getMockClient();
        $requestPayload = null;

        $client->subscribeToRequestHook(function (array $args) use (&$requestPayload): void {
            $requestPayload = $args['request_body'];
        });

        $client->makeApiCall('post', '/shipments', [
            'shipment' => [
                'options' => (object)[],
            ],
        ]);

        $this->assertIsArray($requestPayload);
        $this->assertArrayHasKey('shipment', $requestPayload);
        $this->assertArrayHasKey('options', $requestPayload['shipment']);
        $this->assertIsObject($requestPayload['shipment']['options']);
        $this->assertSame('{}', json_encode($requestPayload['shipment']['options']));
    }

    public function testNonEmptyStdClassIsEncodedAsObject(): void
    {
        $client = $this->getMockClient();
        $requestPayload = null;

        $client->subscribeToRequestHook(function (array $args) use (&$requestPayload): void {
            $requestPayload = $args['request_body'];
        });

        $client->makeApiCall('post', '/shipments', [
            'shipment' => [
                'options' => (object)[
                    'incoterm' => 'DDP',
                    'currency' => '',
                ],
            ],
        ]);

        $this->assertIsArray($requestPayload);
        $this->assertArrayHasKey('shipment', $requestPayload);
        $this->assertArrayHasKey('options', $requestPayload['shipment']);
        $this->assertIsObject($requestPayload['shipment']['options']);
        $this->assertSame('DDP', $requestPayload['shipment']['options']->incoterm); // @phpstan-ignore-line
        $this->assertFalse(property_exists($requestPayload['shipment']['options'], 'currency'));
    }

    public function testEasyPostObjectWithoutIdIsEncodedWithItsContents(): void
    {
        $client = $this->getMockClient();
        $requestPayload = null;

        $client->subscribeToRequestHook(function (array $args) use (&$requestPayload): void {
            $requestPayload = $args['request_body'];
        });

        $shipment = InternalUtil::convertToEasyPostObject($client, [
            'id' => 'shp_123',
            'object' => 'Shipment',
            'parcel' => ['id' => 'prcl_123', 'object' => 'Parcel', 'weight' => 10],
            'options' => ['label_format' => 'ZPL', 'invoice_number' => null, 'payment' => ['type' => 'SENDER']],
        ]);

        $client->shipment->create([
            'parcel' => $shipment->parcel,
            'options' => $shipment->options,
        ]);

        $this->assertSame(
            '{"shipment":{"parcel":{"id":"prcl_123"},'
            . '"options":{"label_format":"ZPL","payment":{"type":"SENDER"}}}}',
            json_encode($requestPayload)
        );
    }

    public function testEasyPostObjectWithoutIdOrValuesBecomesEmptyJsonObject(): void
    {
        $client = $this->getMockClient();
        $requestPayload = null;

        $client->subscribeToRequestHook(function (array $args) use (&$requestPayload): void {
            $requestPayload = $args['request_body'];
        });

        $client->shipment->create([
            'options' => InternalUtil::convertToEasyPostObject($client, ['invoice_number' => null]),
        ]);

        $this->assertSame('{"shipment":{"options":{}}}', json_encode($requestPayload));
    }
}
