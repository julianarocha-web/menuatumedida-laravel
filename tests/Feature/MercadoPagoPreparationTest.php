<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MercadoPagoPreparationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_payment_start_is_disabled_even_with_credentials_configured(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        config(['services.mercadopago.test_checkout_enabled' => false, 'services.mercadopago.test_access_token' => 'test-only-private-sentinel', 'services.mercadopago.public_key' => 'test-only-public-sentinel']);
        $buyer = User::factory()->create();
        $order = Order::factory()->for($buyer)->create();
        $item = OrderItem::factory()->for($order)->create(['quantity' => 2]);
        $before = $order->fresh()->getRawOriginal();
        $stock = $item->plato->stock;
        $available = $item->plato->availableStock();

        $this->actingAs($buyer)->withSession(['cart' => [$item->plato_id => 1]])->postJson(route('payments.store', $order), [
            'status' => 'paid', 'total_cents' => 1, 'checkout_url' => 'https://example.invalid',
        ])->assertStatus(501)->assertJsonPath('message', 'El checkout de prueba de Mercado Pago está deshabilitado o sin configurar.')
            ->assertDontSee('test-only-private-sentinel')->assertDontSee('test-only-public-sentinel')
            ->assertSessionHas('cart.'.$item->plato_id, 1);

        $this->assertSame($before, $order->fresh()->getRawOriginal());
        $this->assertSame($stock, $item->plato->fresh()->stock);
        $this->assertSame($available, $item->plato->availableStock());
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        Http::assertNothingSent();
    }

    public function test_checkout_creates_one_external_order_from_saved_items_and_reuses_its_url(): void
    {
        $this->freezeTime();
        config(['services.mercadopago.test_checkout_enabled' => true, 'services.mercadopago.test_access_token' => 'fake-test-token']);
        $item = OrderItem::factory()->for(Order::factory()->create(['total_cents' => 24691]))->create([
            'nombre' => 'Plato histórico', 'unit_cents' => 12345, 'quantity' => 2,
        ]);
        OrderItem::factory()->for($item->order)->create(['unit_cents' => 1, 'quantity' => 1]);
        $order = $item->order;
        $url = 'https://www.mercadopago.com.ar/checkout/v1/redirect?order_id=ORDTST123';
        Http::preventStrayRequests();
        Http::fake(['https://api.mercadopago.com/v1/orders' => Http::response(['id' => 'ORDTST123', 'checkout_url' => $url], 201)]);

        $this->actingAs($order->user)->get(route('orders.show', $order))
            ->assertSee('Pagar con Mercado Pago')->assertSee(route('payments.store', $order));
        $this->post(route('payments.store', $order), ['total_cents' => 1, 'status' => 'paid'])
            ->assertStatus(303)->assertRedirect($url);
        $this->post(route('payments.store', $order))->assertRedirect($url);
        $this->delete(route('orders.destroy', $order))->assertRedirect(route('orders.show', $order));

        $order->refresh();
        $this->assertSame(Order::PendingPayment, $order->status);
        $this->assertSame('ORDTST123', $order->mp_order_id);
        $this->assertTrue(Str::isUuid($order->payment_attempt_key));
        $this->assertDatabaseCount('orders', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer fake-test-token')
            && $request->hasHeader('X-Idempotency-Key', $order->payment_attempt_key)
            && $request['type'] === 'online' && $request['processing_mode'] === 'manual'
            && $request['total_amount'] === '246.91'
            && $request['external_reference'] === (string) $order->id
            && $request['items'][0] === ['title' => 'Plato histórico', 'quantity' => 2, 'unit_price' => '123.45']
            && $request['expiration_time'] === 'PT890S'
            && $request['config']['online']['auto_return'] === 'all'
            && str_ends_with($request['config']['online']['success_url'], route('payments.result', $order, absolute: false)));
    }

    public function test_failed_checkout_retries_with_the_same_key_and_payload(): void
    {
        $this->freezeTime();
        config(['services.mercadopago.test_checkout_enabled' => true, 'services.mercadopago.test_access_token' => 'fake-test-token']);
        $item = OrderItem::factory()->for(Order::factory()->create(['total_cents' => 1500]))
            ->create(['unit_cents' => 1500, 'quantity' => 1]);
        $order = $item->order;
        $url = 'https://www.mercadopago.com.ar/checkout/v1/redirect?order_id=ORDTST123';
        Http::preventStrayRequests();
        Http::fake(['https://api.mercadopago.com/v1/orders' => Http::sequence()
            ->push(['message' => 'Provider detail'], 500)
            ->push(['id' => 'ORDTST123', 'checkout_url' => 'https://example.org/checkout'], 201)
            ->push(['id' => 'ORDTST123', 'checkout_url' => $url], 201)]);

        $this->actingAs($order->user)->postJson(route('payments.store', $order))
            ->assertStatus(502)->assertDontSee('Provider detail');
        $this->assertNull($order->fresh()->mp_order_id);
        $this->travel(1)->minutes();
        $this->postJson(route('payments.store', $order))->assertStatus(502);
        $this->assertNull($order->fresh()->mp_order_id);
        $this->post(route('payments.store', $order))->assertRedirect($url);

        $order->refresh();
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('X-Idempotency-Key', $order->payment_attempt_key));
            $this->assertSame($order->payment_attempt_payload, $request->data());
        }
    }

    public function test_checkout_rejects_an_expired_reservation_and_an_inconsistent_total(): void
    {
        $this->freezeTime();
        config(['services.mercadopago.test_checkout_enabled' => true, 'services.mercadopago.test_access_token' => 'fake-test-token']);
        Http::preventStrayRequests();
        $buyer = User::factory()->create();
        $expired = Order::factory()->for($buyer)->create(['reserved_until' => now()]);
        $inconsistent = Order::factory()->for($buyer)->create(['total_cents' => 1]);
        OrderItem::factory()->for($inconsistent)->create(['unit_cents' => 1500, 'quantity' => 1]);

        $this->actingAs($buyer)->postJson(route('payments.store', $expired))->assertStatus(409);
        $this->postJson(route('payments.store', $inconsistent))->assertStatus(409);
        $this->assertNull($inconsistent->fresh()->payment_attempt_key);
        Http::assertNothingSent();
    }

    public function test_response_after_reservation_expiry_is_saved_for_reconciliation_without_redirect(): void
    {
        $this->freezeTime();
        config(['services.mercadopago.test_checkout_enabled' => true, 'services.mercadopago.test_access_token' => 'fake-test-token']);
        $item = OrderItem::factory()->for(Order::factory()->create([
            'total_cents' => 1500, 'reserved_until' => now()->addSeconds(11),
        ]))->create(['unit_cents' => 1500, 'quantity' => 1]);
        $order = $item->order;
        Http::preventStrayRequests();
        Http::fake(['https://api.mercadopago.com/v1/orders' => function () {
            $this->travel(12)->seconds();

            return Http::response([
                'id' => 'ORDTST123', 'checkout_url' => 'https://www.mercadopago.com.ar/checkout/v1/redirect',
            ], 201);
        }]);

        $this->actingAs($order->user)->postJson(route('payments.store', $order))->assertStatus(502);

        $this->assertSame(Order::Expired, $order->fresh()->currentStatus());
        $this->assertSame('ORDTST123', $order->fresh()->mp_order_id);
        $this->assertSame(Order::PendingPayment, $order->fresh()->status);
    }

    #[TestWith(['pending_payment'])]
    #[TestWith(['paid'])]
    #[TestWith(['rejected'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['expired'])]
    public function test_return_only_redirects_to_saved_order_without_trusting_query_parameters(string $status): void
    {
        Http::preventStrayRequests();
        $buyer = User::factory()->create();
        $order = Order::factory()->for($buyer)->create(['status' => $status]);
        $before = $order->fresh()->getRawOriginal();

        $this->actingAs($buyer)->get(route('payments.result', [
            'order' => $order, 'status' => 'approved', 'collection_status' => 'approved', 'payment_id' => 'unverified',
        ]))->assertRedirect(route('orders.show', $order));

        $this->assertSame($before, $order->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_guest_is_redirected_to_buyer_login(): void
    {
        $this->post(route('payments.store', 123))->assertRedirect(route('buyer.login'));
        $this->get(route('payments.result', 123))->assertRedirect(route('buyer.login'));
    }

    public function test_another_buyer_cannot_start_or_view_payment_result(): void
    {
        $order = Order::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->post(route('payments.store', $order))->assertNotFound();
        $this->get(route('payments.result', $order))->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => Order::PendingPayment]);
    }

    public function test_admin_cannot_access_buyer_payment_routes(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['es_admin' => true])->save();
        $this->actingAs($admin);

        $this->post(route('payments.store', 123))->assertForbidden();
        $this->get(route('payments.result', 123))->assertForbidden();
    }

    public function test_webhook_is_disabled_without_configuration(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $item = OrderItem::factory()->create();
        $before = $item->order->getRawOriginal();
        $available = $item->plato->availableStock();

        $this->postJson(route('mercadopago.webhook'), [
            'type' => 'order', 'data' => ['id' => 'unverified'],
            'external_reference' => 'pedido-'.$item->order_id, 'status' => 'approved',
        ])->assertStatus(503);

        $this->assertSame($before, $item->order->fresh()->getRawOriginal());
        $this->assertSame($available, $item->plato->availableStock());
        Http::assertNothingSent();
    }

    public function test_only_the_webhook_is_excluded_from_csrf(): void
    {
        $buyer = User::factory()->create();
        $this->app->instance('env', 'local');

        $this->actingAs($buyer)->post(route('payments.store', 123))->assertStatus(419);
        $this->postJson(route('mercadopago.webhook'), ['status' => 'approved'])->assertStatus(503);
        $this->assertDatabaseCount('orders', 0);
    }
}
