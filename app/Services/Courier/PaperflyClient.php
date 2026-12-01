<?php

namespace App\Services\Courier;

use App\Models\CourierSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for Paperfly's merchant API.
 *
 * Unlike Steadfast, Paperfly does not publish a public API specification: the base URL,
 * endpoint paths, auth scheme, and payload field names are handed to each merchant
 * directly by Paperfly's onboarding team. The shape used below (api key + password +
 * merchant id, order create/track/cancel endpoints) reflects the field names that are
 * consistent across third-party Paperfly integration packages, but the exact paths and
 * payload MUST be confirmed against the document Paperfly provides for this merchant
 * account and adjusted here before going live.
 */
class PaperflyClient
{
    public function __construct(private readonly CourierSetting $setting) {}

    /** @param array<string, mixed> $payload */
    public function createOrder(array $payload): Response
    {
        return $this->request(false)->post('/order/create', $this->withCredentials($payload));
    }

    public function trackOrder(string $orderNo): Response
    {
        return $this->request()->post('/order/track', $this->withCredentials(['OrderNo' => $orderNo]));
    }

    public function cancelOrder(string $orderNo): Response
    {
        return $this->request(false)->post('/order/cancel', $this->withCredentials(['OrderNo' => $orderNo]));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withCredentials(array $payload): array
    {
        return array_merge([
            'api_key' => (string) $this->setting->api_key,
            'password' => (string) $this->setting->secret_key,
            'merchant_id' => (string) $this->setting->merchant_id,
        ], $payload);
    }

    private function request(bool $retryRead = true)
    {
        $request = Http::baseUrl(rtrim((string) config('services.paperfly.base_url'), '/'))
            ->acceptJson()
            ->asForm()
            ->connectTimeout((int) config('services.paperfly.connect_timeout', 10))
            ->timeout((int) config('services.paperfly.timeout', 30));

        // throw=false: let the service layer inspect the response status/body itself
        // (an HTTP 401/4xx from Paperfly must not raise an exception on top of the
        // ConnectionException handling already in place for the retry condition).
        return $retryRead ? $request->retry(2, 200, fn ($exception) => $exception instanceof ConnectionException, false) : $request;
    }
}
