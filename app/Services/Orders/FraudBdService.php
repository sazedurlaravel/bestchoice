<?php

namespace App\Services\Orders;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetches courier delivery history from FraudBD (fraudbd.com) for a Bangladeshi phone number.
 *
 * Results are cached for 24 hours per phone number to avoid hammering the API
 * on every page load.
 *
 * @phpstan-type CourierSummary array{courier: string, total: int, success: int, cancel: int, successRate: float, cancelRate: float}
 * @phpstan-type FraudBdResult array{phone: string, total: int, success: int, cancel: int, successRate: float, cancelRate: float, couriers: list<CourierSummary>, available: bool}
 */
class FraudBdService
{
    private string $apiKey;

    private string $baseUrl;

    private int $timeout;

    public function __construct()
    {
        $this->apiKey = (string) config('services.fraudbd.api_key', '');
        $this->baseUrl = (string) config('services.fraudbd.base_url', 'https://fraudbd.com');
        $this->timeout = (int) config('services.fraudbd.timeout', 10);
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Look up a single phone number. Returns null when the API key is not set
     * or the request fails.
     *
     * @return FraudBdResult|null
     */
    public function check(string $phone): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $phone = $this->normalisePhone($phone);

        if ($phone === null) {
            return null;
        }

        $cacheKey = 'fraudbd:'.$phone;

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($phone) {
            return $this->fetchFromApi($phone);
        });
    }

    /**
     * Look up multiple phone numbers efficiently.
     * Returns a map of normalised phone => result (null on failure/unconfigured).
     *
     * @param  list<string>  $phones
     * @return array<string, FraudBdResult|null>
     */
    public function checkMany(array $phones): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        $results = [];
        $toFetch = [];

        foreach ($phones as $raw) {
            $phone = $this->normalisePhone($raw);
            if ($phone === null) {
                continue;
            }
            $cached = Cache::get('fraudbd:'.$phone);
            if ($cached !== null) {
                $results[$phone] = $cached;
            } else {
                $toFetch[] = $phone;
            }
        }

        foreach ($toFetch as $phone) {
            $result = $this->fetchFromApi($phone);
            Cache::put('fraudbd:'.$phone, $result, now()->addHours(24));
            $results[$phone] = $result;
        }

        return $results;
    }

    /**
     * @return FraudBdResult|null
     */
    private function fetchFromApi(string $phone): ?array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders([
                    'api_key'      => $this->apiKey,
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                ])
                ->post($this->baseUrl.'/api/check-courier-info', [
                    'phone_number' => $phone,
                ]);

            if (! $response->successful()) {
                Log::warning('FraudBD API error', ['status' => $response->status(), 'phone' => $phone]);

                return null;
            }

            $body = $response->json();

            if (! ($body['status'] ?? false) || empty($body['data'])) {
                return null;
            }

            return $this->parseResponse($phone, $body['data']);
        } catch (ConnectionException $e) {
            Log::warning('FraudBD connection failed', ['phone' => $phone, 'error' => $e->getMessage()]);

            return null;
        } catch (\Throwable $e) {
            Log::error('FraudBD unexpected error', ['phone' => $phone, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return FraudBdResult
     */
    private function parseResponse(string $phone, array $data): array
    {
        $summary = $data['totalSummary'] ?? [];
        $couriers = [];

        foreach ($data['Summaries'] ?? [] as $entry) {
            $courier = strtolower((string) ($entry['courier_name'] ?? $entry['courier'] ?? 'unknown'));

            if (($entry['data_type'] ?? '') === 'rating') {
                $couriers[] = [
                    'courier'     => $courier,
                    'total'       => 0,
                    'success'     => 0,
                    'cancel'      => 0,
                    'successRate' => 0.0,
                    'cancelRate'  => 0.0,
                    'rating'      => $entry['customer_rating'] ?? null,
                    'riskLevel'   => $entry['risk_level'] ?? null,
                ];
                continue;
            }

            $total   = (int) ($entry['total'] ?? 0);
            $success = (int) ($entry['success'] ?? 0);
            $cancel  = (int) ($entry['cancel'] ?? 0);

            $couriers[] = [
                'courier'     => $courier,
                'total'       => $total,
                'success'     => $success,
                'cancel'      => $cancel,
                'successRate' => $total > 0 ? round($success / $total * 100, 1) : 0.0,
                'cancelRate'  => $total > 0 ? round($cancel / $total * 100, 1) : 0.0,
            ];
        }

        $total       = (int) ($summary['total'] ?? 0);
        $success     = (int) ($summary['success'] ?? 0);
        $cancel      = (int) ($summary['cancel'] ?? 0);
        $cancelRate  = $total > 0 ? round($cancel / $total * 100, 1) : 0.0;
        $successRate = $total > 0 ? round($success / $total * 100, 1) : 0.0;

        return [
            'phone'       => $phone,
            'total'       => $total,
            'success'     => $success,
            'cancel'      => $cancel,
            'successRate' => $successRate,
            'cancelRate'  => $cancelRate,
            'couriers'    => $couriers,
            'available'   => true,
        ];
    }

    /**
     * Normalise a Bangladeshi phone number to 11 digits (01XXXXXXXXX).
     * Returns null for invalid numbers.
     */
    private function normalisePhone(string $phone): ?string
    {
        $phone = preg_replace('/\D/', '', $phone);

        if (str_starts_with($phone, '880') && strlen($phone) === 13) {
            $phone = '0'.substr($phone, 3);
        }

        if (! preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
            return null;
        }

        return $phone;
    }
}
