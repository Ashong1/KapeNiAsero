<?php

use App\Models\Order;

function cashSale(array $cart, array $extra = []): array
{
    return ['cart' => $cart, 'cash_tendered' => 1000, 'payment_mode' => 'cash', ...$extra];
}

test('a cash sale is completed, gives change and uses ingredients', function () {
    $beans = ingredient(100);
    $coffee = product(120, [[$beans, 18]]);

    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([['id' => $coffee->id, 'quantity' => 2]]))
        ->assertOk()->assertJson(['success' => true]);

    $order = Order::sole();
    expect($order->status)->toBe('completed')
        ->and((float) $order->total_price)->toBe(240.0)
        ->and((float) $order->change_amount)->toBe(760.0)
        ->and((float) $beans->fresh()->stock)->toBe(64.0);
});

test('the price comes from the menu, not from the browser', function () {
    $coffee = product(120, []);

    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([['id' => $coffee->id, 'quantity' => 1, 'price' => 1]]));

    expect((float) Order::sole()->total_price)->toBe(120.0);
});

test('discounts are applied', function (array $discount, float $total) {
    $coffee = product(150, []);

    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([['id' => $coffee->id, 'quantity' => 1]], ['discount' => $discount]))
        ->assertJson(['success' => true]);

    expect((float) Order::sole()->total_price)->toBe($total);
})->with([
    'senior 20%' => [['type' => 'percentage', 'value' => 20, 'name' => 'Senior Citizen'], 120.0],
    'fixed 50' => [['type' => 'fixed', 'value' => 50, 'name' => 'Promo 50'], 100.0],
    'fixed above the total' => [['type' => 'fixed', 'value' => 500, 'name' => 'Promo'], 0.0],
    'none, as the till sends it' => [['type' => 'none', 'value' => 0, 'name' => ''], 150.0],
]);

test('impossible discounts are refused', function (array $discount) {
    $coffee = product(150, []);

    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([['id' => $coffee->id, 'quantity' => 1]], ['discount' => $discount]))
        ->assertJsonValidationErrors('discount.value');

    expect(Order::count())->toBe(0);
})->with([
    'negative percentage' => [['type' => 'percentage', 'value' => -20]],
    'negative amount' => [['type' => 'fixed', 'value' => -50]],
    'over 100%' => [['type' => 'percentage', 'value' => 101]],
    'missing value' => [['type' => 'percentage']],
]);

test('a sale is refused when the cash is short', function () {
    $beans = ingredient(100);
    $coffee = product(120, [[$beans, 18]]);

    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([['id' => $coffee->id, 'quantity' => 1]], ['cash_tendered' => 100]))
        ->assertJson(['success' => false, 'message' => 'Insufficient cash tendered.']);

    expect(Order::count())->toBe(0)->and((float) $beans->fresh()->stock)->toBe(100.0);
});

test('stock is checked over the whole cart', function () {
    $beans = ingredient(30);
    $latte = product(120, [[$beans, 18]]);
    $mocha = product(140, [[$beans, 18]]);

    // Each fits on its own, both together do not
    $this->actingAs(cashier())
        ->postJson('/checkout', cashSale([
            ['id' => $latte->id, 'quantity' => 1],
            ['id' => $mocha->id, 'quantity' => 1],
        ]))
        ->assertJson(['success' => false]);

    expect(Order::count())->toBe(0)->and((float) $beans->fresh()->stock)->toBe(30.0);
});
