<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\WebhookReceipt;
use App\Services\Voice\SworbornoService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class SworbornoWebhookController extends Controller
{
    public function __invoke(Request $request, SworbornoService $sworborno): Response
    {
        $timestamp = $request->header('X-Webhook-Timestamp', '');
        $signature = $request->header('X-Signature', '');

        if (! $sworborno->verifySignature($timestamp, $request->getContent(), $signature)) {
            return response('Unauthorized', 401);
        }

        if (abs(time() - (int) $timestamp) > 300) {
            return response('Expired', 401);
        }

        $webhookId = $request->header('X-Webhook-Id', '');

        if (WebhookReceipt::where('webhook_id', $webhookId)->exists()) {
            return response()->noContent();
        }

        WebhookReceipt::create(['webhook_id' => $webhookId]);

        if ($request->input('event') === 'balance.low') {
            Log::warning('Sworborno voice balance low', $request->only(['balance_seconds', 'balance_minutes']));

            return response()->noContent();
        }

        $orderId = $request->input('order_id');
        $order = Order::find($orderId);

        if (! $order) {
            Log::error('Sworborno webhook: order not found', ['order_id' => $orderId]);

            return response()->noContent();
        }

        $sworborno->applyResult($order, $request->all());

        return response()->noContent();
    }
}
