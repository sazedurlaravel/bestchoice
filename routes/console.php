<?php

use App\Models\Order;
use App\Services\Voice\SworbornoService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    $sworborno = app(SworbornoService::class);
    Order::query()
        ->whereIn('voice_status', ['queued', 'calling'])
        ->whereNotNull('voice_external_id')
        ->each(function (Order $order) use ($sworborno): void {
            try {
                $result = $sworborno->checkCall($order->voice_external_id);
                if ($result !== null) {
                    $sworborno->applyResult($order, $result);
                }
            } catch (\Throwable $e) {
                Log::warning('Sworborno reconciliation failed for order '.$order->id.': '.$e->getMessage());
            }
        });
})->hourly()->name('sworborno.reconcile');
