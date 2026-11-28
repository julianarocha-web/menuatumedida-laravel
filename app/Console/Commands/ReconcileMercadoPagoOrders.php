<?php

namespace App\Console\Commands;

use App\Http\MercadoPagoReconciliation;
use App\Models\Order;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:reconcile-mercadopago {--order= : ID local de un pedido pendiente de conciliación}')]
#[Description('Consulta intentos de pago de prueba sin resolución confirmada')]
class ReconcileMercadoPagoOrders extends Command
{
    public function handle(MercadoPagoReconciliation $reconciliation): int
    {
        if (! $reconciliation->enabled()) {
            return self::SUCCESS;
        }

        $query = Order::query()->whereNotNull('payment_attempt_key')->whereNull('payment_resolved_at');
        $requestedOrder = $this->option('order');
        if ($requestedOrder !== null) {
            if (! preg_match('/\A[1-9][0-9]{0,19}\z/', $requestedOrder)) {
                return self::INVALID;
            }
            $query->whereKey($requestedOrder);
        } else {
            $query->where(fn ($due) => $due->whereNull('payment_check_after')->orWhere('payment_check_after', '<=', now()));
        }

        $pendingChecks = 0;
        foreach ($query->orderBy('payment_check_after')->orderBy('id')->limit(10)->get() as $order) {
            Order::query()->whereKey($order->id)->whereNull('payment_resolved_at')
                ->update(['payment_check_after' => now()->addMinutes(5)]);
            if ($reconciliation->check($order) !== 200) {
                $pendingChecks++;
                $this->warn('Conciliación pendiente para el pedido #'.$order->id);
            }
        }

        return $pendingChecks === 0 ? self::SUCCESS : self::FAILURE;
    }
}
