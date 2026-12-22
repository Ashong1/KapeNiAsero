<?php

use App\Models\User;
use Illuminate\Support\Facades\Mail;

test('a code is refused when none was requested', function (mixed $code) {
    $user = User::factory()->create(['role' => 'employee']);

    $this->postJson('/password/otp', ['email' => $user->email, 'two_factor_code' => $code]);

    $this->assertDatabaseCount('password_reset_tokens', 0);
})->with([0, '0', false]);

test('the right code gives a reset link, the wrong one does not', function () {
    $user = User::factory()->create(['role' => 'employee']);
    $user->generateTwoFactorCode();

    $this->post('/password/otp', ['email' => $user->email, 'two_factor_code' => 1])->assertSessionHasErrors('two_factor_code');
    $this->assertDatabaseCount('password_reset_tokens', 0);

    $response = $this->post('/password/otp', ['email' => $user->email, 'two_factor_code' => $user->two_factor_code]);
    expect($response->headers->get('Location'))->toContain('/password/reset/');
});

test('admins cannot reset by email code', function () {
    Mail::fake();
    $admin = admin();

    $this->postJson('/password/otp/resend', ['email' => $admin->email])->assertNotFound();
    $admin->generateTwoFactorCode();
    $this->post('/password/otp', ['email' => $admin->email, 'two_factor_code' => $admin->two_factor_code])->assertSessionHasErrors();

    Mail::assertNothingSent();
    $this->assertDatabaseCount('password_reset_tokens', 0);
});

test('code guesses are limited', function () {
    $user = User::factory()->create(['role' => 'employee']);
    foreach (range(1, 5) as $i) {
        $this->post('/password/otp', ['email' => $user->email, 'two_factor_code' => $i]);
    }

    $this->post('/password/otp', ['email' => $user->email, 'two_factor_code' => 6])->assertTooManyRequests();
});
