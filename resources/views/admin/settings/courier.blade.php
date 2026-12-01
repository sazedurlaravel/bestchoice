@extends('layouts.admin')
@section('title', 'Steadfast Courier')
@section('content')
<div class="pagehead"><div><h1>Steadfast Courier</h1><div class="sub"><a href="{{ route('admin.settings') }}">← Settings</a></div></div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="panel" style="max-width:680px"><div class="panelhead"><h2>Account configuration</h2><span class="status">{{ $setting->configured() ? 'Configured' : 'Not configured' }}</span></div><form method="POST" action="{{ route('admin.settings.courier.steadfast.update') }}" class="formgrid">@csrf @method('PUT')
    <label class="full"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($setting->enabled)> Enable Steadfast for new bookings</label>
    @include('admin.settings.partials.credential-field', ['name' => 'api_key', 'label' => 'API key', 'masked' => $setting->maskedPreview('api_key')])
    @include('admin.settings.partials.credential-field', ['name' => 'secret_key', 'label' => 'Secret key', 'masked' => $setting->maskedPreview('secret_key')])
    <div class="full"><button class="btn" type="submit">Save courier settings</button></div>
</form></section>
@include('admin.settings.partials.credential-field-script')
<section class="panel" style="max-width:680px;margin-top:18px"><h2>Connection test</h2><p class="muted">Uses Steadfast's read-only balance endpoint. No shipment is created.</p><p>Last result: <b>{{ $setting->last_connection_status ? ucfirst($setting->last_connection_status) : 'Not tested' }}</b>@if($setting->last_connection_tested_at) · {{ $setting->last_connection_tested_at->format('d M Y, h:i A') }}@endif</p>@if($setting->last_connection_message)<p>{{ $setting->last_connection_message }}</p>@endif<form method="POST" action="{{ route('admin.settings.courier.steadfast.test') }}">@csrf<button class="btn secondary" type="submit" @disabled(! $setting->configured())>Test saved connection</button></form></section>
@endsection
