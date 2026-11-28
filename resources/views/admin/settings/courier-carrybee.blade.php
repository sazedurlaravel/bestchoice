@extends('layouts.admin')
@section('title', 'Carrybee Courier')
@section('content')
<div class="pagehead"><div><h1>Carrybee Courier</h1><div class="sub"><a href="{{ route('admin.settings') }}">← Settings</a></div></div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="panel" style="max-width:680px"><div class="panelhead"><h2>Account configuration</h2><span class="status">{{ $setting->configured() ? 'Configured' : 'Not configured' }}</span></div>
<p class="muted">Find your Client ID, Client Secret, and Client Context in your Carrybee merchant dashboard under API credentials. The Store ID comes from a pickup store you have already created there.</p>
<form method="POST" action="{{ route('admin.settings.courier.carrybee.update') }}" class="formgrid">@csrf @method('PUT')
    <label class="full"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($setting->enabled)> Enable Carrybee for new bookings</label>
    @include('admin.settings.partials.credential-field', ['name' => 'api_key', 'label' => 'Client ID', 'masked' => $setting->maskedPreview('api_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'secret_key', 'label' => 'Client Secret', 'masked' => $setting->maskedPreview('secret_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'merchant_id', 'label' => 'Client Context', 'masked' => $setting->maskedPreview('merchant_id')])
    <label>Store ID<input class="form-input" type="number" min="1" name="store_id" value="{{ old('store_id', $setting->meta['store_id'] ?? '') }}"></label>
    <label class="full"><input type="hidden" name="sandbox" value="0"><input type="checkbox" name="sandbox" value="1" @checked($setting->meta['sandbox'] ?? true)> Use Carrybee's sandbox environment (uncheck once you're ready to go live)</label>
    <div class="full"><button class="btn" type="submit">Save courier settings</button></div>
</form>
</section>
@include('admin.settings.partials.credential-field-script')
<section class="panel" style="max-width:680px;margin-top:18px"><h2>Connection test</h2><p class="muted">Fetches your Carrybee store list — a read-only check that confirms the credentials and endpoint are reachable. No shipment is created.</p><p>Last result: <b>{{ $setting->last_connection_status ? ucfirst($setting->last_connection_status) : 'Not tested' }}</b>@if($setting->last_connection_tested_at) · {{ $setting->last_connection_tested_at->format('d M Y, h:i A') }}@endif</p>@if($setting->last_connection_message)<p>{{ $setting->last_connection_message }}</p>@endif<form method="POST" action="{{ route('admin.settings.courier.carrybee.test') }}">@csrf<button class="btn secondary" type="submit" @disabled(! $setting->configured())>Test saved connection</button></form></section>
@endsection
