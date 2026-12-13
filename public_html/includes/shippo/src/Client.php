<?php

declare(strict_types=1);

namespace LiteCartShippo;

use JsonException;
use LiteCartShippo\Http\HttpClientInterface;

final class Client
{
    private Config $config;
    private HttpClientInterface $http;

    public function __construct(Config $config, HttpClientInterface $http)
    {
        $this->config = $config;
        $this->http = $http;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createShipment(array $payload): array
    {
        return $this->request('POST', '/shipments/', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getShipment(string $shipmentId): array
    {
        return $this->request('GET', '/shipments/' . rawurlencode($shipmentId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRates(string $shipmentId, ?string $currencyCode = null): array
    {
        $path = '/shipments/' . rawurlencode($shipmentId) . '/rates/';

        if ($currencyCode !== null && $currencyCode !== '') {
            $path .= '?currency=' . rawurlencode($currencyCode);
        }

        $response = $this->request('GET', $path);

        if (isset($response['results']) && is_array($response['results'])) {
            /** @var list<array<string, mixed>> $results */
            $results = array_values($response['results']);

            return $results;
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getRate(string $rateId): array
    {
        return $this->request('GET', '/rates/' . rawurlencode($rateId));
    }

    /**
     * @return array<string, mixed>
     */
    public function buyLabel(
        string $rateId,
        string $labelFileType = 'PDF_4x6',
        ?string $metadata = null,
        bool $async = false
    ): array {
        $payload = [
            'rate' => $rateId,
            'async' => $async,
            'label_file_type' => $labelFileType,
        ];

        if ($metadata !== null && $metadata !== '') {
            $payload['metadata'] = $metadata;
        }

        return $this->request('POST', '/transactions/', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getTransaction(string $transactionId): array
    {
        return $this->request('GET', '/transactions/' . rawurlencode($transactionId));
    }

    /**
     * @return array<string, mixed>
     */
    public function refund(string $transactionId): array
    {
        return $this->request('POST', '/refunds/', [
            'transaction' => $transactionId,
            'async' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function track(string $carrier, string $trackingNumber): array
    {
        $path = '/tracks/' . rawurlencode(strtolower($carrier)) . '/' . rawurlencode($trackingNumber);

        return $this->request('GET', $path);
    }

    /**
     * Register a tracking number with Shippo so it watches it for
     * status changes (and, in test mode, immediately fires a
     * track_updated webhook for mock numbers).
     *
     * @return array<string, mixed>
     */
    public function registerTrack(string $carrier, string $trackingNumber, ?string $metadata = null): array
    {
        $payload = [
            'carrier' => strtolower($carrier),
            'tracking_number' => $trackingNumber,
        ];

        if ($metadata !== null && $metadata !== '') {
            $payload['metadata'] = $metadata;
        }

        return $this->request('POST', '/tracks/', $payload);
    }

    /**
     * @param array<string, mixed> $address
     * @return array<string, mixed>
     */
    public function validateAddress(array $address): array
    {
        $address['validate'] = true;

        return $this->request('POST', '/addresses/', $address);
    }

    /**
     * @return array<string, mixed>
     */
    public function createWebhook(string $url, string $event = 'all'): array
    {
        return $this->request('POST', '/webhooks/', [
            'url' => $url,
            'event' => $event,
            'active' => true,
        ]);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $url = $this->config->baseUrl() . '/' . ltrim($path, '/');

        $headers = [
            'Authorization' => 'ShippoToken ' . $this->config->apiToken(),
            'Accept' => 'application/json',
            'SHIPPO-API-VERSION' => $this->config->apiVersion(),
        ];

        $body = null;
        if ($payload !== null) {
            try {
                $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $e) {
                throw new ApiException('Unable to encode the Shippo request: ' . $e->getMessage());
            }

            $headers['Content-Type'] = 'application/json';
        }

        $response = $this->http->send($method, $url, $headers, $body, $this->config->timeout());

        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw ApiException::fromResponse($response);
        }

        $decoded = json_decode($response->body, true);

        if (!is_array($decoded)) {
            throw new ApiException('Shippo returned an invalid JSON response.', $response->statusCode, $response->body);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
