<?php

namespace App\Services\Voice;

use App\Models\Order;
use App\Models\StoreSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SworbornoService
{
    private const BASE_URL = 'https://www.sworborno.com/api/v1';

    private function credential(string $key): ?string
    {
        $encrypted = StoreSetting::query()->where('key', $key)->value('value');

        if (blank($encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return null;
        }
    }

    private function client(): PendingRequest
    {
        $apiKey = $this->credential('sworborno_api_key') ?? '';

        return Http::withToken($apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->connectTimeout(8)
            ->baseUrl(self::BASE_URL);
    }

    /**
     * @return array{external_id: string, phone: string, context: array<string, mixed>}
     */
    public function buildPayload(Order $order, string $externalId): array
    {
        $items = $order->items->map(fn ($item) => [
            'name'  => $item->product_name,
            'qty'   => $item->quantity,
            'price' => (int) $item->unit_price,
        ])->all();

        if ($order->shipping_charge > 0) {
            $items[] = [
                'name'  => 'Delivery',
                'qty'   => 1,
                'price' => (int) $order->shipping_charge,
            ];
        }

        return [
            'external_id' => $externalId,
            'phone'       => $order->customer_phone,
            'context'     => [
                'customer_name'  => $order->customer_name,
                'order_id'       => (string) $order->id,
                'total'          => (int) $order->total,
                'payment_method' => $order->payment_method,
                'address'        => $order->customer_address,
                'items'          => $items,
            ],
        ];
    }

    /**
     * @throws ConnectionException
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function requestCall(Order $order, string $externalId): void
    {
        $this->client()
            ->post('/integrations/call-requests', $this->buildPayload($order, $externalId))
            ->throw();
    }

    /**
     * @return array<string, mixed>|null
     * @throws ConnectionException
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function checkCall(string $externalId): ?array
    {
        try {
            return $this->client()
                ->get("/integrations/call-requests/{$externalId}")
                ->throw()
                ->json();
        } catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @throws ConnectionException
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function cancelCall(string $externalId): void
    {
        try {
            $this->client()
                ->delete("/integrations/call-requests/{$externalId}")
                ->throw();
        } catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * @return array{balance_seconds: int, balance_minutes: string, available_seconds: int, low_balance_threshold_seconds: int}
     * @throws ConnectionException
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function balance(): array
    {
        return $this->client()
            ->get('/integrations/balance')
            ->throw()
            ->json();
    }

    public function verifySignature(string $timestamp, string $rawBody, string $signature): bool
    {
        $secret = $this->credential('sworborno_webhook_secret') ?? '';
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function applyResult(Order $order, array $payload): void
    {
        $status = $payload['status'] ?? 'hold';
        $address = $payload['address'] ?? [];

        if ($status === 'confirmed') {
            $order->update([
                'voice_status'      => 'confirmed',
                'voice_call_note'   => $payload['summary'] ?? null,
                'voice_hold_reason' => null,
                'shipping_thana'    => $address['thana'] ?? null,
                'shipping_zilla'    => $address['zilla'] ?? null,
            ]);
        } else {
            $order->update([
                'voice_status'      => 'hold',
                'voice_hold_reason' => $payload['reason'] ?? null,
                'voice_call_note'   => $payload['summary'] ?? null,
            ]);
        }

        Log::info('Sworborno call result applied', [
            'order_id'     => $order->id,
            'voice_status' => $status,
            'reason'       => $payload['reason'] ?? null,
        ]);
    }
}
