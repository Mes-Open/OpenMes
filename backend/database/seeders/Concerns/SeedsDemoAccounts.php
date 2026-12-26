<?php

namespace Database\Seeders\Concerns;

use App\Models\User;
use App\Support\DemoAccountCredentials;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates the Supervisor and Operator accounts an example company ships with.
 *
 * The password is random per account and the account must change it at first
 * login, so loading an example company never leaves a usable account behind a
 * fixed, publicly known password. The generated password is recorded in
 * DemoAccountCredentials so the controller that ran the seed can show it to the
 * administrator once; it is never stored or logged anywhere else.
 */
trait SeedsDemoAccounts
{
    /**
     * @param  array<string, mixed>  $unique  the updateOrCreate match (e.g. ['username' => 'helen.marsh'])
     * @param  array<string, mixed>  $attributes  name, email, account_type, …
     * @param  string  $role  the role label to show the administrator (not assigned here)
     */
    protected function demoUser(array $unique, array $attributes, string $role): User
    {
        $password = Str::password(16);

        $user = User::updateOrCreate($unique, array_merge($attributes, [
            'password' => Hash::make($password),
            'force_password_change' => true,
        ]));

        DemoAccountCredentials::record($user->username, $user->name, $role, $password);

        return $user;
    }
}
