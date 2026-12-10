<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The migration that closes the hole on installations which already loaded an
 * example company: an account still carrying the published demo password has
 * that password made unusable and is flagged to set a new one, while every
 * other account is left exactly as it was.
 */
class NeutralizeSeededDemoPasswordsTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_10_120000_neutralize_seeded_demo_passwords.php');
        $migration->up();
    }

    public function test_it_disables_accounts_with_a_published_demo_password(): void
    {
        foreach (['Supervisor1!', 'Operator1!'] as $i => $literal) {
            User::factory()->create([
                'username' => "demo{$i}",
                'password' => Hash::make($literal),
                'force_password_change' => false,
            ]);
        }

        $this->runMigration();

        foreach (['Supervisor1!', 'Operator1!'] as $i => $literal) {
            $user = User::where('username', "demo{$i}")->first();
            $this->assertFalse(Hash::check($literal, $user->password), 'The published password still works.');
            $this->assertTrue((bool) $user->force_password_change, 'The account was not flagged for a change.');
        }
    }

    public function test_it_leaves_other_accounts_untouched(): void
    {
        $user = User::factory()->create([
            'username' => 'real.admin',
            'password' => Hash::make('a-private-password-123'),
            'force_password_change' => false,
        ]);

        $this->runMigration();

        $user->refresh();
        $this->assertTrue(Hash::check('a-private-password-123', $user->password));
        $this->assertFalse((bool) $user->force_password_change);
    }

    public function test_it_is_idempotent(): void
    {
        User::factory()->create([
            'username' => 'demo',
            'password' => Hash::make('Supervisor1!'),
            'force_password_change' => false,
        ]);

        $this->runMigration();
        $scrambled = User::where('username', 'demo')->value('password');

        // A second run finds nothing matching the literal and changes nothing.
        $this->runMigration();
        $this->assertSame($scrambled, User::where('username', 'demo')->value('password'));
    }
}
