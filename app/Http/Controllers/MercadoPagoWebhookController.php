<?php

namespace App\Http\Controllers;

use App\Http\MercadoPagoReconciliation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MercadoPagoWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoPagoReconciliation $reconciliation): Response
    {
        $secret = config('services.mercadopago.webhook_secret');
        if (! is_string($secret) || trim($secret) === '' || ! $reconciliation->enabled()) {
            return response('', 503);
        }

        $ids = [];
        foreach (explode('&', $request->server('QUERY_STRING', '')) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (urldecode($name) === 'data.id') {
                $ids[] = urldecode($value);
            }
        }
        if (count($ids) !== 1 || ! preg_match('/\AORDTST[A-Z0-9]{1,64}\z/i', $ids[0])
            || ! $this->validSignature($request, $ids[0], $secret)) {
            return response('', 401);
        }
        if ($request->query('type') !== 'order') {
            return response('', 200);
        }

        return response('', $reconciliation->reconcile(strtoupper($ids[0])));
    }

    private function validSignature(Request $request, string $id, string $secret): bool
    {
        $fields = [];
        foreach (explode(',', $request->header('x-signature', '')) as $part) {
            [$key, $value] = array_map('trim', array_pad(explode('=', $part, 2), 2, ''));
            if (in_array($key, ['ts', 'v1'], true)) {
                if (isset($fields[$key])) {
                    return false;
                }
                $fields[$key] = $value;
            }
        }
        $timestamp = $fields['ts'] ?? '';
        $signature = $fields['v1'] ?? '';
        $requestId = trim($request->header('x-request-id', ''));
        if (! preg_match('/\A[0-9]{1,16}\z/', $timestamp) || ! preg_match('/\A[a-f0-9]{64}\z/', $signature)
            || str_contains($requestId, ';')) {
            return false;
        }

        $manifest = 'id:'.strtolower($id).';'.($requestId === '' ? '' : 'request-id:'.$requestId.';').'ts:'.$timestamp.';';

        return hash_equals(hash_hmac('sha256', $manifest, $secret), $signature);
    }
}
