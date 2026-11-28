<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StoreSetting;
use App\Services\Voice\SworbornoService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class VoiceSettingsController extends Controller
{
    private function getSetting(string $key): ?string
    {
        return StoreSetting::query()->where('key', $key)->value('value');
    }

    private function setSetting(string $key, ?string $value): void
    {
        StoreSetting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public function edit(): View
    {
        return view('admin.settings.voice', [
            'hasKey'    => filled($this->getSetting('sworborno_api_key')),
            'hasSecret' => filled($this->getSetting('sworborno_webhook_secret')),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'api_key'                => ['nullable', 'string', 'max:500'],
            'webhook_secret'         => ['nullable', 'string', 'max:500'],
            'clear_api_key'          => ['nullable', 'boolean'],
            'clear_webhook_secret'   => ['nullable', 'boolean'],
            'replace_api_key'        => ['nullable', 'boolean'],
            'replace_webhook_secret' => ['nullable', 'boolean'],
        ]);

        if ($data['clear_api_key'] ?? false) {
            $this->setSetting('sworborno_api_key', null);
        } elseif (filled($data['api_key'] ?? null)) {
            $this->setSetting('sworborno_api_key', Crypt::encryptString($data['api_key']));
        }

        if ($data['clear_webhook_secret'] ?? false) {
            $this->setSetting('sworborno_webhook_secret', null);
        } elseif (filled($data['webhook_secret'] ?? null)) {
            $this->setSetting('sworborno_webhook_secret', Crypt::encryptString($data['webhook_secret']));
        }

        return back()->with('success', 'Sworborno settings saved.');
    }

    public function test(SworbornoService $sworborno): RedirectResponse
    {
        try {
            $balance = $sworborno->balance();
            $status = ['ok' => true, 'balance_minutes' => $balance['balance_minutes'] ?? null];
            $message = 'Connected. Available: '.($balance['balance_minutes'] ?? '—');
        } catch (\Throwable $e) {
            $status = ['ok' => false, 'message' => $e->getMessage()];
            $message = 'Connection failed: '.$e->getMessage();
        }

        return back()
            ->with('connectionStatus', $status)
            ->with($status['ok'] ? 'success' : 'error', $message);
    }
}
