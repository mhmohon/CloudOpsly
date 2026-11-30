<?php

use App\Enums\UserRole;
use App\Models\User;

test('guests are sent to the login page', function () {
    $this->get('/horizon')->assertRedirect(route('login'));
});

test('users with the user role cannot open horizon', function () {
    $this->actingAs(User::factory()->member()->create())
        ->get('/horizon')
        ->assertForbidden();
});

test('admins and the owner can open horizon', function (UserRole $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->get('/horizon')
        ->assertOk();
})->with([UserRole::Admin, UserRole::Owner]);

test('horizon stays admin-only when the panel runs as local', function () {
    app()['env'] = 'local';

    $this->actingAs(User::factory()->member()->create())
        ->get('/horizon')
        ->assertForbidden();
});
