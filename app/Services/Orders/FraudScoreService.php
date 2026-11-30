<?php

namespace App\Services\Orders;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * Computes a fraud risk score (0–100) for an order.
 *
 * When a FraudBD API key is configured, the score is primarily driven by
 * real courier delivery history (cancel rate across Steadfast, Pathao, etc.).
 * Local rule-based signals are added on top as secondary factors.
 *
 * FraudBD-driven scoring:
 *  - Cancel rate ≥ 60%  → +50
 *  - Cancel rate ≥ 40%  → +35
 *  - Cancel rate ≥ 20%  → +20
 *  - No history at all  → +15 (new/unknown customer)
 *  - COD payment        → +10
 *  - High value ≥ 2000৳ → +5
 *  - Bad address        → +5
 *
 * Rules-only scoring (no API key):
 *  +30  COD
 *  +25  Cancelled order in local history
 *  +20  No prior delivered order
 *  +10  High value ≥ 2000৳
 *  +10  Multiple orders today
 *  +5   Incomplete address
 */
class FraudScoreService
{
    public function __construct(private readonly FraudBdService $fraudBd, private readonly SteadfastFraudService $steadfastFraud) {}

    /**
     * Scores a single order.
     *
     * @param  Collection<int,Order>|null  $historyByPhone
     * @param  array<string,mixed>|null    $fraudBdData     Pre-fetched FraudBD result for this phone
     */
    public function score(Order $order, ?Collection $historyByPhone = null, ?array $fraudBdData = null): int
    {
        if ($this->fraudBd->isConfigured()) {
            if ($fraudBdData === null) {
                $fraudBdData = $this->fraudBd->check($order->customer_phone);
            }

            return $this->scoreWithFraudBd($order, $fraudBdData);
        }

        if ($this->steadfastFraud->isConfigured()) {
            $data = $this->steadfastFraud->check($order->customer_phone);

            return $this->scoreWithCourierHistory($order, $data);
        }

        return $this->scoreRulesOnly($order, $historyByPhone);
    }

    /**
     * Scores a whole collection of orders efficiently.
     *
     * @param  Collection<int,Order>  $orders
     * @return array<int,int> Map of order id → score
     */
    public function scoreMany(Collection $orders): array
    {
        if ($this->fraudBd->isConfigured()) {
            return $this->scoreManyWithFraudBd($orders);
        }

        if ($this->steadfastFraud->isConfigured()) {
            return $this->scoreManyWithSteadfastFraud($orders);
        }

        return $this->scoreManyRulesOnly($orders);
    }

    // -------------------------------------------------------------------------
    // FraudBD-driven scoring
    // -------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>|null  $data
     */
    private function scoreWithFraudBd(Order $order, ?array $data): int
    {
        return $this->scoreWithCourierHistory($order, $data);
    }

    /**
     * @param  Collection<int,Order>  $orders
     * @return array<int,int>
     */
    private function scoreManyWithFraudBd(Collection $orders): array
    {
        $phones = $orders->pluck('customer_phone')->unique()->filter()->values()->all();
        $fraudBdResults = $this->fraudBd->checkMany($phones);

        $scores = [];
        foreach ($orders as $order) {
            $phone = preg_replace('/\D/', '', (string) $order->customer_phone);
            if (str_starts_with($phone, '880') && strlen($phone) === 13) {
                $phone = '0'.substr($phone, 3);
            }
            $data = $fraudBdResults[$phone] ?? null;
            $scores[$order->id] = $this->scoreWithFraudBd($order, $data);
        }

        return $scores;
    }

    // -------------------------------------------------------------------------
    // Steadfast fraud_check scoring (free — uses existing merchant credentials)
    // -------------------------------------------------------------------------

    /**
     * @param  Collection<int,Order>  $orders
     * @return array<int,int>
     */
    private function scoreManyWithSteadfastFraud(Collection $orders): array
    {
        $phones = $orders->pluck('customer_phone')->unique()->filter()->values()->all();
        $fraudResults = $this->steadfastFraud->checkMany($phones);

        $scores = [];
        foreach ($orders as $order) {
            $phone = preg_replace('/\D/', '', (string) $order->customer_phone);
            if (str_starts_with($phone, '880') && strlen($phone) === 13) {
                $phone = '0'.substr($phone, 3);
            }
            $data = $fraudResults[$phone] ?? null;
            $scores[$order->id] = $this->scoreWithCourierHistory($order, $data);
        }

        return $scores;
    }

    /**
     * Generic courier-history scoring used for both FraudBD and Steadfast results.
     *
     * @param  array<string,mixed>|null  $data
     */
    private function scoreWithCourierHistory(Order $order, ?array $data): int
    {
        $score = 0;

        if ($data === null || ! ($data['available'] ?? false)) {
            $score += 15; // unknown history is a mild risk signal
        } elseif ($data['total'] === 0) {
            $score += 15; // brand-new customer
        } else {
            $cancelRate = (float) $data['cancelRate'];

            if ($cancelRate >= 60) {
                $score += 50;
            } elseif ($cancelRate >= 40) {
                $score += 35;
            } elseif ($cancelRate >= 20) {
                $score += 20;
            }
        }

        if ($order->payment_method === 'cash_on_delivery') {
            $score += 10;
        }

        if ((float) $order->total >= 2000) {
            $score += 5;
        }

        if (empty($order->customer_district) || mb_strlen((string) $order->customer_address) < 15) {
            $score += 5;
        }

        return min($score, 100);
    }

    // -------------------------------------------------------------------------
    // Rules-only scoring (fallback when no API key)
    // -------------------------------------------------------------------------

    /**
     * @param  Collection<int,Order>|null  $historyByPhone
     */
    private function scoreRulesOnly(Order $order, ?Collection $historyByPhone = null): int
    {
        if ($historyByPhone === null) {
            $historyByPhone = Order::query()
                ->where('customer_phone', $order->customer_phone)
                ->where('id', '!=', $order->id)
                ->get();
        }

        $score = 0;

        if ($order->payment_method === 'cash_on_delivery') {
            $score += 30;
        }

        $hasCancelled = $historyByPhone->contains(fn (Order $o) => $o->status === 'cancelled');
        if ($hasCancelled) {
            $score += 25;
        }

        $hasDelivered = $historyByPhone->contains(fn (Order $o) => $o->status === 'delivered');
        if (! $hasDelivered) {
            $score += 20;
        }

        if ((float) $order->total >= 2000) {
            $score += 10;
        }

        $todayCount = $historyByPhone->filter(
            fn (Order $o) => $o->created_at->isSameDay($order->created_at)
        )->count();
        if ($todayCount >= 1) {
            $score += 10;
        }

        if (empty($order->customer_district) || mb_strlen((string) $order->customer_address) < 15) {
            $score += 5;
        }

        return min($score, 100);
    }

    /**
     * @param  Collection<int,Order>  $orders
     * @return array<int,int>
     */
    private function scoreManyRulesOnly(Collection $orders): array
    {
        $phones = $orders->pluck('customer_phone')->unique()->values()->all();

        $orderIds = $orders->pluck('id')->all();
        $history = Order::query()
            ->whereIn('customer_phone', $phones)
            ->whereNotIn('id', $orderIds)
            ->get()
            ->groupBy('customer_phone');

        $scores = [];
        foreach ($orders as $order) {
            $phoneHistory = $history->get($order->customer_phone, collect());
            $scores[$order->id] = $this->scoreRulesOnly($order, $phoneHistory);
        }

        return $scores;
    }
}
