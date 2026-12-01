@extends('layouts.admin')
@section('title', 'Paperfly Courier')
@section('content')
<div class="pagehead"><div><h1>Paperfly Courier</h1><div class="sub"><a href="{{ route('admin.settings') }}">← Settings</a></div></div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="panel" style="max-width:680px"><div class="panelhead"><h2>Account configuration</h2><span class="status">{{ $setting->configured() ? 'Configured' : 'Not configured' }}</span></div>
<p class="muted">Paperfly does not publish public API credentials — your Merchant ID, API key, and password are issued by Paperfly's onboarding team when you register as a merchant.</p>
<form method="POST" action="{{ route('admin.settings.courier.paperfly.update') }}" class="formgrid">@csrf @method('PUT')
    <label class="full"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($setting->enabled)> Enable Paperfly for new bookings</label>
    @include('admin.settings.partials.credential-field', ['name' => 'merchant_id', 'label' => 'Merchant ID', 'masked' => $setting->maskedPreview('merchant_id')])
    @include('admin.settings.partials.credential-field', ['name' => 'api_key', 'label' => 'API key', 'masked' => $setting->maskedPreview('api_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'secret_key', 'label' => 'Password', 'masked' => $setting->maskedPreview('secret_key')])
    <label>Pickup Thana / Upazila<input class="form-input" name="merchant_thana" value="{{ old('merchant_thana', $setting->meta['merchant_thana'] ?? '') }}" maxlength="100"></label>
    <label>Pickup District<input class="form-input" name="merchant_district" value="{{ old('merchant_district', $setting->meta['merchant_district'] ?? '') }}" maxlength="100"></label>
    <label>Pickup phone (optional, defaults to store phone)<input class="form-input" name="merchant_phone" value="{{ old('merchant_phone', $setting->meta['merchant_phone'] ?? '') }}" maxlength="30"></label>
    <div class="full"><button class="btn" type="submit">Save courier settings</button></div>
</form>
</section>
@include('admin.settings.partials.credential-field-script')
<section class="panel" style="max-width:680px;margin-top:18px"><h2>Connection test</h2><p class="muted">Sends a tracking lookup for a non-existent order to confirm the credentials and endpoint are reachable. No shipment is created.</p><p>Last result: <b>{{ $setting->last_connection_status ? ucfirst($setting->last_connection_status) : 'Not tested' }}</b>@if($setting->last_connection_tested_at) · {{ $setting->last_connection_tested_at->format('d M Y, h:i A') }}@endif</p>@if($setting->last_connection_message)<p>{{ $setting->last_connection_message }}</p>@endif<form method="POST" action="{{ route('admin.settings.courier.paperfly.test') }}">@csrf<button class="btn secondary" type="submit" @disabled(! $setting->configured())>Test saved connection</button></form></section>
@endsection
