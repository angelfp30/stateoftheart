<?php

use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'Clave123',
        'password_confirmation' => 'Clave123',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration enforces the shared eight character mixed case numeric policy', function (string $password) {
    $this->post(route('register.store'), [
        'name' => 'Usuario de prueba', 'email' => 'policy@example.test',
        'password' => $password, 'password_confirmation' => $password,
    ])->assertSessionHasErrors('password');
    $this->assertGuest();
})->with(['Abc1234', 'abcdefgh1', 'ABCDEFGH1', 'Abcdefgh']);
