<?php

use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register with a simple password', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration rejects passwords shorter than eight characters', function () {
    $response = $this->from(route('register'))->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'short-password@example.com',
        'password' => 'simple7',
        'password_confirmation' => 'simple7',
    ]);

    $response->assertRedirect(route('register'));
    $response->assertSessionHasErrors('password');
    $this->assertGuest();
});

test('registration still requires a matching password confirmation', function () {
    $response = $this->from(route('register'))->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'confirmation@example.com',
        'password' => 'simplepass',
        'password_confirmation' => 'differentpass',
    ]);

    $response->assertRedirect(route('register'));
    $response->assertSessionHasErrors('password');
    $this->assertGuest();
});
