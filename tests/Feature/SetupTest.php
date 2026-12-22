<?php

use App\Models\Ingredient;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

test('a new database can be migrated and seeded', function () {
    $this->seed();

    expect(Schema::hasColumn('suppliers', 'country'))->toBeTrue()
        ->and(User::where('role', 'admin')->count())->toBe(1)
        ->and(Ingredient::where('name', 'Barako Beans')->first()->supplier->name)->toBe('Batangas Barako Direct');
});

test('production does not run in debug mode', function () {
    $config = json_decode(file_get_contents(base_path('vercel.json')), true);

    expect($config['env']['APP_DEBUG'])->toBe('false');
});
