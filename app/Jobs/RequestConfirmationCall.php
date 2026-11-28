<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Voice\SworbornoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RequestConfirmationCall implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public Order $order) {}

    public function handle(SworbornoService $sworborno): void
    {
        $attempt = $this->attempts();
        $externalId = $attempt <= 1
            ? (string) $this->order->id
            : $this->order->id.'-call'.$attempt;

        $sworborno->requestCall($this->order, $externalId);

        $this->order->update([
            'voice_status'      => 'queued',
            'voice_external_id' => $externalId,
        ]);
    }
}
