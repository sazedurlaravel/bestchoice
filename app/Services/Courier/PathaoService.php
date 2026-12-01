<?php

namespace App\Services\Courier;

use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\Shipment;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PathaoService
{
    private const ACTIVE_STATES = ['pending', 'submitting', 'booked', 'outcome_unknown'];

    public function setting(): CourierSetting
    {
        return CourierSetting::query()->firstOrCreate(['courier' => 'pathao'], ['config_revision' => 1]);
    }

    public function client(?CourierSetting $setting = null): PathaoClient
    {
        $setting ??= $this->setting();
        $sandbox = (bool) ($setting->meta['sandbox'] ?? true);
        $baseUrl = $sandbox ? config('services.pathao.sandbox_base_url') : config('services.pathao.live_base_url');

        return new PathaoClient((string) $baseUrl, (int) config('services.pathao.timeout', 30), (int) config('services.pathao.connect_timeout', 10));
    }

    /**
     * Returns a valid bearer token for the given setting, issuing a fresh one from Pathao
     * when nothing is cached or the cached token is expired. Refresh-token exchange isn't
     * implemented; a new username/password login is used instead, which is simpler and still
     * correct at the cost of an occasional extra request.
     */
    public function accessToken(CourierSetting $setting): string
    {
        $cache = $setting->token_cache ?? [];
        $expiresAt = filled($cache['expires_at'] ?? null) ? Carbon::parse($cache['expires_at']) : null;
        if (filled($cache['access_token'] ?? null) && $expiresAt?->isFuture()) {
            return (string) $cache['access_token'];
        }

        $response = $this->client($setting)->issueToken(
            (string) $setting->api_key, (string) $setting->secret_key, (string) $setting->merchant_id, (string) $setting->auxiliary_secret,
        );
        $json = $response->json();
        $accessToken = data_get($json, 'access_token');
        if (! $response->successful() || blank($accessToken)) {
            throw ValidationException::withMessages(['pathao' => $this->providerMessage($json, 'Pathao rejected the credentials.')]);
        }

        $expiresIn = (int) data_get($json, 'expires_in', 3600);
        $setting->update(['token_cache' => [
            'access_token' => $accessToken,
            'refresh_token' => data_get($json, 'refresh_token'),
            'expires_at' => now()->addSeconds(max(60, $expiresIn - 60))->toIso8601String(),
        ]]);

        return (string) $accessToken;
    }

    public function testConnection(): string
    {
        $setting = $this->setting();
        if (! $setting->configured()) {
            throw ValidationException::withMessages(['connection' => 'Enter the client ID, client secret, username, password, and store ID before testing the connection.']);
        }

        try {
            $token = $this->accessToken($setting);
            $response = $this->client($setting)->cities($token);
            $ok = $response->successful() && is_array($response->json('data')) && $response->json('data') !== [];
            $message = $ok ? 'Connection successful.' : $this->providerMessage($response->json(), 'Pathao rejected the connection.');
            $setting->update(['last_connection_status' => $ok ? 'success' : 'failed', 'last_connection_message' => $message, 'last_connection_tested_at' => now()]);
            if (! $ok) {
                throw ValidationException::withMessages(['connection' => $message]);
            }

            return $message;
        } catch (ConnectionException) {
            $message = 'Pathao could not be reached within the configured timeout.';
            $setting->update(['last_connection_status' => 'failed', 'last_connection_message' => $message, 'last_connection_tested_at' => now()]);
            throw ValidationException::withMessages(['connection' => $message]);
        } catch (ValidationException $e) {
            // Normalize any validation failure (e.g. accessToken() rejecting bad credentials
            // under its own 'pathao' error key) onto the 'connection' key this method promises.
            $message = collect($e->errors())->flatten()->first() ?? 'Pathao rejected the connection.';
            $setting->update(['last_connection_status' => 'failed', 'last_connection_message' => $message, 'last_connection_tested_at' => now()]);
            throw ValidationException::withMessages(['connection' => $message]);
        }
    }

    /** @return array<int, array{id: int|string, name: string}> */
    public function cities(): array
    {
        $setting = $this->setting();
        $token = $this->accessToken($setting);
        $response = $this->client($setting)->cities($token);
        if (! $response->successful()) {
            throw ValidationException::withMessages(['pathao' => $this->providerMessage($response->json(), 'Could not fetch the Pathao city list.')]);
        }

        return $this->mapLocationList($response->json('data'));
    }

    /** @return array<int, array{id: int|string, name: string}> */
    public function zones(int $cityId): array
    {
        $setting = $this->setting();
        $token = $this->accessToken($setting);
        $response = $this->client($setting)->zones($token, $cityId);
        if (! $response->successful()) {
            throw ValidationException::withMessages(['pathao' => $this->providerMessage($response->json(), 'Could not fetch the Pathao zone list.')]);
        }

        return $this->mapLocationList($response->json('data'));
    }

    /** @return array<int, array{id: int|string, name: string}> */
    public function areas(int $zoneId): array
    {
        $setting = $this->setting();
        $token = $this->accessToken($setting);
        $response = $this->client($setting)->areas($token, $zoneId);
        if (! $response->successful()) {
            throw ValidationException::withMessages(['pathao' => $this->providerMessage($response->json(), 'Could not fetch the Pathao area list.')]);
        }

        return $this->mapLocationList($response->json('data'));
    }

    public function book(Order $order, int $recipientCity, int $recipientZone, ?int $recipientArea, int $deliveryType, int $itemType, float $itemWeight, ?string $note = null): Shipment
    {
        $setting = $this->setting();
        if (! $setting->enabled || ! $setting->configured()) {
            throw ValidationException::withMessages(['pathao' => 'Pathao is disabled or not configured. Open Settings → Courier → Pathao first.']);
        }
        if ($order->status === 'cancelled') {
            throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Pathao.']);
        }

        $shipment = DB::transaction(function () use ($order, $setting): Shipment {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status === 'cancelled') {
                throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Pathao.']);
            }
            $existing = $lockedOrder->shipments()->whereIn('booking_state', self::ACTIVE_STATES)->first();
            if ($existing) {
                throw ValidationException::withMessages(['shipment' => 'This order already has an active courier shipment.']);
            }

            return Shipment::create([
                'order_id' => $lockedOrder->id, 'courier' => 'pathao', 'config_revision' => $setting->config_revision,
                'invoice' => $lockedOrder->order_number, 'booking_state' => 'submitting', 'cod_amount' => $this->codAmount($lockedOrder),
            ]);
        }, 3);

        $payload = array_filter([
            'store_id' => (int) ($setting->meta['store_id'] ?? 0),
            'merchant_order_id' => $shipment->invoice,
            'recipient_name' => $order->customer_name,
            'recipient_phone' => $this->phone($order->customer_phone),
            'recipient_address' => $order->customer_address,
            'recipient_city' => $recipientCity,
            'recipient_zone' => $recipientZone,
            'recipient_area' => $recipientArea,
            'delivery_type' => $deliveryType,
            'item_type' => $itemType,
            'item_quantity' => max(1, (int) $order->items->sum('quantity')),
            'item_weight' => $itemWeight,
            'amount_to_collect' => (float) $shipment->cod_amount,
            'item_description' => $this->productSummary($order),
            'special_instruction' => filled($note) ? Str::limit(trim($note), 500, '') : null,
        ], fn ($value) => $value !== null);

        try {
            // Use the credentials captured with this booking intent. A concurrent credential rotation
            // must not silently submit an existing order to a different merchant account.
            $token = $this->accessToken($setting);
            $response = $this->client($setting)->createOrder($token, $payload);
            $json = $response->json();
            if (! $response->successful()) {
                $shipment->update(['booking_state' => $response->serverError() ? 'outcome_unknown' : 'failed', 'failure_reason' => $this->providerMessage($json, 'Pathao rejected the shipment.')]);

                return $shipment->refresh();
            }
            $consignmentId = data_get($json, 'data.consignment_id');
            if (blank($consignmentId)) {
                $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => 'Pathao returned an incomplete booking response.']);

                return $shipment->refresh();
            }

            return $this->markBooked($shipment, (string) $consignmentId, (string) data_get($json, 'data.order_status', 'Pending'));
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

    public function refresh(Shipment $shipment, bool $reconcile = false): Shipment
    {
        abort_unless($shipment->booking_state === 'booked' || ($reconcile && $shipment->booking_state === 'outcome_unknown'), 422, 'This shipment cannot be refreshed yet.');
        $setting = $this->setting();
        $token = $this->accessToken($setting);
        $response = $this->client($setting)->trackOrder($token, (string) $shipment->consignment_id);
        $json = $response->json();
        $status = data_get($json, 'data.order_status');
        if (! $response->successful() || blank($status)) {
            if ($reconcile) {
                $shipment->update(['failure_reason' => $this->providerMessage($json, 'Pathao could not confirm this shipment.')]);
            }

            return $shipment->refresh();
        }

        return $this->recordStatus($shipment, (string) $status, 'manual');
    }

    private function markBooked(Shipment $shipment, string $consignmentId, string $status): Shipment
    {
        $shipment->update(['consignment_id' => $consignmentId, 'tracking_code' => $consignmentId, 'booking_state' => 'booked', 'booked_at' => now(), 'failure_reason' => null]);

        return $this->recordStatus($shipment, $status, 'booking');
    }

    private function recordStatus(Shipment $shipment, string $providerStatus, string $source): Shipment
    {
        $local = match (Str::lower($providerStatus)) {
            'pending', 'pickup_requested', 'picked_up', 'at_the_sorting_hub', 'in_transit', 'received_at_last_mile_hub', 'assigned_for_delivery' => 'in_progress',
            'delivered' => 'delivered',
            'partial_delivered' => 'partial_delivered',
            'cancelled', 'return', 'returned', 'paid_return' => 'cancelled',
            default => 'unknown',
        };
        $shipment->update(['provider_status' => $providerStatus, 'local_status' => $local, 'last_synced_at' => now()]);
        $shipment->statusHistories()->create(['provider_status' => $providerStatus, 'local_status' => $local, 'source' => $source, 'observed_at' => now()]);

        return $shipment->refresh();
    }

    private function codAmount(Order $order): float
    {
        $paid = (float) $order->payments()->where('status', 'paid')->sum('amount');

        return max(0, round((((float) $order->total - $paid) * 100)) / 100);
    }

    private function phone(?string $phone): string
    {
        $normalized = preg_replace('/[^0-9+]/', '', (string) $phone);

        return Str::startsWith($normalized, '+880') ? '0'.substr($normalized, 4) : (Str::startsWith($normalized, '880') ? '0'.substr($normalized, 3) : $normalized);
    }

    private function productSummary(Order $order): string
    {
        $summary = $order->items->map(fn ($item) => $item->product_name.' x'.$item->quantity)->implode(', ');

        return Str::limit($summary !== '' ? $summary : 'Order '.$order->order_number, 250, '');
    }

    /** @return array<int, array{id: int|string, name: string}> */
    private function mapLocationList(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        return collect($data)->map(fn ($row) => [
            'id' => data_get($row, 'city_id') ?? data_get($row, 'zone_id') ?? data_get($row, 'area_id') ?? data_get($row, 'id'),
            'name' => (string) (data_get($row, 'city_name') ?? data_get($row, 'zone_name') ?? data_get($row, 'area_name') ?? data_get($row, 'name')),
        ])->filter(fn ($row) => filled($row['id']) && filled($row['name']))->values()->all();
    }

    /** @param array<string, mixed>|null $json */
    private function providerMessage(?array $json, string $fallback): string
    {
        return Str::limit(trim((string) (data_get($json, 'message') ?? data_get($json, 'error') ?? $fallback)), 500, '');
    }
}
