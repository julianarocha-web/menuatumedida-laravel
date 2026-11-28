<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plato;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MercadoPagoWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ExternalId = 'ORDTST123';

    private const OrdersUrl = 'https://api.mercadopago.com/v1/orders';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mercadopago.test_checkout_enabled' => true,
            'services.mercadopago.test_access_token' => 'mock-token',
            'services.mercadopago.webhook_secret' => 'mock-secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_bad_signature_and_unsigned_query_id_never_trigger_a_lookup(): void
    {
        $this->postNotification(valid: false)->assertUnauthorized();
        $this->postJson(route('mercadopago.webhook', ['type' => 'order', 'data_id' => self::ExternalId]), [
            'data' => ['id' => self::ExternalId],
        ])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_verified_accreditation_consumes_physical_stock_once_and_expiry_cannot_overwrite_it(): void
    {
        $this->freezeTime();
        $item = $this->createAttempt();
        $order = $item->order;
        Http::fake([self::OrdersUrl.'/*' => Http::response($this->remote($order))]);

        $this->postNotification()->assertOk();
        $this->assertSame(Order::Paid, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->mp_accredited_at);
        $this->assertSame(3, $item->plato->fresh()->stock);
        $this->assertSame(3, $item->plato->fresh()->availableStock());
        $firstAccreditation = $order->fresh()->mp_accredited_at->toISOString();

        $this->travel(16)->minutes();
        $this->artisan('orders:expire')->assertSuccessful();
        $this->postNotification()->assertOk();
        $this->assertSame(Order::Paid, $order->fresh()->status);
        $this->assertSame($firstAccreditation, $order->fresh()->mp_accredited_at->toISOString());
        $this->assertSame(3, $item->plato->fresh()->stock);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::OrdersUrl.'/'.self::ExternalId
            && $request->hasHeader('Authorization', 'Bearer mock-token'));
    }

    #[TestWith(['processing', 'in_process', Order::PendingPayment])]
    #[TestWith(['failed', 'processing_error', Order::PendingPayment])]
    #[TestWith(['failed', 'rejected_by_issuer', Order::Rejected])]
    public function test_verified_pending_and_rejected_orders_never_consume_stock(string $status, string $detail, string $expected): void
    {
        $item = $this->createAttempt();
        Http::fake([self::OrdersUrl.'/*' => Http::response($this->remote($item->order, [
            'status' => $status, 'status_detail' => $detail, 'total_paid_amount' => '0.00',
        ]))]);

        $this->postNotification()->assertOk();
        $this->assertSame($expected, $item->order->fresh()->status);
        $this->assertNull($item->order->fresh()->mp_accredited_at);
        $this->assertSame(5, $item->plato->fresh()->stock);
    }

    #[TestWith(['id', 'ORDTST999'])]
    #[TestWith(['external_reference', '999999'])]
    #[TestWith(['total_amount', '300.00'])]
    #[TestWith(['total_paid_amount', '1.00'])]
    #[TestWith(['currency', 'USD'])]
    public function test_mismatched_order_does_not_change_local_state(string $key, string $badValue): void
    {
        $item = $this->createAttempt();
        Http::fake([self::OrdersUrl.'/*' => Http::response($this->remote($item->order, [$key => $badValue]))]);

        $this->postNotification()->assertUnprocessable();
        $this->assertSame(Order::PendingPayment, $item->order->fresh()->status);
        $this->assertNull($item->order->fresh()->mp_accredited_at);
        $this->assertSame(5, $item->plato->fresh()->stock);
    }

    public function test_temporary_errors_keep_the_attempt_open_until_the_scheduled_lookup_succeeds(): void
    {
        $item = $this->createAttempt();
        $order = $item->order;
        Http::fake([self::OrdersUrl.'/*' => Http::sequence()->pushStatus(503)->push($this->remote($order))]);

        $this->postNotification()->assertStatus(503);
        $this->assertNull($order->fresh()->payment_resolved_at);
        $this->artisan('orders:reconcile-mercadopago')->assertSuccessful();
        $this->assertSame(Order::Paid, $order->fresh()->status);
    }

    public function test_expiry_during_remote_verification_records_a_late_payment_for_review_and_preserves_stock(): void
    {
        $this->freezeTime();
        $item = $this->createAttempt();
        $order = $item->order;
        Http::fake([self::OrdersUrl.'/*' => function () use ($order) {
            $this->travel(15)->minutes();
            $this->artisan('orders:expire')->assertSuccessful();

            return Http::response($this->remote($order));
        }]);

        $this->postNotification()->assertOk();
        $this->assertSame(Order::PaymentReview, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->mp_accredited_at);
        $this->assertNull($order->fresh()->payment_resolved_at);
        $this->assertSame(5, $item->plato->fresh()->stock);
        $this->assertSame(5, $item->plato->fresh()->availableStock());

        $this->actingAs($order->user)->get(route('orders.show', $order))->assertSee('Pago en revisión');
        $this->delete(route('orders.destroy', $order))->assertRedirect(route('orders.show', $order));
        $this->assertSame(Order::PaymentReview, $order->fresh()->status);
    }

    public function test_reconciliation_can_recover_the_external_id_without_retrying_a_charge(): void
    {
        $item = $this->createAttempt(['mp_order_id' => null]);
        $order = $item->order;
        Http::fake([
            self::OrdersUrl.'?*' => Http::response(['data' => [['id' => self::ExternalId]]]),
            self::OrdersUrl.'/'.self::ExternalId => Http::response($this->remote($order)),
        ]);

        $this->artisan('orders:reconcile-mercadopago')->assertSuccessful();
        $this->assertSame(self::ExternalId, $order->fresh()->mp_order_id);
        $this->assertSame(Order::Paid, $order->fresh()->status);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::OrdersUrl.'?')
            && str_contains($request->url(), 'external_reference='.$order->id));
    }

    public function test_refund_resolves_a_late_accreditation_without_losing_its_record(): void
    {
        $this->freezeTime();
        $item = $this->createAttempt(['reserved_until' => now()->subMinute()]);
        $order = $item->order;
        Http::fake([self::OrdersUrl.'/*' => Http::sequence()
            ->push($this->remote($order))
            ->push($this->remote($order, ['status' => 'refunded', 'status_detail' => 'refunded']))
            ->push($this->remote($order))]);

        $this->postNotification()->assertOk();
        $accreditedAt = $order->fresh()->mp_accredited_at->toISOString();
        $this->travel(1)->minutes();
        $this->postNotification()->assertOk();
        $this->postNotification()->assertOk();

        $this->assertSame(Order::Refunded, $order->fresh()->status);
        $this->assertSame($accreditedAt, $order->fresh()->mp_accredited_at->toISOString());
        $this->assertNotNull($order->fresh()->payment_resolved_at);
        $this->assertSame(5, $item->plato->fresh()->stock);
    }

    public function test_multiple_search_matches_leave_the_attempt_unresolved(): void
    {
        $order = $this->createAttempt(['mp_order_id' => null])->order;
        Http::fake([self::OrdersUrl.'?*' => Http::response(['data' => [
            ['id' => self::ExternalId], ['id' => 'ORDTST999'],
        ]])]);

        $this->artisan('orders:reconcile-mercadopago')->assertFailed();

        $this->assertNull($order->fresh()->mp_order_id);
        $this->assertNull($order->fresh()->payment_resolved_at);
        Http::assertSentCount(1);
    }

    public function test_an_uncertain_attempt_blocks_a_new_charge_even_after_local_expiry(): void
    {
        $previous = $this->createAttempt(['reserved_until' => now()->subMinute()])->order;
        $new = Order::factory()->for($previous->user)->create(['total_cents' => 25000]);
        OrderItem::factory()->for($new)->create(['quantity' => 2, 'unit_cents' => 12500]);

        $this->actingAs($previous->user)->postJson(route('payments.store', $new))->assertStatus(409);

        $this->assertNull($new->fresh()->payment_attempt_key);
        Http::assertNothingSent();
    }

    /** @param array<string, mixed> $attributes */
    private function createAttempt(array $attributes = []): OrderItem
    {
        $order = Order::factory()->create($attributes + [
            'mp_order_id' => self::ExternalId, 'payment_attempt_key' => (string) Str::uuid(),
            'payment_attempt_started_at' => now(), 'total_cents' => 25000,
        ]);

        return OrderItem::factory()->for($order)->for(Plato::factory()->create(['stock' => 5]))
            ->create(['quantity' => 2, 'unit_cents' => 12500]);
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function remote(Order $order, array $attributes = []): array
    {
        return $attributes + [
            'id' => self::ExternalId, 'external_reference' => (string) $order->id,
            'currency' => 'ARS', 'total_amount' => '250.00', 'total_paid_amount' => '250.00',
            'status' => 'processed', 'status_detail' => 'accredited',
        ];
    }

    private function postNotification(bool $valid = true): TestResponse
    {
        $requestId = 'request-for-order-123';
        $timestamp = '1742505638683';
        $signature = hash_hmac('sha256', 'id:ordtst123;request-id:'.$requestId.';ts:'.$timestamp.';', $valid ? 'mock-secret' : 'wrong-secret');

        return $this->postJson(route('mercadopago.webhook').'?data.id='.self::ExternalId.'&type=order', [
            'type' => 'order', 'action' => 'order.processed', 'data' => ['id' => 'IGNORED_BODY_ID'],
        ], ['X-Request-Id' => $requestId, 'X-Signature' => 'ts='.$timestamp.',v1='.$signature]);
    }
}
