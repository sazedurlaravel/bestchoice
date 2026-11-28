<?php

namespace App\Services\Courier;

use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\Shipment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class CarrybeeService
{
    private const SANDBOX_URL = 'https://sandbox.carrybee.com';

    private const PRODUCTION_URL = 'https://developers.carrybee.com';

    /** Active booking states that prevent double-booking. */
    private const ACTIVE_STATES = ['pending', 'submitting', 'booked', 'outcome_unknown'];

    /**
     * @throws \RuntimeException
     */
    public function setting(): CourierSetting
    {
        return CourierSetting::firstOrCreate(
            ['courier' => 'carrybee'],
            ['enabled' => false, 'config_revision' => 0]
        );
    }

    public function client(?CourierSetting $setting = null): CarrybeeClient
    {
        $setting ??= $this->setting();
        $isSandbox = (bool) ($setting->meta['sandbox'] ?? true);
        $baseUrl = $isSandbox ? self::SANDBOX_URL : self::PRODUCTION_URL;

        return new CarrybeeClient($baseUrl);
    }

    /**
     * Test credentials and persist the result on the setting row.
     * Returns ['ok' => bool, 'message' => string].
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array
    {
        $setting = $this->setting();

        try {
            $response = $this->client($setting)->stores(
                $setting->api_key ?? '',
                $setting->secret_key ?? '',
                $setting->merchant_id ?? ''
            );

            $ok = $response->successful();
            $body = $response->json();
            $message = $ok ? 'Connection successful.' : ($body['message'] ?? $response->reason() ?? 'Connection failed.');
        } catch (ConnectionException) {
            $ok = false;
            $message = 'Could not reach Carrybee — check your network or sandbox setting.';
        } catch (Throwable $e) {
            Log::error('Carrybee connection test failed', ['error' => $e->getMessage()]);
            $ok = false;
            $message = 'Connection test failed: '.$e->getMessage();
        }

        $setting->update([
            'last_connection_status' => $ok ? 'success' : 'failed',
            'last_connection_message' => $message,
            'last_connection_tested_at' => now(),
        ]);

        return ['ok' => $ok, 'message' => $message];
    }

    /**
     * Retrieve pickup stores from the API.
     *
     * @return array<int,array{id:int,name:string}>
     */
    public function stores(): array
    {
        $setting = $this->setting();
        $response = $this->client($setting)->stores(
            $setting->api_key ?? '',
            $setting->secret_key ?? '',
            $setting->merchant_id ?? ''
        );

        if (! $response->successful()) {
            return [];
        }

        $items = $response->json('data') ?? $response->json() ?? [];

        return collect($items)->map(fn ($s) => [
            'id' => $s['id'] ?? $s['store_id'] ?? null,
            'name' => $s['name'] ?? $s['store_name'] ?? 'Unknown',
        ])->filter(fn ($s) => $s['id'] !== null)->values()->all();
    }

    /**
     * Retrieve cities list.
     *
     * @return array<int,array{id:int,name:string}>
     *
     * @throws ValidationException
     */
    public function cities(): array
    {
        $setting = $this->setting();
        $response = $this->client($setting)->cities(
            $setting->api_key ?? '',
            $setting->secret_key ?? '',
            $setting->merchant_id ?? ''
        );

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'city' => $response->json('message') ?? 'Could not load cities.',
            ]);
        }

        return $this->mapLocationList($response->json('data') ?? $response->json() ?? []);
    }

    /**
     * Retrieve zones for a city.
     *
     * @return array<int,array{id:int,name:string}>
     *
     * @throws ValidationException
     */
    public function zones(int $cityId): array
    {
        $setting = $this->setting();
        $response = $this->client($setting)->zones(
            $setting->api_key ?? '',
            $setting->secret_key ?? '',
            $setting->merchant_id ?? '',
            $cityId
        );

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'zone' => $response->json('message') ?? 'Could not load zones.',
            ]);
        }

        return $this->mapLocationList($response->json('data') ?? $response->json() ?? []);
    }

    /**
     * Retrieve areas for a zone.
     *
     * @return array<int,array{id:int,name:string}>
     *
     * @throws ValidationException
     */
    public function areas(int $zoneId): array
    {
        $setting = $this->setting();
        $response = $this->client($setting)->areas(
            $setting->api_key ?? '',
            $setting->secret_key ?? '',
            $setting->merchant_id ?? '',
            $zoneId
        );

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'area' => $response->json('message') ?? 'Could not load areas.',
            ]);
        }

        return $this->mapLocationList($response->json('data') ?? $response->json() ?? []);
    }

    /**
     * Book a shipment with Carrybee.
     *
     * @param  array<string,mixed>  $params  Validated booking parameters
     *
     * @throws ValidationException
     */
    public function book(Order $order, array $params): Shipment
    {
        $setting = $this->setting();

        if (! $setting->enabled || ! $setting->configured()) {
            throw ValidationException::withMessages(['carrybee' => 'Carrybee is disabled or not configured. Open Settings → Courier → Carrybee first.']);
        }
        if ($order->status === 'cancelled') {
            throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Carrybee.']);
        }

        $codAmount = max(0, (float) $order->total - (float) $order->payments->where('status', 'paid')->sum('amount'));

        $shipment = DB::transaction(function () use ($order, $setting, $codAmount): Shipment {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status === 'cancelled') {
                throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Carrybee.']);
            }
            $existing = $lockedOrder->shipments()->whereIn('booking_state', self::ACTIVE_STATES)->first();
            if ($existing) {
                throw ValidationException::withMessages(['shipment' => 'This order already has an active courier shipment.']);
            }

            return Shipment::create([
                'order_id' => $lockedOrder->id,
                'courier' => 'carrybee',
                'config_revision' => $setting->config_revision,
                'invoice' => $lockedOrder->order_number,
                'booking_state' => 'submitting',
                'cod_amount' => $codAmount,
            ]);
        }, 3);

        $storeId = (int) ($setting->meta['store_id'] ?? 0);

        $payload = array_filter([
            'store_id' => $storeId,
            'recipient_name' => $order->customer_name,
            'recipient_phone' => $order->customer_phone,
            'recipient_address' => $params['address'],
            'city_id' => (int) $params['city_id'],
            'zone_id' => (int) $params['zone_id'],
            'area_id' => isset($params['area_id']) && $params['area_id'] !== '' && $params['area_id'] !== null ? (int) $params['area_id'] : null,
            'cod_amount' => (float) ($params['cod_amount'] ?? $codAmount),
            'weight' => (float) ($params['weight'] ?? 0.5),
            'note' => filled($params['note'] ?? null) ? $params['note'] : null,
            'merchant_order_id' => $shipment->invoice,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->client($setting)->createOrder(
                $setting->api_key ?? '',
                $setting->secret_key ?? '',
                $setting->merchant_id ?? '',
                $payload
            );

            $body = $response->json();

            if (! $response->successful()) {
                $shipment->update([
                    'booking_state' => $response->serverError() ? 'outcome_unknown' : 'failed',
                    'failure_reason' => $body['message'] ?? 'Carrybee rejected the shipment.',
                ]);

                return $shipment->refresh();
            }

            $trackingCode = data_get($body, 'data.tracking_code');

            if (blank($trackingCode)) {
                $shipment->update([
                    'booking_state' => 'outcome_unknown',
                    'failure_reason' => 'Carrybee returned an incomplete booking response.',
                ]);

                return $shipment->refresh();
            }

            $shipment->update([
                'tracking_code' => $trackingCode,
                'consignment_id' => $trackingCode,
                'booking_state' => 'booked',
                'booked_at' => now(),
                'provider_status' => data_get($body, 'data.transfer_status', 'Pending'),
                'failure_reason' => null,
            ]);

            return $shipment->refresh();
        } catch (ConnectionException) {
            $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => 'The booking request timed out or could not be completed. Reconcile before trying again.']);

            return $shipment->refresh();
        } catch (ValidationException $e) {
            $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => $e->getMessage()]);

            return $shipment->refresh();
        } catch (Throwable $e) {
            report($e);
            $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => 'The booking outcome could not be confirmed. Reconcile before trying again.']);

            return $shipment->refresh();
        }
    }

    /**
     * Refresh the status of an existing shipment.
     */
    public function refreshShipment(Shipment $shipment): Shipment
    {
        abort_unless(
            $shipment->booking_state === 'booked' || $shipment->booking_state === 'outcome_unknown',
            422,
            'This shipment cannot be refreshed yet.'
        );

        $setting = $this->setting();

        $response = $this->client($setting)->orderStatus(
            $setting->api_key ?? '',
            $setting->secret_key ?? '',
            $setting->merchant_id ?? '',
            (string) $shipment->tracking_code
        );

        $body = $response->json();

        if (! $response->successful()) {
            $shipment->update(['failure_reason' => $body['message'] ?? 'Carrybee could not confirm this shipment.']);

            return $shipment->refresh();
        }

        $data = $body['data'] ?? $body;
        $rawStatus = $data['transfer_status'] ?? null;

        if (blank($rawStatus)) {
            return $shipment->refresh();
        }

        $trackingCode = $data['tracking_code'] ?? $shipment->tracking_code;

        if ($shipment->booking_state === 'outcome_unknown' && $trackingCode) {
            $shipment->update([
                'tracking_code' => $trackingCode,
                'consignment_id' => $trackingCode,
                'booking_state' => 'booked',
                'booked_at' => $shipment->booked_at ?? now(),
                'failure_reason' => null,
            ]);
        }

        $shipment->update([
            'provider_status' => $rawStatus,
            'local_status' => $this->mapStatus($rawStatus),
            'last_synced_at' => now(),
        ]);

        return $shipment->refresh();
    }

    /**
     * Map a raw Carrybee transfer_status to our internal local_status.
     */
    private function mapStatus(?string $rawStatus): string
    {
        return match (strtolower((string) $rawStatus)) {
            'pending', 'processing', 'confirmed' => 'booked',
            'picked', 'in_transit', 'in transit', 'on the way' => 'in_transit',
            'delivered', 'completed' => 'delivered',
            'cancelled', 'canceled', 'returned' => 'returned',
            'failed', 'lost' => 'lost',
            default => 'unknown',
        };
    }

    /**
     * Normalise a raw location list from the API.
     *
     * @param  array<mixed>  $items
     * @return array<int,array{id:int|string,name:string}>
     */
    private function mapLocationList(array $items): array
    {
        return collect($items)->map(fn ($item) => [
            'id' => $item['id'] ?? $item['city_id'] ?? $item['zone_id'] ?? $item['area_id'] ?? null,
            'name' => $item['name'] ?? $item['city_name'] ?? $item['zone_name'] ?? $item['area_name'] ?? '—',
        ])->filter(fn ($item) => $item['id'] !== null)->values()->all();
    }
}
