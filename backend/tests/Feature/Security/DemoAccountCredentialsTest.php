<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\DemoAccountCredentials;
use Database\Seeders\AirFilterDemoSeeder;
use Database\Seeders\BakeryDemoSeeder;
use Database\Seeders\MachineShopDemoSeeder;
use Database\Seeders\PanelFurnitureDemoSeeder;
use Database\Seeders\PrintShopDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Example companies must never ship a usable, publicly known password.
 *
 * The demo seeders used to create a Supervisor and several Operators whose
 * passwords were the fixed literals `Supervisor1!` and `Operator1!`, so anyone
 * could sign in to an installation that had loaded one. They now generate a
 * random password per account, flag it for a change at first login, and hand
 * the plaintext to the controller once so the administrator can see it.
 */
class DemoAccountCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLISHED = ['Supervisor1!', 'Operator1!'];

    /** @return array<string, array<int, class-string>> */
    public static function seeders(): array
    {
        return [
            'bakery' => [BakeryDemoSeeder::class],
            'machine shop' => [MachineShopDemoSeeder::class],
            'panel furniture' => [PanelFurnitureDemoSeeder::class],
            'print shop' => [PrintShopDemoSeeder::class],
            'air filter' => [AirFilterDemoSeeder::class],
        ];
    }

    #[DataProvider('seeders')]
    public function test_no_demo_account_keeps_a_published_password(string $seeder): void
    {
        DemoAccountCredentials::reset();
        $this->seed($seeder);

        $this->assertGreaterThan(0, User::count(), 'The demo created no accounts at all.');

        foreach (User::all() as $user) {
            $this->assertTrue(
                (bool) $user->force_password_change,
                "Account {$user->username} is not flagged to change its password.",
            );
            foreach (self::PUBLISHED as $literal) {
                $this->assertFalse(
                    Hash::check($literal, $user->password),
                    "Account {$user->username} still accepts the published password.",
                );
            }
        }
    }

    public function test_the_generated_passwords_are_handed_over_once_and_work(): void
    {
        DemoAccountCredentials::reset();
        $this->seed(BakeryDemoSeeder::class);

        $recorded = DemoAccountCredentials::all();
        $this->assertNotEmpty($recorded, 'No credentials were recorded for the administrator.');

        foreach ($recorded as $account) {
            $this->assertContains($account['role'], ['Supervisor', 'Operator']);
            $user = User::where('username', $account['username'])->first();
            $this->assertNotNull($user, "Recorded account {$account['username']} does not exist.");
            $this->assertTrue(
                Hash::check($account['password'], $user->password),
                "The recorded password for {$account['username']} does not authenticate it.",
            );
            $this->assertNotContains($account['password'], self::PUBLISHED);
        }
    }

    public function test_loading_a_company_on_first_run_closes_the_old_logins(): void
    {
        foreach (['Admin', 'Supervisor', 'Operator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'onboarding_completed'],
            ['value' => json_encode(false), 'updated_at' => now()],
        );

        $response = $this->actingAs($admin)
            ->post(route('onboarding.store'), ['dataset' => 'bakery'])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('demoAccounts');

        $accounts = $response->getSession()->get('demoAccounts');
        $this->assertNotEmpty($accounts);

        // The published Supervisor password no longer signs the demo in.
        $this->assertFalse(
            Auth::validate(['username' => 'helen.marsh', 'password' => 'Supervisor1!']),
            'The published Supervisor password still works.',
        );

        // The one-time password handed to the administrator does.
        $supervisor = collect($accounts)->firstWhere('username', 'helen.marsh');
        $this->assertNotNull($supervisor);
        $this->assertTrue(
            Auth::validate(['username' => 'helen.marsh', 'password' => $supervisor['password']]),
            'The generated Supervisor password does not work.',
        );
    }
}
