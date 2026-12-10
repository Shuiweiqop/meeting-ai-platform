<?php

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration screen is hidden when registration is disabled', function () {
    config(['auth.registration' => false]);

    $this->get('/register')->assertNotFound();
});

test('users cannot register when registration is disabled', function () {
    config(['auth.registration' => false]);

    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
});

test('the login page tells the frontend whether sign-up is open', function (bool $enabled) {
    config(['auth.registration' => $enabled]);

    $this->get('/login')->assertInertia(fn ($page) => $page->where('canRegister', $enabled));
})->with([true, false]);
