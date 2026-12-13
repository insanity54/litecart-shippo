<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\ApiException;
use LiteCartShippo\Client;
use LiteCartShippo\Config;
use LiteCartShippo\Http\Response;
use LiteCartShippo\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private FakeHttpClient $http;
    private Client $client;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->client = new Client(new Config('shippo_test_token', 'https://api.example.test', '2018-02-08', 7), $this->http);
    }

    public function testCreateShipmentSendsAuthenticationAndJson(): void
    {
        $this->http->queueJson(['object_id' => 'shipment_1', 'rates' => []]);

        $result = $this->client->createShipment([
            'address_to' => ['city' => 'Berlin'],
        ]);

        self::assertSame('shipment_1', $result['object_id']);

        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.example.test/shipments/', $request['url']);
        self::assertSame('ShippoToken shippo_test_token', $request['headers']['Authorization']);
        self::assertSame('2018-02-08', $request['headers']['SHIPPO-API-VERSION']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame(7, $request['timeout']);
        self::assertSame(
            ['address_to' => ['city' => 'Berlin']],
            json_decode((string) $request['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testBuyLabelSendsRateAndFileType(): void
    {
        $this->http->queueJson(['object_id' => 'transaction_1', 'status' => 'SUCCESS']);

        $this->client->buyLabel('rate_1', 'PDF', 'order 42');

        $body = json_decode((string) $this->http->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('/transactions/', parse_url((string) $this->http->requests[0]['url'], PHP_URL_PATH));
        self::assertSame('rate_1', $body['rate']);
        self::assertSame('PDF', $body['label_file_type']);
        self::assertSame('order 42', $body['metadata']);
        self::assertFalse($body['async']);
    }

    public function testGetRateEncodesId(): void
    {
        $this->http->queueJson(['object_id' => 'rate 1', 'provider' => 'USPS']);

        $result = $this->client->getRate('rate 1');

        self::assertSame('USPS', $result['provider']);
        self::assertSame('GET', $this->http->requests[0]['method']);
        self::assertSame('/rates/rate%201', parse_url((string) $this->http->requests[0]['url'], PHP_URL_PATH));
    }

    public function testGetRatesUnwrapsResults(): void
    {
        $this->http->queueJson(['results' => [['object_id' => 'rate_1']]]);

        $rates = $this->client->getRates('shipment_1', 'USD');

        self::assertSame([['object_id' => 'rate_1']], $rates);
        self::assertStringContainsString('/shipments/shipment_1/rates/', (string) $this->http->requests[0]['url']);
        self::assertStringContainsString('currency=USD', (string) $this->http->requests[0]['url']);
    }

    public function testRefundSendsTransactionId(): void
    {
        $this->http->queueJson(['object_id' => 'refund_1', 'status' => 'PENDING']);

        $result = $this->client->refund('transaction_1');

        self::assertSame('refund_1', $result['object_id']);
        $body = json_decode((string) $this->http->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $this->http->requests[0]['method']);
        self::assertStringEndsWith('/refunds/', (string) parse_url((string) $this->http->requests[0]['url'], PHP_URL_PATH));
        self::assertSame('transaction_1', $body['transaction']);
        self::assertFalse($body['async']);
    }

    public function testTrackEncodesCarrierAndTrackingNumber(): void
    {
        $this->http->queueJson(['tracking_number' => '123 456']);

        $this->client->track('USPS', '123 456');

        self::assertSame('/tracks/usps/123%20456', parse_url((string) $this->http->requests[0]['url'], PHP_URL_PATH));
    }

    public function testRegisterTrackPostsCarrierAndTrackingNumber(): void
    {
        $this->http->queueJson([
            'tracking_number' => 'SHIPPO_TRANSIT',
            'carrier' => 'shippo',
            'tracking_status' => ['status' => 'TRANSIT'],
        ]);

        $result = $this->client->registerTrack('Shippo', 'SHIPPO_TRANSIT', 'LiteCart order #9 simulated tracking event');

        self::assertSame('TRANSIT', $result['tracking_status']['status']);
        $body = json_decode((string) $this->http->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $this->http->requests[0]['method']);
        self::assertStringEndsWith('/tracks/', (string) parse_url((string) $this->http->requests[0]['url'], PHP_URL_PATH));
        self::assertSame('shippo', $body['carrier']);
        self::assertSame('SHIPPO_TRANSIT', $body['tracking_number']);
        self::assertSame('LiteCart order #9 simulated tracking event', $body['metadata']);
    }

    public function testApiErrorsBecomeExceptions(): void
    {
        $this->http->queue(new Response(422, [], '{"detail":"The rate has expired."}'));

        try {
            $this->client->buyLabel('rate_1');
            self::fail('Expected an ApiException.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertSame('The rate has expired.', $e->getMessage());
        }
    }

    public function testInvalidJsonIsRejected(): void
    {
        $this->http->queue(new Response(200, [], 'not json'));

        $this->expectException(ApiException::class);

        $this->client->createShipment([]);
    }
}
