<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Courier\CarrybeeService;
use App\Services\Courier\PaperflyService;
use App\Services\Courier\PathaoService;
use App\Services\Courier\SteadfastService;
use Illuminate\Contracts\View\View;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class CourierController extends Controller
{
    public function edit(SteadfastService $steadfast): View
    {
        return view('admin.settings.courier', ['setting' => $steadfast->setting()]);
    }

    public function update(Request $request, SteadfastService $steadfast): RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'api_key' => ['nullable', 'string', 'max:500'], 'secret_key' => ['nullable', 'string', 'max:500'], 'clear_api_key' => ['nullable', 'boolean'], 'clear_secret_key' => ['nullable', 'boolean']]);
        $setting = $steadfast->setting();
        $apiKey = $data['clear_api_key'] ?? false ? null : (($data['api_key'] ?? '') !== '' ? $data['api_key'] : $this->encryptedValue($setting, 'api_key'));
        $secretKey = $data['clear_secret_key'] ?? false ? null : (($data['secret_key'] ?? '') !== '' ? $data['secret_key'] : $this->encryptedValue($setting, 'secret_key'));
        if ($data['enabled'] && (! $apiKey || ! $secretKey)) {
            throw ValidationException::withMessages(['enabled' => 'Both credentials are required before enabling Steadfast.']);
        }
        $changed = $apiKey !== $this->encryptedValue($setting, 'api_key') || $secretKey !== $this->encryptedValue($setting, 'secret_key');
        $setting->update(['enabled' => (bool) $data['enabled'], 'api_key' => $apiKey, 'secret_key' => $secretKey, 'config_revision' => $changed ? $setting->config_revision + 1 : $setting->config_revision, 'last_connection_status' => $changed ? null : $setting->last_connection_status, 'last_connection_message' => $changed ? null : $setting->last_connection_message, 'last_connection_tested_at' => $changed ? null : $setting->last_connection_tested_at]);

        return back()->with('success', 'Steadfast settings saved.');
    }

    public function test(SteadfastService $steadfast): RedirectResponse
    {
        $steadfast->testConnection();

        return back()->with('success', 'Steadfast connection test succeeded.');
    }

    public function book(Request $request, Order $order, SteadfastService $steadfast): RedirectResponse
    {
        if (in_array($order->review_status, ['needs_confirmation', 'needs_correction'], true)) {
            return back()->with('error', 'এই অর্ডারটি COD রিভিউতে আটকে আছে ('.($order->review_status === 'needs_correction' ? 'সংশোধন প্রয়োজন' : 'নিশ্চিতকরণ প্রয়োজন').')। বুক করার আগে রিভিউ সম্পন্ন করুন।');
        }

        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        try {
            $shipment = $steadfast->book($order, $data['note'] ?? null);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Steadfast booking failed. Please check the courier settings and try again.');
        }

        return back()->with($shipment->booking_state === 'booked' ? 'success' : 'error', $shipment->booking_state === 'booked' ? 'Shipment booked with Steadfast.' : ($shipment->failure_reason ?? 'Shipment booking needs reconciliation.'));
    }

    public function editPaperfly(PaperflyService $paperfly): View
    {
        return view('admin.settings.courier-paperfly', ['setting' => $paperfly->setting()]);
    }

    public function updatePaperfly(Request $request, PaperflyService $paperfly): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'merchant_id' => ['nullable', 'string', 'max:500'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'clear_merchant_id' => ['nullable', 'boolean'],
            'clear_api_key' => ['nullable', 'boolean'],
            'clear_secret_key' => ['nullable', 'boolean'],
            'merchant_thana' => ['nullable', 'string', 'max:100'],
            'merchant_district' => ['nullable', 'string', 'max:100'],
            'merchant_phone' => ['nullable', 'string', 'max:30'],
        ]);
        $setting = $paperfly->setting();
        $merchantId = $data['clear_merchant_id'] ?? false ? null : (($data['merchant_id'] ?? '') !== '' ? $data['merchant_id'] : $this->encryptedValue($setting, 'merchant_id'));
        $apiKey = $data['clear_api_key'] ?? false ? null : (($data['api_key'] ?? '') !== '' ? $data['api_key'] : $this->encryptedValue($setting, 'api_key'));
        $secretKey = $data['clear_secret_key'] ?? false ? null : (($data['secret_key'] ?? '') !== '' ? $data['secret_key'] : $this->encryptedValue($setting, 'secret_key'));
        if ($data['enabled'] && (! $apiKey || ! $secretKey || ! $merchantId)) {
            throw ValidationException::withMessages(['enabled' => 'Merchant ID, API key, and password are all required before enabling Paperfly.']);
        }
        $changed = $apiKey !== $this->encryptedValue($setting, 'api_key') || $secretKey !== $this->encryptedValue($setting, 'secret_key') || $merchantId !== $this->encryptedValue($setting, 'merchant_id');
        $meta = array_filter([
            'merchant_thana' => $data['merchant_thana'] ?? ($setting->meta['merchant_thana'] ?? null),
            'merchant_district' => $data['merchant_district'] ?? ($setting->meta['merchant_district'] ?? null),
            'merchant_phone' => $data['merchant_phone'] ?? ($setting->meta['merchant_phone'] ?? null),
        ], fn ($value) => filled($value));
        $setting->update([
            'enabled' => (bool) $data['enabled'], 'merchant_id' => $merchantId, 'api_key' => $apiKey, 'secret_key' => $secretKey, 'meta' => $meta,
            'config_revision' => $changed ? $setting->config_revision + 1 : $setting->config_revision,
            'last_connection_status' => $changed ? null : $setting->last_connection_status,
            'last_connection_message' => $changed ? null : $setting->last_connection_message,
            'last_connection_tested_at' => $changed ? null : $setting->last_connection_tested_at,
        ]);

        return back()->with('success', 'Paperfly settings saved.');
    }

    public function testPaperfly(PaperflyService $paperfly): RedirectResponse
    {
        $paperfly->testConnection();

        return back()->with('success', 'Paperfly connection test succeeded.');
    }

    public function bookPaperfly(Request $request, Order $order, PaperflyService $paperfly): RedirectResponse
    {
        if (in_array($order->review_status, ['needs_confirmation', 'needs_correction'], true)) {
            return back()->with('error', 'এই অর্ডারটি COD রিভিউতে আটকে আছে ('.($order->review_status === 'needs_correction' ? 'সংশোধন প্রয়োজন' : 'নিশ্চিতকরণ প্রয়োজন').')। বুক করার আগে রিভিউ সম্পন্ন করুন।');
        }

        $data = $request->validate(['thana' => ['required', 'string', 'max:100'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $shipment = $paperfly->book($order, $data['thana'], $data['note'] ?? null);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Paperfly booking failed. Please check the courier settings and try again.');
        }

        return back()->with($shipment->booking_state === 'booked' ? 'success' : 'error', $shipment->booking_state === 'booked' ? 'Shipment booked with Paperfly.' : ($shipment->failure_reason ?? 'Shipment booking needs reconciliation.'));
    }

    public function editPathao(PathaoService $pathao): View
    {
        return view('admin.settings.courier-pathao', ['setting' => $pathao->setting()]);
    }

    public function updatePathao(Request $request, PathaoService $pathao): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'merchant_id' => ['nullable', 'string', 'max:500'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'auxiliary_secret' => ['nullable', 'string', 'max:500'],
            'clear_merchant_id' => ['nullable', 'boolean'],
            'clear_api_key' => ['nullable', 'boolean'],
            'clear_secret_key' => ['nullable', 'boolean'],
            'clear_auxiliary_secret' => ['nullable', 'boolean'],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'sandbox' => ['nullable', 'boolean'],
        ]);
        $setting = $pathao->setting();
        $username = $data['clear_merchant_id'] ?? false ? null : (($data['merchant_id'] ?? '') !== '' ? $data['merchant_id'] : $this->encryptedValue($setting, 'merchant_id'));
        $clientId = $data['clear_api_key'] ?? false ? null : (($data['api_key'] ?? '') !== '' ? $data['api_key'] : $this->encryptedValue($setting, 'api_key'));
        $clientSecret = $data['clear_secret_key'] ?? false ? null : (($data['secret_key'] ?? '') !== '' ? $data['secret_key'] : $this->encryptedValue($setting, 'secret_key'));
        $password = $data['clear_auxiliary_secret'] ?? false ? null : (($data['auxiliary_secret'] ?? '') !== '' ? $data['auxiliary_secret'] : $this->encryptedValue($setting, 'auxiliary_secret'));
        $storeId = $data['store_id'] ?? ($setting->meta['store_id'] ?? null);
        if ($data['enabled'] && (! $clientId || ! $clientSecret || ! $username || ! $password || ! $storeId)) {
            throw ValidationException::withMessages(['enabled' => 'Client ID, client secret, username, password, and store ID are all required before enabling Pathao.']);
        }
        $changed = $clientId !== $this->encryptedValue($setting, 'api_key') || $clientSecret !== $this->encryptedValue($setting, 'secret_key') || $username !== $this->encryptedValue($setting, 'merchant_id') || $password !== $this->encryptedValue($setting, 'auxiliary_secret');
        $meta = array_filter([
            'store_id' => $storeId,
            'sandbox' => array_key_exists('sandbox', $data) ? (bool) $data['sandbox'] : ($setting->meta['sandbox'] ?? true),
        ], fn ($value) => $value !== null);
        $setting->update([
            'enabled' => (bool) $data['enabled'], 'merchant_id' => $username, 'api_key' => $clientId, 'secret_key' => $clientSecret, 'auxiliary_secret' => $password, 'meta' => $meta,
            'config_revision' => $changed ? $setting->config_revision + 1 : $setting->config_revision,
            // A credential change invalidates any cached OAuth token as well as the last test result.
            'token_cache' => $changed ? null : $this->encryptedValue($setting, 'token_cache'),
            'last_connection_status' => $changed ? null : $setting->last_connection_status,
            'last_connection_message' => $changed ? null : $setting->last_connection_message,
            'last_connection_tested_at' => $changed ? null : $setting->last_connection_tested_at,
        ]);

        return back()->with('success', 'Pathao settings saved.');
    }

    public function testPathao(PathaoService $pathao): RedirectResponse
    {
        $pathao->testConnection();

        return back()->with('success', 'Pathao connection test succeeded.');
    }

    public function bookPathao(Request $request, Order $order, PathaoService $pathao): RedirectResponse
    {
        if (in_array($order->review_status, ['needs_confirmation', 'needs_correction'], true)) {
            return back()->with('error', 'এই অর্ডারটি COD রিভিউতে আটকে আছে ('.($order->review_status === 'needs_correction' ? 'সংশোধন প্রয়োজন' : 'নিশ্চিতকরণ প্রয়োজন').')। বুক করার আগে রিভিউ সম্পন্ন করুন।');
        }

        $data = $request->validate([
            'recipient_city' => ['required', 'integer'],
            'recipient_zone' => ['required', 'integer'],
            'recipient_area' => ['nullable', 'integer'],
            'delivery_type' => ['required', 'integer', 'in:48,12'],
            'item_type' => ['required', 'integer', 'in:1,2'],
            'item_weight' => ['required', 'numeric', 'min:0.1', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $shipment = $pathao->book(
                $order, $data['recipient_city'], $data['recipient_zone'], $data['recipient_area'] ?? null,
                $data['delivery_type'], $data['item_type'], (float) $data['item_weight'], $data['note'] ?? null,
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Pathao booking failed. Please check the courier settings and try again.');
        }

        return back()->with($shipment->booking_state === 'booked' ? 'success' : 'error', $shipment->booking_state === 'booked' ? 'Shipment booked with Pathao.' : ($shipment->failure_reason ?? 'Shipment booking needs reconciliation.'));
    }

    public function pathaoCities(PathaoService $pathao): JsonResponse
    {
        try {
            return response()->json(['data' => $pathao->cities()]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function pathaoZones(Request $request, PathaoService $pathao): JsonResponse
    {
        $data = $request->validate(['city' => ['required', 'integer']]);
        try {
            return response()->json(['data' => $pathao->zones($data['city'])]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function pathaoAreas(Request $request, PathaoService $pathao): JsonResponse
    {
        $data = $request->validate(['zone' => ['required', 'integer']]);
        try {
            return response()->json(['data' => $pathao->areas($data['zone'])]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function editCarrybee(CarrybeeService $carrybee): View
    {
        return view('admin.settings.courier-carrybee', ['setting' => $carrybee->setting()]);
    }

    public function updateCarrybee(Request $request, CarrybeeService $carrybee): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'merchant_id' => ['nullable', 'string', 'max:500'],
            'clear_api_key' => ['nullable', 'boolean'],
            'clear_secret_key' => ['nullable', 'boolean'],
            'clear_merchant_id' => ['nullable', 'boolean'],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'sandbox' => ['nullable', 'boolean'],
        ]);
        $setting = $carrybee->setting();
        $clientId = $data['clear_api_key'] ?? false ? null : (($data['api_key'] ?? '') !== '' ? $data['api_key'] : $this->encryptedValue($setting, 'api_key'));
        $clientSecret = $data['clear_secret_key'] ?? false ? null : (($data['secret_key'] ?? '') !== '' ? $data['secret_key'] : $this->encryptedValue($setting, 'secret_key'));
        $clientContext = $data['clear_merchant_id'] ?? false ? null : (($data['merchant_id'] ?? '') !== '' ? $data['merchant_id'] : $this->encryptedValue($setting, 'merchant_id'));
        $storeId = $data['store_id'] ?? ($setting->meta['store_id'] ?? null);
        if ($data['enabled'] && (! $clientId || ! $clientSecret || ! $clientContext || ! $storeId)) {
            throw ValidationException::withMessages(['enabled' => 'Client ID, Client Secret, Client Context, and Store ID are all required before enabling Carrybee.']);
        }
        $changed = $clientId !== $this->encryptedValue($setting, 'api_key') || $clientSecret !== $this->encryptedValue($setting, 'secret_key') || $clientContext !== $this->encryptedValue($setting, 'merchant_id');
        $meta = array_filter([
            'store_id' => $storeId,
            'sandbox' => array_key_exists('sandbox', $data) ? (bool) $data['sandbox'] : ($setting->meta['sandbox'] ?? true),
        ], fn ($value) => $value !== null);
        $setting->update([
            'enabled' => (bool) $data['enabled'], 'api_key' => $clientId, 'secret_key' => $clientSecret, 'merchant_id' => $clientContext, 'meta' => $meta,
            'config_revision' => $changed ? $setting->config_revision + 1 : $setting->config_revision,
            'last_connection_status' => $changed ? null : $setting->last_connection_status,
            'last_connection_message' => $changed ? null : $setting->last_connection_message,
            'last_connection_tested_at' => $changed ? null : $setting->last_connection_tested_at,
        ]);

        return back()->with('success', 'Carrybee settings saved.');
    }

    public function testCarrybee(CarrybeeService $carrybee): RedirectResponse
    {
        $carrybee->testConnection();

        return back()->with('success', 'Carrybee connection test succeeded.');
    }

    public function bookCarrybee(Request $request, Order $order, CarrybeeService $carrybee): RedirectResponse
    {
        if (in_array($order->review_status, ['needs_confirmation', 'needs_correction'], true)) {
            return back()->with('error', 'এই অর্ডারটি COD রিভিউতে আটকে আছে ('.($order->review_status === 'needs_correction' ? 'সংশোধন প্রয়োজন' : 'নিশ্চিতকরণ প্রয়োজন').')। বুক করার আগে রিভিউ সম্পন্ন করুন।');
        }

        $data = $request->validate([
            'city_id' => ['required', 'integer'],
            'zone_id' => ['required', 'integer'],
            'area_id' => ['nullable', 'integer'],
            'address' => ['required', 'string', 'max:500'],
            'cod_amount' => ['required', 'numeric', 'min:0'],
            'weight' => ['required', 'numeric', 'min:0.1', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $shipment = $carrybee->book($order, $data);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Carrybee booking failed. Please check the courier settings and try again.');
        }

        return back()->with($shipment->booking_state === 'booked' ? 'success' : 'error', $shipment->booking_state === 'booked' ? 'Shipment booked with Carrybee. Tracking: '.$shipment->tracking_code : 'Carrybee booking status is unknown — check back or refresh.');
    }

    public function carrybeeCities(CarrybeeService $carrybee): JsonResponse
    {
        try {
            return response()->json(['data' => $carrybee->cities()]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function carrybeeZones(Request $request, CarrybeeService $carrybee): JsonResponse
    {
        $data = $request->validate(['city' => ['required', 'integer']]);
        try {
            return response()->json(['data' => $carrybee->zones($data['city'])]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function carrybeeAreas(Request $request, CarrybeeService $carrybee): JsonResponse
    {
        $data = $request->validate(['zone' => ['required', 'integer']]);
        try {
            return response()->json(['data' => $carrybee->areas($data['zone'])]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function refresh(Shipment $shipment, SteadfastService $steadfast, PaperflyService $paperfly, PathaoService $pathao, CarrybeeService $carrybee): RedirectResponse
    {
        $reconcile = $shipment->booking_state === 'outcome_unknown';

        if ($shipment->courier === 'carrybee') {
            $shipment = $carrybee->refreshShipment($shipment);
        } else {
            $shipment = match ($shipment->courier) {
                'steadfast' => $steadfast->refresh($shipment, $reconcile),
                'paperfly' => $paperfly->refresh($shipment, $reconcile),
                'pathao' => $pathao->refresh($shipment, $reconcile),
                default => abort(404),
            };
        }

        return back()->with($shipment->provider_status ? 'success' : 'error', $shipment->provider_status ? 'Delivery status refreshed.' : ($shipment->failure_reason ?? 'Delivery status could not be confirmed.'));
    }

    private function encryptedValue(CourierSetting $setting, string $field): mixed
    {
        try {
            return $setting->{$field};
        } catch (DecryptException) {
            return null;
        }
    }
}
