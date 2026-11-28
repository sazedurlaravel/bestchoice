@extends('layouts.admin')
@section('title', 'Sworborno Voice — Settings')
@section('content')
<div class="pagehead"><div><h1>Sworborno Voice Confirmation</h1><div class="sub"><a href="{{ route('admin.settings') }}">← Settings</a></div></div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<section class="panel" style="max-width:680px"><div class="panelhead"><h2>API Credentials</h2><span class="status">{{ $hasKey && $hasSecret ? 'Configured' : 'Not configured' }}</span></div>
<form method="POST" action="{{ route('admin.settings.voice.update') }}" class="formgrid">@csrf @method('PUT')
    @include('admin.settings.partials.credential-field', ['name' => 'api_key', 'label' => 'API Key', 'masked' => $hasKey ? '••••••••' : null])
    @include('admin.settings.partials.credential-field', ['name' => 'webhook_secret', 'label' => 'Webhook Secret', 'masked' => $hasSecret ? '••••••••' : null])
    <div class="full">
        <label>Webhook URL <span class="muted">(copy this into your Sworborno dashboard)</span></label>
        <input class="form-input" type="text" value="{{ route('webhook.sworborno') }}" readonly onclick="this.select()">
    </div>
    <div class="full"><button class="btn" type="submit">Save voice settings</button></div>
</form></section>
@include('admin.settings.partials.credential-field-script')
<section class="panel" style="max-width:680px;margin-top:18px"><h2>Connection test</h2><p class="muted">Calls the Sworborno balance endpoint to verify credentials. No call is placed.</p>
@if(session('test_result'))<div class="alert {{ session('test_ok') ? 'alert-success' : 'alert-error' }}">{{ session('test_result') }}</div>@endif
<form method="POST" action="{{ route('admin.settings.voice.test') }}">@csrf<button class="btn secondary" type="submit" @disabled(! ($hasKey && $hasSecret))>Test saved connection</button></form></section>
@endsection
