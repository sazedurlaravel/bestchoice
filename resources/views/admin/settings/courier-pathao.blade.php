@extends('layouts.admin')
@section('title', 'Pathao Courier')
@section('content')
<div class="pagehead"><div><h1>Pathao Courier</h1><div class="sub"><a href="{{ route('admin.settings') }}">← Settings</a></div></div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="panel" style="max-width:680px"><div class="panelhead"><h2>Account configuration</h2><span class="status">{{ $setting->configured() ? 'Configured' : 'Not configured' }}</span></div>
<p class="muted">Find your Client ID, Client Secret, username, and password under your Pathao merchant dashboard's API credentials section. The Store ID comes from a pickup store you've already created there.</p>
<form method="POST" action="{{ route('admin.settings.courier.pathao.update') }}" class="formgrid">@csrf @method('PUT')
    <label class="full"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($setting->enabled)> Enable Pathao for new bookings</label>
    @include('admin.settings.partials.credential-field', ['name' => 'api_key', 'label' => 'Client ID', 'masked' => $setting->maskedPreview('api_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'secret_key', 'label' => 'Client secret', 'masked' => $setting->maskedPreview('secret_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'merchant_id', 'label' => 'Username (email)', 'masked' => $setting->maskedPreview('merchant_id')])
    @include('admin.settings.partials.credential-field', ['name' => 'auxiliary_secret', 'label' => 'Password', 'masked' => $setting->maskedPreview('auxiliary_secret')])
    <label>Store ID<input class="form-input" type="number" min="1" name="store_id" value="{{ old('store_id', $setting->meta['store_id'] ?? '') }}"></label>
    <label class="full"><input type="hidden" name="sandbox" value="0"><input type="checkbox" name="sandbox" value="1" @checked($setting->meta['sandbox'] ?? true)> Use Pathao's sandbox environment (uncheck once you're ready to go live)</label>
    <div class="full"><button class="btn" type="submit">Save courier settings</button></div>
</form>
</section>
@include('admin.settings.partials.credential-field-script')
<section class="panel" style="max-width:680px;margin-top:18px"><h2>Connection test</h2><p class="muted">Signs in and fetches Pathao's city list — a read-only check that confirms the credentials and endpoint are reachable. No shipment is created.</p><p>Last result: <b>{{ $setting->last_connection_status ? ucfirst($setting->last_connection_status) : 'Not tested' }}</b>@if($setting->last_connection_tested_at) · {{ $setting->last_connection_tested_at->format('d M Y, h:i A') }}@endif</p>@if($setting->last_connection_message)<p>{{ $setting->last_connection_message }}</p>@endif<form method="POST" action="{{ route('admin.settings.courier.pathao.test') }}">@csrf<button class="btn secondary" type="submit" @disabled(! $setting->configured())>Test saved connection</button></form></section>
@endsection
