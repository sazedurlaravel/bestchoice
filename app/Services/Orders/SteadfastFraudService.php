<?php

namespace App\Services\Orders;

use App\Services\Courier\SteadfastClient;
use App\Services\Courier\SteadfastService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Fetches courier delivery history from Steadfast's fraud_check API endpoint.
 *
 * Uses the merchant's existing Steadfast API key and secret — no extra account needed.
 * Results are cached for 24 hours per phone number.
 *
 * @phpstan-type SteadfastFraudResult array{phone: string, total: int, success: int, cancel: int, successRate: float, cancelRate: float, available: bool}
 */
class SteadfastFraudService
{
    private ?SteadfastClient $client = null;

    public function __construct(private readonly SteadfastService $steadfast) {}

    public function isConfigured(): bool
    {
        return $this->steadfast->setting()->configured();
    }

    /**
     * Look up a single phone number's delivery history via Steadfast.
     * Returns null when Steadfast is not configured or the request fails.
     *
     * @return SteadfastFraudResult|null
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

        return Cache::remember('steadfast_fraud:'.$phone, now()->addHours(24), function () use ($phone) {
            return $this->fetchFromApi($phone);
        });
    }

    /**
     * Look up multiple phone numbers efficiently.
     *
     * @param  list<string>  $phones
     * @return array<string, SteadfastFraudResult|null>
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
            $cached = Cache::get('steadfast_fraud:'.$phone);
            if ($cached !== null) {
                $results[$phone] = $cached;
            } else {
                $toFetch[] = $phone;
            }
        }

        foreach ($toFetch as $phone) {
            $result = $this->fetchFromApi($phone);
            Cache::put('steadfast_fraud:'.$phone, $result, now()->addHours(24));
            $results[$phone] = $result;
        }

        return $results;
    }

    /**
     * @return SteadfastFraudResult|null
     */
    private function fetchFromApi(string $phone): ?array
    {
        try {
            $client = $this->client ??= $this->steadfast->client();
            $response = $client->courierScore($phone);

            if (! $response->successful()) {
                Log::warning('Steadfast fraud_check API error', ['status' => $response->status(), 'phone' => $phone]);

                return null;
            }

            $body = $response->json();

            // Steadfast returns status 200 wrapper; data may be under 'data' or top-level
            $data = $body['data'] ?? $body;

            if (empty($data)) {
                return null;
            }

            return $this->parseResponse($phone, $data);
        } catch (ConnectionException $e) {
            Log::warning('Steadfast fraud_check connection failed', ['phone' => $phone, 'error' => $e->getMessage()]);

            return null;
        } catch (\Throwable $e) {
            Log::error('Steadfast fraud_check unexpected error', ['phone' => $phone, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return SteadfastFraudResult
     */
    private function parseResponse(string $phone, array $data): array
    {
        // The response may contain total/success/cancel directly or nested
        $total   = (int) ($data['total_parcel'] ?? $data['total'] ?? 0);
        $success = (int) ($data['success'] ?? $data['delivered'] ?? 0);
        $cancel  = (int) ($data['cancel'] ?? $data['cancelled'] ?? 0);

        // Some versions use 'cancel_rate' / 'success_rate' as percentages directly
        if (isset($data['cancel_rate'])) {
            $cancelRate  = (float) $data['cancel_rate'];
            $successRate = (float) ($data['success_rate'] ?? ($total > 0 ? round($success / $total * 100, 1) : 0.0));
        } else {
            $cancelRate  = $total > 0 ? round($cancel / $total * 100, 1) : 0.0;
            $successRate = $total > 0 ? round($success / $total * 100, 1) : 0.0;
        }

        return [
            'phone'       => $phone,
            'total'       => $total,
            'success'     => $success,
            'cancel'      => $cancel,
            'successRate' => $successRate,
            'cancelRate'  => $cancelRate,
            'available'   => true,
        ];
    }

    /**
     * Normalise a Bangladeshi phone number to 11 digits (01XXXXXXXXX).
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
