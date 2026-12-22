<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function admin(): App\Models\User
{
    return App\Models\User::factory()->create(['role' => 'admin']);
}

/** A cashier with an open register. */
function cashier(): App\Models\User
{
    $user = App\Models\User::factory()->create(['role' => 'employee']);
    App\Models\Shift::create(['user_id' => $user->id, 'start_cash' => 1000, 'started_at' => now()]);

    return $user;
}

/** A product using the given amount of each ingredient. */
function product(float $price, array $recipe): App\Models\Product
{
    $product = App\Models\Product::create(['name' => 'Product ' . uniqid(), 'price' => $price]);
    foreach ($recipe as [$ingredient, $quantity]) {
        $product->ingredients()->attach($ingredient->id, ['quantity_needed' => $quantity]);
    }

    return $product;
}

function ingredient(float $stock): App\Models\Ingredient
{
    return App\Models\Ingredient::create(['name' => 'Beans', 'unit' => 'g', 'stock' => $stock]);
}
