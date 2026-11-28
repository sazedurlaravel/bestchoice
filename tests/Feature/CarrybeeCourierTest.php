<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CarrybeeCourierTest extends TestCase
{
    use RefreshDatabase;

    private function enable(mixed $admin): void
    {
        $this->actingAs($admin)->put(route('admin.settings.courier.carrybee.update'), [
            'enabled' => 1,
            'api_key' => 'client-id-1',
            'secret_key' => 'client-secret-1',
            'merchant_id' => 'client-context-1',
            'store_id' => 7,
        ]);
    }

    private function fakeStores(): array
    {
        return ['data' => [['id' => 7, 'name' => 'Main Warehouse']]];
    }

    // Settings

    public function test_credentials_are_encrypted_preserved_and_never_rendered(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->put(route('admin.settings.courier.carrybee.update'), [
            'enabled' => 1,
            'api_key' => 'client-id-1',
            'secret_key' => 'client-secret-1',
            'merchant_id' => 'client-context-1',
            'store_id' => 7,
        ])->assertRedirect();

        $setting = CourierSetting::query()->where('courier', 'carrybee')->firstOrFail();
        $this->assertSame('client-id-1', $setting->api_key);
        $this->assertSame('client-secret-1', $setting->secret_key);
        $this->assertSame('client-context-1', $setting->merchant_id);
        $this->assertSame(7, $setting->meta['store_id']);
        $this->assertNotSame('client-id-1', $setting->getRawOriginal('api_key'));
        $this->assertNotSame('client-secret-1', $setting->getRawOriginal('secret_key'));
        $this->assertNotSame('client-context-1', $setting->getRawOriginal('merchant_id'));

        $log = AuditLog::query()->where('action', 'admin.settings.courier.carrybee.update')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('api_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('secret_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('merchant_id', $log->metadata ?? []);

        $setting->refresh();
        $this->actingAs($admin)->get(route('admin.settings.courier.carrybee'))
            ->assertOk()
            ->assertDontSee('client-id-1')
            ->assertDontSee('client-secret-1')
            ->assertDontSee('client-context-1')
            ->assertSee($setting->maskedPreview('api_key'))
            ->assertSee($setting->maskedPreview('secret_key'))
            ->assertSee($setting->maskedPreview('merchant_id'));
    }

    public function test_delete_clears_a_saved_credential_and_replace_updates_another(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);

        $this->actingAs($admin)->put(route('admin.settings.courier.carrybee.update'), [
            'enabled' => 0,
            'clear_secret_key' => 1,
            'api_key' => 'new-client-id',
            'store_id' => 7,
        ])->assertRedirect();

        $setting = CourierSetting::query()->where('courier', 'carrybee')->firstOrFail();
        $this->assertNull($setting->secret_key);
        $this->assertSame('new-client-id', $setting->api_key);
        $this->assertFalse($setting->configured());
        $this->actingAs($admin)->get(route('admin.settings.courier.carrybee'))
            ->assertOk()
            ->assertDontSee('new-client-id')
            ->assertSee($setting->maskedPreview('api_key'));
    }

    public function test_enabling_requires_all_credentials_and_a_store_id(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.courier.carrybee.update'), [
            'enabled' => 1, 'api_key' => 'client-id-1', 'merchant_id' => 'client-context-1',
        ])->assertSessionHasErrors('enabled');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'carrybee', 'enabled' => false]);
    }

    // Connection test

    public function test_connection_test_calls_stores_endpoint_with_correct_headers(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/stores' => Http::response($this->fakeStores())]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.carrybee.test'))->assertRedirect()->assertSessionHas('success');
        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/api/v2/stores')
                && $request->header('Client-ID')[0] === 'client-id-1'
                && $request->header('Client-Secret')[0] === 'client-secret-1'
                && $request->header('Client-Context')[0] === 'client-context-1';
        });
        $this->assertDatabaseHas('courier_settings', ['courier' => 'carrybee', 'last_connection_status' => 'success']);
    }

    public function test_connection_test_marks_failed_on_unauthorized_response(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/stores' => Http::response(['message' => 'Invalid credentials'], 401)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.carrybee.test'))->assertSessionHasErrors('connection');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'carrybee', 'last_connection_status' => 'failed']);
    }

    public function test_connection_test_marks_failed_on_network_error(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/stores' => Http::failedConnection()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.carrybee.test'))->assertSessionHasErrors('connection');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'carrybee', 'last_connection_status' => 'failed']);
    }

    // Booking

    public function test_booking_sends_correct_payload_and_creates_booked_shipment(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/orders' => Http::response([
            'data' => ['tracking_code' => 'CBY-001', 'transfer_status' => 'Pending'],
        ])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-1', 'customer_name' => 'Rahim Ahmed',
            'customer_phone' => '+8801712345678', 'customer_address' => 'House 10, Road 5',
            'customer_district' => 'Dhaka', 'subtotal' => 1200, 'shipping_charge' => 60,
            'total' => 1260, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $product = Product::factory()->create();
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => 'Test Item', 'product_sku' => 'SKU-1',
            'quantity' => 2, 'unit_price' => 600, 'subtotal' => 1200,
        ]);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), [
            'city_id' => 1, 'zone_id' => 2, 'area_id' => 3,
            'address' => 'House 10, Road 5, Dhaka', 'cod_amount' => 1260, 'weight' => 1.5,
            'note' => 'Handle with care',
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'invoice' => 'BC-CBY-1', 'courier' => 'carrybee', 'booking_state' => 'booked',
            'tracking_code' => 'CBY-001', 'consignment_id' => 'CBY-001', 'cod_amount' => 1260,
        ]);
        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/api/v2/orders')
                && $request['store_id'] === 7 && $request['city_id'] === 1
                && $request['zone_id'] === 2 && $request['area_id'] === 3
                && (float) $request['cod_amount'] === 1260.0
                && $request['recipient_name'] === 'Rahim Ahmed';
        });
    }

    public function test_duplicate_booking_is_blocked_on_same_courier(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/orders' => Http::response([
            'data' => ['tracking_code' => 'CBY-003', 'transfer_status' => 'Pending'],
        ])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-3', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $params = ['city_id' => 1, 'zone_id' => 2, 'address' => 'House 1, Dhaka', 'cod_amount' => 500, 'weight' => 1];
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), $params)->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-CBY-3', 'booking_state' => 'booked']);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), $params)->assertSessionHasErrors('shipment');
        Http::assertSentCount(1);
    }

    public function test_booking_is_blocked_when_order_already_has_an_active_steadfast_shipment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-4', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        Shipment::create([
            'order_id' => $order->id, 'courier' => 'steadfast',
            'config_revision' => 1, 'invoice' => $order->order_number, 'booking_state' => 'booked',
        ]);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), [
            'city_id' => 1, 'zone_id' => 2, 'address' => 'House 1', 'cod_amount' => 500, 'weight' => 1,
        ])->assertSessionHasErrors('shipment');
        $this->assertDatabaseCount('shipments', 1);
    }

    public function test_timeout_on_create_order_marks_shipment_as_outcome_unknown(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/orders' => Http::failedConnection()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-5', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $params = ['city_id' => 1, 'zone_id' => 2, 'address' => 'House 1, Dhaka', 'cod_amount' => 500, 'weight' => 1];
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), $params)->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-CBY-5', 'booking_state' => 'outcome_unknown']);
        // outcome_unknown also blocks a second submission
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), $params)->assertSessionHasErrors('shipment');
        Http::assertSentCount(1);
    }

    public function test_server_error_marks_shipment_as_outcome_unknown(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/orders' => Http::response(['message' => 'Server Error'], 500)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-6', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), [
            'city_id' => 1, 'zone_id' => 2, 'address' => 'House 1, Dhaka', 'cod_amount' => 500, 'weight' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-CBY-6', 'booking_state' => 'outcome_unknown']);
    }

    public function test_client_error_marks_shipment_as_failed(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/orders' => Http::response(['message' => 'Invalid store'], 422)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-7', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), [
            'city_id' => 1, 'zone_id' => 2, 'address' => 'House 1, Dhaka', 'cod_amount' => 500, 'weight' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-CBY-7', 'booking_state' => 'failed']);
    }

    public function test_disabled_courier_returns_validation_error_and_creates_no_shipment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $order = Order::create([
            'order_number' => 'BC-CBY-DISABLED', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $this->actingAs($admin)->post(route('admin.orders.carrybee.book', $order), [
            'city_id' => 1, 'zone_id' => 2, 'address' => 'House 1, Dhaka', 'cod_amount' => 500, 'weight' => 1,
        ])->assertRedirect()->assertSessionHasErrors('carrybee');
        $this->assertDatabaseCount('shipments', 0);
    }

    // Status refresh

    public function test_refresh_maps_documented_statuses_to_local_values(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.carrybee.com/api/v2/orders/*' => Http::sequence()
                ->push(['data' => ['tracking_code' => 'CBY-010', 'transfer_status' => 'Delivered']])
                ->push(['data' => ['tracking_code' => 'CBY-010', 'transfer_status' => 'In Transit']])
                ->push(['data' => ['tracking_code' => 'CBY-010', 'transfer_status' => 'Returned']])
                ->push(['data' => ['tracking_code' => 'CBY-010', 'transfer_status' => 'SomeFutureStatus']]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-10', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $shipment = Shipment::create([
            'order_id' => $order->id, 'courier' => 'carrybee', 'config_revision' => 1,
            'invoice' => $order->order_number, 'tracking_code' => 'CBY-010', 'booking_state' => 'booked',
        ]);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'local_status' => 'delivered']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'local_status' => 'in_transit']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'local_status' => 'returned']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id, 'provider_status' => 'SomeFutureStatus', 'local_status' => 'unknown',
        ]);
    }

    public function test_refresh_reconciles_outcome_unknown_shipment_when_tracking_code_is_returned(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.carrybee.com/api/v2/orders/*' => Http::response([
                'data' => ['tracking_code' => 'CBY-011', 'transfer_status' => 'Pending'],
            ]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create([
            'order_number' => 'BC-CBY-11', 'customer_name' => 'Customer',
            'customer_phone' => '01712345678', 'customer_address' => 'House 1',
            'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery',
        ]);
        $shipment = Shipment::create([
            'order_id' => $order->id, 'courier' => 'carrybee', 'config_revision' => 1,
            'invoice' => $order->order_number, 'tracking_code' => 'CBY-011', 'booking_state' => 'outcome_unknown',
        ]);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id, 'booking_state' => 'booked',
            'tracking_code' => 'CBY-011', 'local_status' => 'booked',
        ]);
    }

    // Location endpoints

    public function test_cities_endpoint_returns_normalised_list(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/cities' => Http::response([
            'data' => [['id' => 1, 'name' => 'Dhaka'], ['id' => 2, 'name' => 'Chittagong']],
        ])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->get(route('admin.carrybee.cities'))
            ->assertOk()
            ->assertJson(['data' => [['id' => 1, 'name' => 'Dhaka'], ['id' => 2, 'name' => 'Chittagong']]]);
    }

    public function test_zones_endpoint_scopes_to_the_requested_city(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/zones*' => Http::response(['data' => [['id' => 10, 'name' => 'Gulshan']]])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->get(route('admin.carrybee.zones', ['city_id' => 1]))
            ->assertOk()
            ->assertJson(['data' => [['id' => 10, 'name' => 'Gulshan']]]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'city_id=1'));
    }

    public function test_areas_endpoint_scopes_to_the_requested_zone(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sandbox.carrybee.com/api/v2/areas*' => Http::response(['data' => [['id' => 100, 'name' => 'Banani']]])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->get(route('admin.carrybee.areas', ['zone_id' => 10]))
            ->assertOk()
            ->assertJson(['data' => [['id' => 100, 'name' => 'Banani']]]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'zone_id=10'));
    }

    public function test_location_endpoints_send_correct_auth_headers_on_every_request(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.carrybee.com/api/v2/cities' => Http::response(['data' => []]),
            'sandbox.carrybee.com/api/v2/zones*' => Http::response(['data' => []]),
            'sandbox.carrybee.com/api/v2/areas*' => Http::response(['data' => []]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->get(route('admin.carrybee.cities'))->assertOk();
        $this->actingAs($admin)->get(route('admin.carrybee.zones', ['city_id' => 1]))->assertOk();
        $this->actingAs($admin)->get(route('admin.carrybee.areas', ['zone_id' => 10]))->assertOk();
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r): bool => $r->header('Client-ID')[0] === 'client-id-1'
            && $r->header('Client-Secret')[0] === 'client-secret-1'
            && $r->header('Client-Context')[0] === 'client-context-1');
    }
}
