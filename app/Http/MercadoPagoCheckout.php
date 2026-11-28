<?php

namespace App\Http;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MercadoPagoCheckout
{
    private const RequestTimeout = 10;

    public function start(Order $order, string $accessToken): ?string
    {
        $attempt = DB::transaction(function () use ($order): Order {
            User::query()->lockForUpdate()->findOrFail($order->user_id);
            $current = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $remaining = $current->reserved_until->getTimestamp() - now()->getTimestamp();
            abort_unless($current->currentStatus() === Order::PendingPayment && $remaining > self::RequestTimeout, 409);

            if ($current->mp_order_id !== null) {
                abort_unless($current->mp_checkout_url !== null || $current->payment_attempt_payload !== null, 409);
            } elseif ($current->payment_attempt_key === null) {
                abort_if(Order::query()->where('user_id', $current->user_id)
                    ->whereNotNull('payment_attempt_key')->whereNull('payment_resolved_at')->exists(),
                    409, 'Hay un pago anterior pendiente de conciliación.');
                $current->forceFill([
                    'payment_attempt_key' => (string) Str::uuid(),
                    'payment_attempt_payload' => $this->payload($current, $remaining - self::RequestTimeout),
                    'payment_attempt_started_at' => now(),
                    'payment_check_after' => now()->addMinute(),
                ])->save();
            }

            return $current;
        }, 3);

        if ($attempt->mp_checkout_url !== null) {
            return $attempt->mp_checkout_url;
        }

        try {
            $response = Http::withToken($accessToken)
                ->withHeader('X-Idempotency-Key', $attempt->payment_attempt_key)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(self::RequestTimeout)
                ->post('https://api.mercadopago.com/v1/orders', $attempt->payment_attempt_payload);
        } catch (ConnectionException) {
            return null;
        }

        $externalId = $response->json('id');
        $checkoutUrl = $response->json('checkout_url');
        if (! $response->successful() || ! is_string($externalId) || ! preg_match('/\AORDTST[A-Z0-9]+\z/', $externalId)
            || ! is_string($checkoutUrl) || ! $this->isHostedCheckout($checkoutUrl)) {
            return null;
        }

        return DB::transaction(function () use ($attempt, $externalId, $checkoutUrl): ?string {
            $current = Order::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($current->mp_order_id === null || ($current->mp_order_id === $externalId && $current->mp_checkout_url === null)) {
                $current->forceFill([
                    'mp_order_id' => $externalId,
                    'mp_checkout_url' => $checkoutUrl,
                ])->save();
            }

            return $current->mp_order_id === $externalId && $current->currentStatus() === Order::PendingPayment
                ? $current->mp_checkout_url
                : null;
        }, 3);
    }

    /** @return array{type: string, processing_mode: string, external_reference: string, total_amount: string, expiration_time: string, items: list<array{title: string, quantity: int, unit_price: string}>, config: array{online: array{success_url: string, failure_url: string, pending_url: string, auto_return: string, retries: array{allowed: bool}}}} */
    private function payload(Order $order, int $duration): array
    {
        $items = $order->items()->orderBy('id')->get();
        $totalCents = $items->sum(fn ($item) => $item->unit_cents * $item->quantity);
        abort_unless($order->currency === 'ARS' && $totalCents > 0 && $totalCents === $order->total_cents, 409);

        $returnUrl = rtrim(config('app.url'), '/').route('payments.result', $order, absolute: false);

        return [
            'type' => 'online',
            'processing_mode' => 'manual',
            'external_reference' => (string) $order->getKey(),
            'total_amount' => $this->amount($totalCents),
            'expiration_time' => 'PT'.$duration.'S',
            'items' => $items->map(fn ($item) => [
                'title' => $item->nombre,
                'quantity' => $item->quantity,
                'unit_price' => $this->amount($item->unit_cents),
            ])->all(),
            'config' => ['online' => [
                'success_url' => $returnUrl,
                'failure_url' => $returnUrl,
                'pending_url' => $returnUrl,
                'auto_return' => 'all',
                'retries' => ['allowed' => false],
            ]],
        ];
    }

    private function amount(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function isHostedCheckout(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https'
            && in_array($parts['host'] ?? '', ['www.mercadopago.com.ar', 'www.mercadopago.com'], true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443;
    }
}
