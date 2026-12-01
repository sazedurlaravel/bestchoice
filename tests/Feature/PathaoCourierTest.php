<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PathaoCourierTest extends TestCase
{
    use RefreshDatabase;

    private function enable($admin): void
    {
        $this->actingAs($admin)->put(route('admin.settings.courier.pathao.update'), [
            'enabled' => 1, 'merchant_id' => 'merchant@example.com', 'api_key' => 'client-id-1',
            'secret_key' => 'client-secret-1', 'auxiliary_secret' => 'account-password', 'store_id' => 42,
        ]);
    }

    private function fakeToken(): array
    {
        return ['access_token' => 'token-abc', 'refresh_token' => 'refresh-abc', 'expires_in' => 3600, 'token_type' => 'Bearer'];
    }

    public function test_credentials_are_encrypted_preserved_and_never_rendered(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.courier.pathao.update'), [
            'enabled' => 1, 'merchant_id' => 'merchant@example.com', 'api_key' => 'client-id-1',
            'secret_key' => 'client-secret-1', 'auxiliary_secret' => 'account-password', 'store_id' => 42,
        ])->assertRedirect();
        $setting = CourierSetting::query()->where('courier', 'pathao')->firstOrFail();
        $this->assertSame('client-id-1', $setting->api_key);
        $this->assertSame('merchant@example.com', $setting->merchant_id);
        $this->assertSame('account-password', $setting->auxiliary_secret);
        $this->assertSame(42, $setting->meta['store_id']);
        $this->assertNotSame('client-id-1', $setting->getRawOriginal('api_key'));
        $this->assertNotSame('account-password', $setting->getRawOriginal('auxiliary_secret'));
        $log = AuditLog::query()->where('action', 'admin.settings.courier.pathao.update')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('api_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('secret_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('merchant_id', $log->metadata ?? []);
        $this->assertArrayNotHasKey('auxiliary_secret', $log->metadata ?? []);
        $setting->refresh();
        $this->actingAs($admin)->get(route('admin.settings.courier.pathao'))->assertOk()
            ->assertDontSee('client-id-1')->assertDontSee('client-secret-1')->assertDontSee('merchant@example.com')->assertDontSee('account-password')
            ->assertSee($setting->maskedPreview('api_key'))->assertSee($setting->maskedPreview('secret_key'))
            ->assertSee($setting->maskedPreview('merchant_id'))->assertSee($setting->maskedPreview('auxiliary_secret'));
    }

    public function test_delete_clears_a_saved_credential_and_replace_updates_another(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);

        $this->actingAs($admin)->put(route('admin.settings.courier.pathao.update'), [
            'enabled' => 0, 'clear_auxiliary_secret' => 1, 'api_key' => 'new-client-id', 'store_id' => 42,
        ])->assertRedirect();

        $setting = CourierSetting::query()->where('courier', 'pathao')->firstOrFail();
        $this->assertNull($setting->auxiliary_secret);
        $this->assertSame('new-client-id', $setting->api_key);
        $this->assertFalse($setting->configured());
        $this->actingAs($admin)->get(route('admin.settings.courier.pathao'))->assertOk()
            ->assertDontSee('new-client-id')
            ->assertSee($setting->maskedPreview('api_key'));
    }

    public function test_enabling_requires_all_credentials_and_a_store_id(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.courier.pathao.update'), [
            'enabled' => 1, 'merchant_id' => 'merchant@example.com', 'api_key' => 'client-id-1', 'secret_key' => 'client-secret-1',
        ])->assertSessionHasErrors('enabled');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'pathao', 'enabled' => false]);
    }

    public function test_credential_change_invalidates_the_cached_token(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $setting = CourierSetting::query()->where('courier', 'pathao')->firstOrFail();
        $setting->update(['token_cache' => ['access_token' => 'stale-token', 'expires_at' => now()->addHour()->toIso8601String()]]);
        $this->actingAs($admin)->put(route('admin.settings.courier.pathao.update'), [
            'enabled' => 1, 'secret_key' => 'rotated-secret', 'store_id' => 42,
        ])->assertRedirect();
        $this->assertNull($setting->refresh()->token_cache);
    }

    public function test_connection_test_authenticates_then_fetches_cities_and_caches_the_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response($this->fakeToken()),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/city-list' => Http::response(['data' => [['city_id' => 1, 'city_name' => 'Dhaka']]]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.pathao.test'))->assertRedirect()->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/issue-token') && $request['client_id'] === 'client-id-1' && $request['client_secret'] === 'client-secret-1' && $request['username'] === 'merchant@example.com' && $request['password'] === 'account-password' && $request['grant_type'] === 'password');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/city-list') && $request->hasHeader('Authorization', 'Bearer token-abc'));
        $this->assertDatabaseHas('courier_settings', ['courier' => 'pathao', 'last_connection_status' => 'success']);
        $setting = CourierSetting::query()->where('courier', 'pathao')->firstOrFail();
        $this->assertSame('token-abc', $setting->token_cache['access_token']);

        // A second call within the token's lifetime must reuse the cached token rather than logging in again.
        $this->actingAs($admin)->post(route('admin.settings.courier.pathao.test'))->assertRedirect();
        Http::assertSentCount(3);
    }

    public function test_connection_test_marks_failed_on_unauthorized_response(): void
    {
        Http::preventStrayRequests();
        Http::fake(['courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response(['message' => 'Invalid credentials'], 401)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.pathao.test'))->assertSessionHasErrors('connection');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'pathao', 'last_connection_status' => 'failed']);
    }

    public function test_booking_sends_the_selected_location_and_blocks_duplicate_submission(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response($this->fakeToken()),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/orders' => Http::response(['data' => ['consignment_id' => 'PTH-1', 'order_status' => 'Pending']]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PT-1', 'customer_name' => 'Customer', 'customer_phone' => '+8801712345678', 'customer_address' => 'House 1', 'customer_district' => 'Dhaka', 'subtotal' => 1000, 'shipping_charge' => 60, 'total' => 1060, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $product = Product::factory()->create();
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Test Product', 'product_sku' => 'SKU-1', 'quantity' => 2, 'unit_price' => 500, 'subtotal' => 1000]);
        Payment::create(['order_id' => $order->id, 'provider' => 'sslcommerz', 'transaction_id' => 'TX-1', 'amount' => 60, 'status' => 'paid']);

        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), [
            'recipient_city' => 1, 'recipient_zone' => 2, 'recipient_area' => 3,
            'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1.5, 'note' => 'Call first',
        ])->assertRedirect();

        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-PT-1', 'courier' => 'pathao', 'booking_state' => 'booked', 'cod_amount' => 1000, 'consignment_id' => 'PTH-1']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/aladdin/api/v1/orders') && $request['store_id'] === 42 && $request['recipient_city'] === 1 && $request['recipient_zone'] === 2 && $request['recipient_area'] === 3 && (float) $request['amount_to_collect'] === 1000.0 && $request['item_quantity'] === 2 && $request['special_instruction'] === 'Call first');

        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), ['recipient_city' => 1, 'recipient_zone' => 2, 'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1.5])->assertSessionHasErrors('shipment');
        Http::assertSentCount(2);
    }

    public function test_booking_is_blocked_when_order_already_has_an_active_steadfast_shipment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PT-2', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        Shipment::create(['order_id' => $order->id, 'courier' => 'steadfast', 'config_revision' => 1, 'invoice' => $order->order_number, 'booking_state' => 'booked']);
        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), ['recipient_city' => 1, 'recipient_zone' => 2, 'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1])->assertSessionHasErrors('shipment');
        $this->assertDatabaseCount('shipments', 1);
    }

    public function test_timeout_marks_unknown_and_does_not_retry_create_order(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response($this->fakeToken()),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/orders' => Http::failedConnection(),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PT-3', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), ['recipient_city' => 1, 'recipient_zone' => 2, 'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-PT-3', 'booking_state' => 'outcome_unknown']);
        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), ['recipient_city' => 1, 'recipient_zone' => 2, 'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1])->assertSessionHasErrors('shipment');
        Http::assertSentCount(2);
    }

    public function test_disabled_courier_returns_to_order_with_a_validation_error(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $order = Order::create(['order_number' => 'BC-PT-DISABLED', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $this->actingAs($admin)->post(route('admin.orders.pathao.book', $order), ['recipient_city' => 1, 'recipient_zone' => 2, 'delivery_type' => 48, 'item_type' => 2, 'item_weight' => 1])->assertRedirect()->assertSessionHasErrors('pathao');
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_tracking_maps_documented_and_unknown_statuses(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response($this->fakeToken()),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/orders/*' => Http::sequence()
                ->push(['data' => ['order_status' => 'Delivered']])
                ->push(['data' => ['order_status' => 'Some_Future_Status']]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PT-4', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $shipment = Shipment::create(['order_id' => $order->id, 'courier' => 'pathao', 'config_revision' => 1, 'invoice' => $order->order_number, 'consignment_id' => 'PTH-9', 'booking_state' => 'booked']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'local_status' => 'delivered']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_status' => 'Some_Future_Status', 'local_status' => 'unknown']);
    }

    public function test_location_lookup_endpoints_reuse_the_cached_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'courier-api-sandbox.pathao.com/aladdin/api/v1/issue-token' => Http::response($this->fakeToken()),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/city-list' => Http::response(['data' => [['city_id' => 1, 'city_name' => 'Dhaka']]]),
            'courier-api-sandbox.pathao.com/aladdin/api/v1/cities/1/zone-list' => Http::response(['data' => [['zone_id' => 10, 'zone_name' => 'Gulshan']]]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);

        $this->actingAs($admin)->get(route('admin.pathao.cities'))->assertOk()->assertJson(['data' => [['id' => 1, 'name' => 'Dhaka']]]);
        $this->actingAs($admin)->get(route('admin.pathao.zones', ['city' => 1]))->assertOk()->assertJson(['data' => [['id' => 10, 'name' => 'Gulshan']]]);

        // One login, then one call per lookup — the second lookup must not log in again.
        Http::assertSentCount(3);
    }
}
