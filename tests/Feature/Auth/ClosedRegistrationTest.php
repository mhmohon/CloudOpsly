<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('lets the first user register and verifies them', function () {
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canRegister', true));

    $this->post(route('register.store'), [
        'name' => 'Owner',
        'email' => 'owner@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    expect(User::sole()->hasVerifiedEmail())->toBeTrue();
});

it('closes registration once a user exists', function () {
    User::factory()->create();

    $this->get(route('register'))->assertNotFound();
    $this->post(route('register.store'), [
        'name' => 'Intruder',
        'email' => 'intruder@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canRegister', false));
    expect(User::count())->toBe(1);
});

it('adds users from the command line', function () {
    User::factory()->create();

    $this->artisan('panel:user', ['--name' => 'Second', '--email' => 'second@example.com'])
        ->expectsQuestion('Password', 'a-long-password')
        ->assertSuccessful();

    expect(User::where('email', 'second@example.com')->first()?->hasVerifiedEmail())->toBeTrue();
});

it('sends visitors from the home page to the dashboard', function () {
    $this->get('/')->assertRedirect('/dashboard');
});
