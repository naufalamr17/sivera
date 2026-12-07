<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('creates an admin with an eight-character password', function () {
    $this->artisan('sivera:create-admin')
        ->expectsQuestion('Name', 'Test Admin')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Password', 'admin123')
        ->expectsOutput('Admin created.')
        ->assertSuccessful();

    $admin = User::query()->where('email', 'admin@example.test')->sole();
    expect($admin->role)->toBe('admin')
        ->and(Hash::check('admin123', $admin->password))->toBeTrue();
});

it('rejects a seven-character admin password', function () {
    $this->artisan('sivera:create-admin')
        ->expectsQuestion('Name', 'Test Admin')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Password', 'short12')
        ->expectsOutput('The password field must be at least 8 characters.')
        ->assertFailed();

    $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
});
