<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * An account with two-factor authentication on gets no API token for its
 * password alone, as on the web sign-in; a refreshed token can do no more
 * than the one it replaces.
 */
class ApiLoginSecondFactorTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private const PASSWORD = 'Secret12345!';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->user = User::factory()->create([
            'password' => Hash::make(self::PASSWORD),
            'force_password_change' => false,
            'two_factor_enabled' => true,
            'two_factor_secret' => Crypt::encryptString(self::SECRET),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make('RECOVER-ONE')])),
        ]);
        $this->user->assignRole('Admin');
    }

    private function login(array $extra = [])
    {
        return $this->postJson('/api/auth/login', ['username' => $this->user->username, 'password' => self::PASSWORD] + $extra);
    }

    private function currentCode(): string
    {
        return (new Google2FA)->getCurrentOtp(self::SECRET);
    }

    public function test_the_password_alone_gets_no_token(): void
    {
        $this->login()
            ->assertStatus(422)
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonValidationErrors('code')
            ->assertJsonMissingPath('data.token');

        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertNull($this->user->fresh()->last_login_at);
    }

    public function test_the_right_code_signs_in(): void
    {
        $token = $this->login(['code' => $this->currentCode()])->assertOk()->json('data.token');

        $this->assertNotEmpty($token);
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/v1/users')->assertOk();
    }

    public function test_a_wrong_code_is_refused(): void
    {
        $this->login(['code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->login(['recovery_code' => 'RECOVER-ONE'])->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->login(['recovery_code' => 'RECOVER-ONE'])->assertStatus(422)->assertJsonValidationErrors('recovery_code');
    }

    public function test_five_wrong_codes_lock_the_account_for_a_while(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login(['code' => '000000'])->assertStatus(422);
        }

        // Even the right code waits now; the web challenge counts the same attempts.
        $this->login(['code' => $this->currentCode()])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', fn ($m) => str_contains($m, 'Too many attempts'));
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_wrong_password_says_nothing_about_the_second_step(): void
    {
        $this->postJson('/api/auth/login', ['username' => $this->user->username, 'password' => 'wrong', 'code' => $this->currentCode()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username')
            ->assertJsonMissingPath('two_factor_required');
    }

    public function test_an_account_without_a_second_step_signs_in_as_before(): void
    {
        $plain = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'force_password_change' => false]);
        $plain->assignRole('Operator');

        $this->postJson('/api/auth/login', ['username' => $plain->username, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
    }

    public function test_the_login_fields_are_validated(): void
    {
        $this->postJson('/api/auth/login', [])->assertStatus(422)->assertJsonValidationErrors(['username', 'password']);
        $this->login(['code' => str_repeat('1', 40)])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_refreshed_token_keeps_the_abilities_it_had(): void
    {
        // A narrowed token (an integration given one job) stays narrowed: a
        // refresh used to hand back an all-powerful one.
        $narrow = $this->user->createToken('integration', ['reports:read'])->plainTextToken;

        $fresh = $this->withHeader('Authorization', "Bearer {$narrow}")->postJson('/api/auth/refresh')
            ->assertOk()->json('data.token');

        $this->assertSame(['reports:read'], PersonalAccessToken::findToken($fresh)->abilities);
        $this->assertNull(PersonalAccessToken::findToken($narrow));
    }
}
