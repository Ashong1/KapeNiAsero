<?php

use App\Models\Order;

beforeEach(function () {
    $this->beans = ingredient(100);
    $this->latte = product(120, [[$this->beans, 18]]);
    $this->mocha = product(140, [[$this->beans, 20]]);
    $this->cashier = cashier();
    $this->actingAs($this->cashier)->postJson('/checkout', [
        'cart' => [['id' => $this->latte->id, 'quantity' => 2], ['id' => $this->mocha->id, 'quantity' => 1]],
        'cash_tendered' => 1000,
        'payment_mode' => 'cash',
    ])->assertJson(['success' => true]);
    $this->order = Order::sole();
});

test('an admin approves a void request and the stock returns once', function () {
    expect((float) $this->beans->fresh()->stock)->toBe(44.0);

    $this->post("/orders/{$this->order->id}/void-request")->assertSessionHas('success');
    $this->actingAs(admin())->post("/orders/{$this->order->id}/void")->assertSessionHas('success');
    $this->post("/orders/{$this->order->id}/void")->assertSessionHas('error');

    expect($this->order->fresh()->status)->toBe('voided')->and((float) $this->beans->fresh()->stock)->toBe(100.0);
});

test('a cashier cannot void an order', function () {
    $this->post("/orders/{$this->order->id}/void");

    expect($this->order->fresh()->status)->toBe('completed');
});

test('an unpaid order cannot be voided', function () {
    $this->order->update(['status' => 'pending', 'payment_mode' => 'gcash']);

    $this->actingAs(admin())->post("/orders/{$this->order->id}/void")->assertSessionHas('error');

    expect($this->order->fresh()->status)->toBe('pending')->and((float) $this->beans->fresh()->stock)->toBe(44.0);
});
