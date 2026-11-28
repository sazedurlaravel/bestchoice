<?php

namespace App\Services\Courier;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class CarrybeeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 10
    ) {}

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    private function authed(string $clientId, string $clientSecret, string $clientContext): PendingRequest
    {
        return $this->request()->withHeaders([
            'Client-ID' => $clientId,
            'Client-Secret' => $clientSecret,
            'Client-Context' => $clientContext,
        ]);
    }

    /**
     * GET /api/v2/stores — test credentials and retrieve pickup stores.
     */
    public function stores(string $clientId, string $clientSecret, string $clientContext): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)->get('/api/v2/stores');
    }

    /**
     * GET /api/v2/cities — retrieve available cities.
     */
    public function cities(string $clientId, string $clientSecret, string $clientContext): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)->get('/api/v2/cities');
    }

    /**
     * GET /api/v2/zones — retrieve zones for a city.
     */
    public function zones(string $clientId, string $clientSecret, string $clientContext, int $cityId): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)
            ->get('/api/v2/zones', ['city_id' => $cityId]);
    }

    /**
     * GET /api/v2/areas — retrieve areas for a zone.
     */
    public function areas(string $clientId, string $clientSecret, string $clientContext, int $zoneId): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)
            ->get('/api/v2/areas', ['zone_id' => $zoneId]);
    }

    /**
     * POST /api/v2/orders — create a new delivery order.
     *
     * @param  array<string,mixed>  $payload
     */
    public function createOrder(string $clientId, string $clientSecret, string $clientContext, array $payload): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)
            ->post('/api/v2/orders', $payload);
    }

    /**
     * GET /api/v2/orders/{trackingCode} — retrieve order status.
     */
    public function orderStatus(string $clientId, string $clientSecret, string $clientContext, string $trackingCode): Response
    {
        return $this->authed($clientId, $clientSecret, $clientContext)
            ->get("/api/v2/orders/{$trackingCode}");
    }
}
