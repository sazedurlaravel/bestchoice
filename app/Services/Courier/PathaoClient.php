<?php

namespace App\Services\Courier;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for Pathao's merchant (Aladdin) API.
 *
 * Pathao's API is publicly documented for registered merchants, but that documentation
 * portal could not be reached directly in this session. The endpoint paths and payload
 * field names below are corroborated across several independent third-party Pathao
 * integration packages (issue-token for auth, city/zone/area lookups, order create/track),
 * but should be confirmed against the API document in your own Pathao merchant dashboard.
 */
class PathaoClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 10,
    ) {}

    public function issueToken(string $clientId, string $clientSecret, string $username, string $password): Response
    {
        return $this->request()->post('/aladdin/api/v1/issue-token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'grant_type' => 'password',
            'username' => $username,
            'password' => $password,
        ]);
    }

    public function cities(string $token): Response
    {
        return $this->authed($token)->get('/aladdin/api/v1/city-list');
    }

    public function zones(string $token, int $cityId): Response
    {
        return $this->authed($token)->get("/aladdin/api/v1/cities/{$cityId}/zone-list");
    }

    public function areas(string $token, int $zoneId): Response
    {
        return $this->authed($token)->get("/aladdin/api/v1/zones/{$zoneId}/area-list");
    }

    /** @param array<string, mixed> $payload */
    public function createOrder(string $token, array $payload): Response
    {
        return $this->authed($token, false)->post('/aladdin/api/v1/orders', $payload);
    }

    public function trackOrder(string $token, string $consignmentId): Response
    {
        return $this->authed($token)->get("/aladdin/api/v1/orders/{$consignmentId}/info");
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    private function authed(string $token, bool $retryRead = true): PendingRequest
    {
        $request = $this->request()->withToken($token);

        // throw=false: let the service layer inspect the response status/body itself.
        return $retryRead ? $request->retry(2, 200, fn ($exception) => $exception instanceof ConnectionException, false) : $request;
    }
}
