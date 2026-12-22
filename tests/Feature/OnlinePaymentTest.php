<?php

use App\Models\Order;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.paymongo.secret_key' => 'test-key']);
    Http::preventStrayRequests();

    $this->beans = ingredient(100);
    $this->coffee = product(149.99, [[$this->beans, 18]]);
    $this->cashier = cashier();
});

function paymongoSession(string $status = 'active', array $payments = [], ?string $intent = 'awaiting_payment_method'): array
{
    return ['data' => ['id' => 'cs_1', 'attributes' => [
        'status' => $status,
        'checkout_url' => 'https://checkout.paymongo.com/cs_1',
        'payments' => array_map(fn ($s) => ['attributes' => ['status' => $s]], $payments),
        'payment_intent' => ['attributes' => ['status' => $intent]],
    ]]];
}

function payOnline($test)
{
    return $test->actingAs($test->cashier)->postJson('/checkout', [
        'cart' => [['id' => $test->coffee->id, 'quantity' => 1]],
        'cash_tendered' => 0,
        'payment_mode' => 'gcash',
    ]);
}

function pendingOrder($test): Order
{
    Http::fake(['api.paymongo.com/v1/checkout_sessions' => Http::response(paymongoSession())]);
    payOnline($test)->assertJson(['success' => true, 'redirect_url' => 'https://checkout.paymongo.com/cs_1']);

    return Order::sole();
}

test('an online order waits for payment and charges the exact amount', function () {
    $order = pendingOrder($this);

    expect($order->status)->toBe('pending')
        ->and($order->payment_session_id)->toBe('cs_1')
        ->and((float) $this->beans->fresh()->stock)->toBe(82.0);

    Http::assertSent(fn ($r) => $r['data']['attributes']['line_items'][0]['amount'] === 14999
        && $r->hasHeader('Authorization', 'Basic ' . base64_encode('test-key:')));
});

test('opening the success link without paying does not complete the order', function () {
    $order = pendingOrder($this);
    Http::fake(['*/checkout_sessions/cs_1' => Http::response(paymongoSession())]);

    $this->get("/orders/{$order->id}/success")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('pending');
});

test('a payment confirmed by PayMongo completes the order once', function () {
    $order = pendingOrder($this);
    Http::fake(['*/checkout_sessions/cs_1' => Http::response(paymongoSession(payments: ['paid'], intent: 'succeeded'))]);

    $this->get("/orders/{$order->id}/success")->assertSessionHas('success');
    $this->get("/orders/{$order->id}/success")->assertSessionHas('success');

    expect($order->fresh()->status)->toBe('completed');
    $this->assertDatabaseCount('activity_logs', 1);
});

test('the order stays pending when PayMongo cannot be reached', function (string $path) {
    $order = pendingOrder($this);
    Http::fake(['*/checkout_sessions/cs_1' => Http::response([], 500)]);

    $this->get("/orders/{$order->id}/{$path}")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('pending')->and((float) $this->beans->fresh()->stock)->toBe(82.0);
})->with(['success', 'cancel-payment']);

test('cancelling closes the payment page and returns the stock once', function () {
    $order = pendingOrder($this);
    Http::fake([
        '*/checkout_sessions/cs_1/expire' => Http::response(paymongoSession('expired')),
        '*/checkout_sessions/cs_1' => Http::sequence()->push(paymongoSession())->push(paymongoSession('expired')),
    ]);

    $this->get("/orders/{$order->id}/cancel-payment")->assertSessionHas('success');
    $this->get("/orders/{$order->id}/cancel-payment")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('cancelled')->and((float) $this->beans->fresh()->stock)->toBe(100.0);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/cs_1/expire'));
});

test('an order paid just before cancelling is completed, not cancelled', function () {
    $order = pendingOrder($this);
    Http::fake([
        '*/checkout_sessions/cs_1/expire' => Http::response(paymongoSession('expired')),
        '*/checkout_sessions/cs_1' => Http::sequence()->push(paymongoSession())->push(paymongoSession('expired', ['paid'], 'succeeded')),
    ]);

    $this->post("/orders/{$order->id}/cancel-payment")->assertSessionHas('success');

    expect($order->fresh()->status)->toBe('completed')->and((float) $this->beans->fresh()->stock)->toBe(82.0);
});

test('a payment still being processed cannot be cancelled', function () {
    $order = pendingOrder($this);
    Http::fake(['*/checkout_sessions/cs_1' => Http::response(paymongoSession(intent: 'processing'))]);

    $this->post("/orders/{$order->id}/cancel-payment")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('pending');
});

test('stock is returned when the payment page cannot be created', function () {
    Http::fake(['*' => Http::response(['errors' => [['detail' => 'secret detail']]], 401)]);

    payOnline($this)->assertJson(['success' => false])->assertDontSee('secret detail');

    expect(Order::sole()->status)->toBe('cancelled')->and((float) $this->beans->fresh()->stock)->toBe(100.0);
});

test('order history and the dashboard show unpaid orders as awaiting payment', function () {
    pendingOrder($this);

    $this->get('/orders')->assertOk()->assertSee('Awaiting Payment')->assertSee('cancel-payment');
    $this->actingAs(admin())->get('/home')->assertOk()->assertSee('Awaiting Payment');
});
