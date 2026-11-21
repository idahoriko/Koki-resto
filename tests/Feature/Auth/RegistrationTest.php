<?php

use App\Models\User;

// The app is reachable from the internet: accounts are made with `php artisan koki:siapkan`, never by sign-up.
it('has no public sign-up page', function () {
    $this->get('/register')->assertNotFound();
});

it('does not create an account from a sign-up form post', function () {
    $this->post('/register', [
        'name' => 'Orang Asing',
        'email' => 'asing@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    expect(User::where('email', 'asing@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});
