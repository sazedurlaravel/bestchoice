@extends('admin.layouts.app')

@section('title', 'Sworborno Voice — Settings')

@section('content')
<div class="page-header">
    <h1>Sworborno Voice</h1>
    <a class="btn secondary" href="{{ route('admin.settings') }}">← Settings</a>
</div>

@if (session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if (session('error'))
    <div class="alert alert-error">{{ session('error') }}</div>
@endif

<section class="panel" style="max-width:680px">
    <h2>API Credentials</h2>
    <p class="muted">Keys are stored encrypted and never displayed in plain text. Register the webhook URL below in your Sworborno account.</p>

    <form method="POST" action="{{ route('admin.settings.voice.update') }}" class="formgrid">
        @csrf @method('PUT')

        <label>
            API Key
            @if ($hasKey)
                <div class="credential-row">
                    <span class="credential-masked">••••••••••••••••</span>
                    <label class="credential-action"><input type="checkbox" name="clear_api_key" value="1"> Delete</label>
                    <label class="credential-action"><input class="js-replace-toggle" data-target="api_key" type="checkbox" name="replace_api_key" value="1"> Replace</label>
                </div>
            @endif
            <input class="form-input{{ $hasKey ? ' js-replace-hidden' : '' }}" id="field-api_key" type="text"
                   name="api_key" placeholder="vk_live_xxxxxxxxxxxxxxxxxxxx"
                   autocomplete="off"{{ $hasKey ? ' disabled' : '' }}>
        </label>

        <label>
            Webhook Secret
            @if ($hasSecret)
                <div class="credential-row">
                    <span class="credential-masked">••••••••••••••••</span>
                    <label class="credential-action"><input type="checkbox" name="clear_webhook_secret" value="1"> Delete</label>
                    <label class="credential-action"><input class="js-replace-toggle" data-target="webhook_secret" type="checkbox" name="replace_webhook_secret" value="1"> Replace</label>
                </div>
            @endif
            <input class="form-input{{ $hasSecret ? ' js-replace-hidden' : '' }}" id="field-webhook_secret" type="text"
                   name="webhook_secret" placeholder="Signing secret from your Sworborno account"
                   autocomplete="off"{{ $hasSecret ? ' disabled' : '' }}>
        </label>

        <div class="full" style="margin-top:4px">
            <p class="muted">
                <strong>Webhook URL for Sworborno:</strong><br>
                <code>{{ route('webhook.sworborno') }}</code>
            </p>
        </div>

        <div class="full">
            <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
        </div>
    </form>
</section>

<section class="panel" style="max-width:680px;margin-top:18px">
    <h2>Connection Test</h2>
    <p class="muted">Fetches your account balance to confirm credentials are working.</p>

    <form method="POST" action="{{ route('admin.settings.voice.test') }}">
        @csrf
        <button class="btn secondary" type="submit">Test Connection</button>
    </form>

    @php $connectionStatus = session('connectionStatus'); @endphp
    @if ($connectionStatus)
        <p style="margin-top:12px">
            @if ($connectionStatus['ok'])
                <span style="color:var(--green)">✓ Connected.</span>
                Available: {{ $connectionStatus['balance_minutes'] ?? '—' }}
            @else
                <span style="color:var(--red)">✗ {{ $connectionStatus['message'] }}</span>
            @endif
        </p>
    @endif
</section>
@endsection

@push('scripts')
<script>
document.querySelectorAll('.js-replace-toggle').forEach(function (cb) {
    cb.addEventListener('change', function () {
        var input = document.getElementById('field-' + cb.dataset.target);
        if (input) {
            input.disabled = !cb.checked;
            input.classList.toggle('js-replace-hidden', !cb.checked);
        }
    });
});
</script>
@endpush
