<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Close the hole on installations that already loaded an example company.
 *
 * The demo-company seeders used to create Supervisor and Operator accounts with
 * the fixed, published passwords `Supervisor1!` and `Operator1!`, so anyone who
 * could reach the login could sign in to such an installation without knowing a
 * password the operator had set. The seeders now generate a random password per
 * account, but accounts created before this release still carry the known hash.
 *
 * This finds every account whose password still verifies against one of the two
 * published literals and makes that literal stop working: it replaces the
 * password with a fresh random value (unknown to anyone, so the account cannot
 * be signed into with the old credentials) and flags it for a password change,
 * so an administrator resetting it is prompted to choose a new one. Accounts
 * with any other password are left untouched, and the migration is idempotent —
 * once scrambled, the literal no longer matches.
 */
return new class extends Migration
{
    private const SEEDED_PASSWORDS = ['Supervisor1!', 'Operator1!'];

    public function up(): void
    {
        $affected = [];

        DB::table('users')->select('id', 'username', 'password')->orderBy('id')
            ->chunkById(200, function ($users) use (&$affected) {
                foreach ($users as $user) {
                    if (! $user->password) {
                        continue;
                    }
                    foreach (self::SEEDED_PASSWORDS as $literal) {
                        if (Hash::check($literal, $user->password)) {
                            DB::table('users')->where('id', $user->id)->update([
                                'password' => Hash::make(Str::password(32)),
                                'force_password_change' => true,
                                'updated_at' => now(),
                            ]);
                            $affected[] = $user->username;
                            break;
                        }
                    }
                }
            });

        if ($affected !== []) {
            echo '[OpenMES] Disabled the published demo password on '.count($affected)
                .' account(s): '.implode(', ', $affected).'. '
                ."Reset them in Admin → Users to assign new passwords.\n";
        }
    }

    public function down(): void
    {
        // Irreversible on purpose: the previous passwords were a published
        // default and must not be restored. Resetting an affected account's
        // password is an administrator action, not a schema rollback.
    }
};
