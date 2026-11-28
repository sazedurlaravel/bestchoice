<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RequestConfirmationCall;
use App\Models\Order;
use App\Services\Voice\SworbornoService;
use Illuminate\Http\RedirectResponse;

class VoiceController extends Controller
{
    public function requestCall(Order $order): RedirectResponse
    {
        $blockedStatuses = ['queued', 'calling'];

        if (in_array($order->voice_status, $blockedStatuses, true)) {
            return back()->with('error', 'এই অর্ডারের জন্য ইতিমধ্যে একটি কল চলছে।');
        }

        RequestConfirmationCall::dispatch($order);

        $order->update(['voice_status' => 'queued']);

        return back()->with('success', 'কনফার্মেশন কলের অনুরোধ পাঠানো হয়েছে।');
    }

    public function cancelCall(Order $order, SworbornoService $sworborno): RedirectResponse
    {
        if (! $order->voice_external_id) {
            return back()->with('error', 'বাতিল করার মতো কোনো সক্রিয় কল নেই।');
        }

        $sworborno->cancelCall($order->voice_external_id);

        $order->update(['voice_status' => 'cancelled']);

        return back()->with('success', 'কল বাতিল করা হয়েছে।');
    }
}
