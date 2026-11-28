<?php

namespace App\Http\Controllers;

use App\Http\MercadoPagoCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function store(Request $request, int $order, MercadoPagoCheckout $checkout): JsonResponse|RedirectResponse
    {
        $pending = $request->user()->orders()->findOrFail($order);
        $token = config('services.mercadopago.test_access_token');

        if (config('services.mercadopago.test_checkout_enabled') && is_string($token) && trim($token) !== '') {
            $url = $checkout->start($pending, $token);
            if ($url !== null) {
                return redirect()->away($url, 303);
            }

            $message = 'No pudimos abrir Mercado Pago. Revisá el estado del pedido y volvé a intentar si tu reserva sigue vigente.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 502)
                : redirect()->route('orders.show', $pending)->withErrors(['payment' => $message]);
        }

        return response()->json([
            'message' => 'El checkout de prueba de Mercado Pago está deshabilitado o sin configurar.',
        ], 501);
    }

    public function result(Request $request, int $order): RedirectResponse
    {
        $order = $request->user()->orders()->findOrFail($order);

        return redirect()->route('orders.show', $order);
    }
}
