<?php

namespace App\Http;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plato;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MercadoPagoReconciliation
{
    private const OrdersUrl = 'https://api.mercadopago.com/v1/orders';

    public function enabled(): bool
    {
        return config('services.mercadopago.test_checkout_enabled') && filled(config('services.mercadopago.test_access_token'));
    }

    public function check(Order $order): int
    {
        $id = $order->mp_order_id;
        if ($id === null) {
            $start = $order->payment_attempt_started_at ?? $order->created_at;
            $end = $order->reserved_until->copy()->addDay();
            $result = $this->get(self::OrdersUrl, [
                'begin_date' => $start->copy()->subMinute()->utc()->toIso8601String(),
                'end_date' => min(now(), $end)->copy()->utc()->toIso8601String(),
                'external_reference' => (string) $order->id,
                'limit' => 2,
            ]);
            $matches = $result['data'] ?? null;
            if (! is_array($matches) || count($matches) !== 1) {
                return 503;
            }
            $id = $matches[0]['id'] ?? null;
            if (! is_string($id)) {
                return 422;
            }
        }

        return $this->reconcile($id, $order);
    }

    public function reconcile(?string $id, ?Order $expected = null): int
    {
        if ($id === null || ! preg_match('/\AORDTST[A-Z0-9]{1,64}\z/', $id)) {
            return 422;
        }

        $remote = $this->get(self::OrdersUrl.'/'.$id);
        if ($remote === null) {
            return 503;
        }
        $reference = $remote['external_reference'] ?? null;
        if (($remote['id'] ?? null) !== $id || ! is_string($reference) || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $reference)) {
            return 422;
        }
        $order = $expected ?? Order::query()->where('mp_order_id', $id)->first() ?? Order::find($reference);
        if ($order === null || $order->payment_attempt_key === null) {
            return 200;
        }
        if ((string) $order->id !== $reference
            || ($order->mp_order_id !== null && $order->mp_order_id !== $id)
            || ($remote['currency'] ?? null) !== $order->currency
            || ! $this->amountMatches($remote['total_amount'] ?? null, $order->total_cents)) {
            return 422;
        }

        $status = $remote['status'] ?? null;
        $detail = $remote['status_detail'] ?? null;
        if (! is_string($status) || ! is_string($detail)) {
            return 422;
        }
        $accredited = $status === 'processed' && $detail === 'accredited';
        if ($accredited && ! $this->amountMatches($remote['total_paid_amount'] ?? null, $order->total_cents)) {
            return 422;
        }
        $items = $accredited ? $order->items()->get() : collect();

        return DB::transaction(function () use ($order, $items, $id, $status, $detail, $accredited): int {
            $platos = $accredited
                ? Plato::query()->whereIn('id', $items->pluck('plato_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();
            $current = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($current->mp_order_id !== null && $current->mp_order_id !== $id) {
                return 422;
            }
            $current->mp_order_id = $id;

            if ($accredited && $current->mp_accredited_at === null) {
                $current->mp_accredited_at = now();
                if (in_array($current->status, [Order::Paid, Order::Refunded], true)) {
                    $current->payment_resolved_at ??= now();
                    $current->save();

                    return 200;
                }

                $canFulfill = $current->currentStatus() === Order::PendingPayment && $items->isNotEmpty()
                    && $items->every(fn (OrderItem $item): bool => $item->quantity > 0 && ($platos->get($item->plato_id)?->stock ?? 0) >= $item->quantity);
                if ($canFulfill) {
                    foreach ($items as $item) {
                        $platos->get($item->plato_id)->decrement('stock', $item->quantity);
                    }
                    $current->status = Order::Paid;
                    $current->payment_resolved_at = now();
                } else {
                    $current->status = Order::PaymentReview;
                    $current->payment_resolved_at = null;
                }
            } elseif ($status === 'refunded' && $detail === 'refunded' && $current->status !== Order::Paid) {
                $current->status = Order::Refunded;
                $current->payment_resolved_at ??= now();
            } elseif (! $accredited && $current->payment_resolved_at === null && $current->status !== Order::PaymentReview) {
                if ($status === 'processed' && $detail === 'partially_refunded') {
                    $current->status = Order::PaymentReview;
                } elseif (($status === 'failed' && $detail !== 'processing_error') || $status === 'canceled') {
                    $current->status = $current->currentStatus() === Order::PendingPayment
                        ? ($status === 'failed' ? Order::Rejected : Order::Cancelled)
                        : $current->currentStatus();
                    $current->payment_resolved_at = now();
                }
            }

            if ($current->isDirty()) {
                $current->save();
            }

            return 200;
        }, 3);
    }

    /** @param array<string, int|string> $query
     * @return array<string, mixed>|null
     */
    private function get(string $url, array $query = []): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $response = Http::withToken(config('services.mercadopago.test_access_token'))
                ->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)->get($url, $query);
        } catch (ConnectionException) {
            return null;
        }
        $data = $response->successful() ? $response->json() : null;

        return is_array($data) ? $data : null;
    }

    private function amountMatches(mixed $value, int $expectedCents): bool
    {
        return is_string($value) && preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $value, $matches)
            && ltrim($matches[1].str_pad($matches[2] ?? '', 2, '0'), '0') === (string) $expectedCents;
    }
}
