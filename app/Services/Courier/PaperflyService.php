<?php

namespace App\Services\Courier;

use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StoreSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaperflyService
{
    private const ACTIVE_STATES = ['pending', 'submitting', 'booked', 'outcome_unknown'];

    public function setting(): CourierSetting
    {
        return CourierSetting::query()->firstOrCreate(['courier' => 'paperfly'], ['config_revision' => 1]);
    }

    public function client(): PaperflyClient
    {
        $setting = $this->setting();
        if (! $setting->configured()) {
            throw ValidationException::withMessages(['paperfly' => 'Paperfly credentials are not configured.']);
        }

        return new PaperflyClient($setting);
    }

    public function testConnection(): string
    {
        $setting = $this->setting();
        if (! $setting->configured()) {
            throw ValidationException::withMessages(['connection' => 'Enter the merchant ID, API key, and password before testing the connection.']);
        }

        try {
            // Paperfly has no documented read-only "ping"/balance endpoint, so the test
            // tracks a sentinel order number: any well-formed response (found or not found)
            // confirms the credentials and endpoint are reachable without creating a parcel.
            $response = (new PaperflyClient($setting))->trackOrder('BC-CONNECTION-TEST');
            $json = $response->json();
            $unauthorized = $this->looksUnauthorized($response, $json);
            $ok = $response->successful() && ! $unauthorized && is_array($json);
            $message = $ok ? 'Connection successful.' : $this->providerMessage($json, 'Paperfly rejected the connection.');
            $setting->update(['last_connection_status' => $ok ? 'success' : 'failed', 'last_connection_message' => $message, 'last_connection_tested_at' => now()]);
            if (! $ok) {
                throw ValidationException::withMessages(['connection' => $message]);
            }

            return $message;
        } catch (ConnectionException) {
            $message = 'Paperfly could not be reached within the configured timeout.';
            $setting->update(['last_connection_status' => 'failed', 'last_connection_message' => $message, 'last_connection_tested_at' => now()]);
            throw ValidationException::withMessages(['connection' => $message]);
        }
    }

    public function book(Order $order, string $customerThana, ?string $note = null): Shipment
    {
        $setting = $this->setting();
        if (! $setting->enabled || ! $setting->configured()) {
            throw ValidationException::withMessages(['paperfly' => 'Paperfly is disabled or not configured. Open Settings → Courier → Paperfly first.']);
        }
        if ($order->status === 'cancelled') {
            throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Paperfly.']);
        }

        $shipment = DB::transaction(function () use ($order, $setting): Shipment {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status === 'cancelled') {
                throw ValidationException::withMessages(['order' => 'Cancelled orders cannot be sent to Paperfly.']);
            }
            $existing = $lockedOrder->shipments()->whereIn('booking_state', self::ACTIVE_STATES)->first();
            if ($existing) {
                throw ValidationException::withMessages(['shipment' => 'This order already has an active courier shipment.']);
            }

            return Shipment::create([
                'order_id' => $lockedOrder->id, 'courier' => 'paperfly', 'config_revision' => $setting->config_revision,
                'invoice' => $lockedOrder->order_number, 'booking_state' => 'submitting', 'cod_amount' => $this->codAmount($lockedOrder),
            ]);
        }, 3);

        $meta = $setting->meta ?? [];
        $payload = [
            'OrderNo' => $shipment->invoice,
            'MerchantName' => (string) StoreSetting::query()->where('key', 'store_name')->value('value'),
            'MerchantAddress' => (string) StoreSetting::query()->where('key', 'store_address')->value('value'),
            'MerchantThana' => (string) ($meta['merchant_thana'] ?? ''),
            'MerchantDistrict' => (string) ($meta['merchant_district'] ?? ''),
            'MerchantPhone' => $this->phone((string) ($meta['merchant_phone'] ?? StoreSetting::query()->where('key', 'phone')->value('value'))),
            'SizeWeight' => 'standard',
            'productDetails' => $this->productSummary($order),
            'packagePrice' => (float) $shipment->cod_amount,
            'deliveryType' => 'regular',
            'CustomerName' => $order->customer_name,
            'CustomerAddress' => $order->customer_address,
            'CustomerThana' => $customerThana,
            'CustomerDistrict' => (string) $order->customer_district,
            'CustomerPhone' => $this->phone($order->customer_phone),
        ];

        try {
            // Use the credentials captured with this booking intent. A concurrent credential rotation
            // must not silently submit an existing order to a different merchant account.
            $response = (new PaperflyClient($setting))->createOrder($payload);
            $json = $response->json();
            if (! $response->successful() || $this->looksUnauthorized($response, $json) || $this->looksRejected($json)) {
                $shipment->update(['booking_state' => $response->serverError() ? 'outcome_unknown' : 'failed', 'failure_reason' => $this->providerMessage($json, 'Paperfly rejected the shipment.')]);

                return $shipment->refresh();
            }
            $trackingCode = $this->extractTrackingCode($json);
            if (blank($trackingCode)) {
                $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => 'Paperfly returned an incomplete booking response.']);

                return $shipment->refresh();
            }

            return $this->markBooked($shipment, $trackingCode, (string) data_get($json, 'status', 'in_review'));
        } catch (ConnectionException) {
            $shipment->update(['booking_state' => 'outcome_unknown', 'failure_reason' => 'The booking request timed out or could not be completed. Reconcile before trying again.']);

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
        $response = $this->client()->trackOrder($shipment->invoice);
        $json = $response->json();
        // 'status' is Paperfly's generic success/failure flag (handled by looksRejected()),
        // not the delivery state — the delivery state lives under order_status/delivery_status.
        $status = data_get($json, 'order_status') ?? data_get($json, 'delivery_status');
        if (! $response->successful() || blank($status)) {
            if ($reconcile) {
                $shipment->update(['failure_reason' => $this->providerMessage($json, 'Paperfly could not confirm this shipment.')]);
            }

            return $shipment->refresh();
        }

        return $this->recordStatus($shipment, (string) $status, 'manual');
    }

    private function markBooked(Shipment $shipment, string $trackingCode, string $status): Shipment
    {
        $shipment->update(['tracking_code' => $trackingCode, 'consignment_id' => $trackingCode, 'booking_state' => 'booked', 'booked_at' => now(), 'failure_reason' => null]);

        return $this->recordStatus($shipment, $status, 'booking');
    }

    private function recordStatus(Shipment $shipment, string $providerStatus, string $source): Shipment
    {
        $local = match (Str::lower($providerStatus)) {
            'pending', 'picked', 'in_review', 'processing', 'shuttle' => 'in_progress',
            'delivered' => 'delivered',
            'partial_delivered', 'partial delivery' => 'partial_delivered',
            'cancelled', 'returned', 'return' => 'cancelled',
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

    /** @param array<string, mixed>|null $json */
    private function looksUnauthorized($response, ?array $json): bool
    {
        if ($response->status() === 401 || $response->status() === 403) {
            return true;
        }
        $message = Str::lower((string) ($json['message'] ?? $json['error'] ?? ''));

        return str_contains($message, 'invalid') && (str_contains($message, 'key') || str_contains($message, 'password') || str_contains($message, 'merchant') || str_contains($message, 'auth'));
    }

    /** @param array<string, mixed>|null $json */
    private function looksRejected(?array $json): bool
    {
        if (! is_array($json)) {
            return true;
        }
        $status = $json['status'] ?? $json['success'] ?? null;

        return $status === false || $status === 0 || $status === '0' || Str::lower((string) $status) === 'failed' || Str::lower((string) $status) === 'error';
    }

    /** @param array<string, mixed>|null $json */
    private function extractTrackingCode(?array $json): ?string
    {
        $code = data_get($json, 'tracking_code') ?? data_get($json, 'order_id') ?? data_get($json, 'consignment_id') ?? data_get($json, 'OrderNo');

        return filled($code) ? (string) $code : null;
    }

    /** @param array<string, mixed>|null $json */
    private function providerMessage(?array $json, string $fallback): string
    {
        return Str::limit(trim((string) (($json['message'] ?? null) ?? ($json['error'] ?? null) ?? $fallback)), 500, '');
    }
}
