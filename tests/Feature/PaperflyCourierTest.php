<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CourierSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperflyCourierTest extends TestCase
{
    use RefreshDatabase;

    private function enable($admin): void
    {
        $this->actingAs($admin)->put(route('admin.settings.courier.paperfly.update'), [
            'enabled' => 1, 'merchant_id' => 'merchant-1', 'api_key' => 'api-secret', 'secret_key' => 'password-secret',
            'merchant_thana' => 'Gulshan', 'merchant_district' => 'Dhaka',
        ]);
    }

    public function test_credentials_are_encrypted_preserved_and_never_rendered(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.courier.paperfly.update'), ['enabled' => 1, 'merchant_id' => 'merchant-1', 'api_key' => 'api-secret', 'secret_key' => 'password-secret'])->assertRedirect();
        $setting = CourierSetting::query()->where('courier', 'paperfly')->firstOrFail();
        $this->assertSame('api-secret', $setting->api_key);
        $this->assertSame('merchant-1', $setting->merchant_id);
        $this->assertNotSame('api-secret', $setting->getRawOriginal('api_key'));
        $this->assertNotSame('merchant-1', $setting->getRawOriginal('merchant_id'));
        $this->actingAs($admin)->put(route('admin.settings.courier.paperfly.update'), ['enabled' => 1])->assertRedirect();
        $this->assertSame('api-secret', $setting->refresh()->api_key);
        $this->assertSame('merchant-1', $setting->merchant_id);
        $log = AuditLog::query()->where('action', 'admin.settings.courier.paperfly.update')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('api_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('secret_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('merchant_id', $log->metadata ?? []);
        $setting->refresh();
        $this->actingAs($admin)->get(route('admin.settings.courier.paperfly'))->assertOk()
            ->assertDontSee('api-secret')->assertDontSee('password-secret')->assertDontSee('merchant-1')
            ->assertSee($setting->maskedPreview('api_key'))->assertSee($setting->maskedPreview('secret_key'))->assertSee($setting->maskedPreview('merchant_id'));
    }

    public function test_delete_clears_a_saved_credential_and_replace_updates_another(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);

        // Mirrors what the settings page's "Delete" button does to the merchant ID field (sets
        // the hidden clear_merchant_id flag) and what "Replace" does to the API key field
        // (submits a new value in its place), both saved together.
        $this->actingAs($admin)->put(route('admin.settings.courier.paperfly.update'), [
            'enabled' => 0, 'clear_merchant_id' => 1, 'api_key' => 'new-api-secret',
        ])->assertRedirect();

        $setting = CourierSetting::query()->where('courier', 'paperfly')->firstOrFail();
        $this->assertNull($setting->merchant_id);
        $this->assertSame('new-api-secret', $setting->api_key);
        $this->assertFalse($setting->configured());
        $this->actingAs($admin)->get(route('admin.settings.courier.paperfly'))->assertOk()
            ->assertDontSee('new-api-secret')
            ->assertSee($setting->maskedPreview('api_key'));
    }

    public function test_enabling_requires_all_three_credentials(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.courier.paperfly.update'), ['enabled' => 1, 'api_key' => 'api-secret', 'secret_key' => 'password-secret'])
            ->assertSessionHasErrors('enabled');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'paperfly', 'enabled' => false]);
    }

    public function test_connection_test_hits_tracking_endpoint_with_credentials(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['status' => 'success', 'order_status' => 'not_found'])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.paperfly.test'))->assertRedirect()->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/order/track') && $request['api_key'] === 'api-secret' && $request['password'] === 'password-secret' && $request['merchant_id'] === 'merchant-1');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'paperfly', 'last_connection_status' => 'success']);
    }

    public function test_connection_test_marks_failed_on_unauthorized_response(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['message' => 'Invalid API key'], 401)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $this->actingAs($admin)->post(route('admin.settings.courier.paperfly.test'))->assertSessionHasErrors('connection');
        $this->assertDatabaseHas('courier_settings', ['courier' => 'paperfly', 'last_connection_status' => 'failed']);
    }

    public function test_booking_calculates_cod_and_blocks_duplicate_submission(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['status' => 'success', 'tracking_code' => 'PF-TRK-1', 'order_status' => 'pending'])]);
        $admin = User::factory()->create(['role' => 'admin']);
        StoreSetting::query()->updateOrCreate(['key' => 'store_name'], ['value' => 'Best Choice Shop']);
        StoreSetting::query()->updateOrCreate(['key' => 'store_address'], ['value' => 'House 1, Road 2']);
        StoreSetting::query()->updateOrCreate(['key' => 'phone'], ['value' => '01711111111']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PF-1', 'customer_name' => 'Customer', 'customer_phone' => '+8801712345678', 'customer_address' => 'House 1', 'customer_district' => 'Dhaka', 'subtotal' => 1000, 'shipping_charge' => 60, 'total' => 1060, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $product = Product::factory()->create();
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Test Product', 'product_sku' => 'SKU-1', 'quantity' => 2, 'unit_price' => 500, 'subtotal' => 1000]);
        Payment::create(['order_id' => $order->id, 'provider' => 'sslcommerz', 'transaction_id' => 'TX-1', 'amount' => 60, 'status' => 'paid']);
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur', 'note' => 'Call first'])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-PF-1', 'courier' => 'paperfly', 'booking_state' => 'booked', 'cod_amount' => 1000, 'tracking_code' => 'PF-TRK-1']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/order/create') && (float) $request['packagePrice'] === 1000.0 && $request['CustomerPhone'] === '01712345678' && $request['CustomerThana'] === 'Mirpur' && $request['MerchantThana'] === 'Gulshan');
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur'])->assertSessionHasErrors('shipment');
        Http::assertSentCount(1);
    }

    public function test_booking_is_blocked_when_order_already_has_an_active_steadfast_shipment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PF-2', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        Shipment::create(['order_id' => $order->id, 'courier' => 'steadfast', 'config_revision' => 1, 'invoice' => $order->order_number, 'booking_state' => 'booked']);
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur'])->assertSessionHasErrors('shipment');
        $this->assertDatabaseCount('shipments', 1);
    }

    public function test_timeout_marks_unknown_and_does_not_retry_create_order(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.paperfly.com.bd/*' => Http::failedConnection()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PF-3', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur'])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['invoice' => 'BC-PF-3', 'booking_state' => 'outcome_unknown']);
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur'])->assertSessionHasErrors('shipment');
        Http::assertSentCount(1);
    }

    public function test_disabled_courier_returns_to_order_with_a_validation_error(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $order = Order::create(['order_number' => 'BC-PF-DISABLED', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $this->actingAs($admin)->post(route('admin.orders.paperfly.book', $order), ['thana' => 'Mirpur'])->assertRedirect()->assertSessionHasErrors('paperfly');
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_tracking_maps_documented_and_unknown_statuses(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.paperfly.com.bd/*' => Http::sequence()->push(['status' => 'success', 'order_status' => 'delivered'])->push(['status' => 'success', 'order_status' => 'future_status'])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enable($admin);
        $order = Order::create(['order_number' => 'BC-PF-4', 'customer_name' => 'Customer', 'customer_phone' => '01712345678', 'customer_address' => 'House 1', 'total' => 500, 'status' => 'processing', 'payment_method' => 'cash_on_delivery']);
        $shipment = Shipment::create(['order_id' => $order->id, 'courier' => 'paperfly', 'config_revision' => 1, 'invoice' => $order->order_number, 'tracking_code' => 'PF-1', 'booking_state' => 'booked']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'local_status' => 'delivered']);
        $this->actingAs($admin)->post(route('admin.shipments.refresh', $shipment))->assertRedirect();
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_status' => 'future_status', 'local_status' => 'unknown']);
    }
}
