<?php

namespace Tests\Feature\Support;

use App\Models\User;
use App\Support\BuildInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Which build is running (#248): the commit and build date the Docker build
 * records next to the version, shown beside it when they are known.
 */
class BuildInfoTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = '8f90f8206d7f5b2b33668bbed99cc72866777d0a';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/build-info-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['version.build_info_path' => $this->dir.'/build-info.json']);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function writeInfo(array $info): void
    {
        file_put_contents($this->dir.'/build-info.json', json_encode($info));
    }

    /** Run the Docker build's script against a .git directory laid out by $files. */
    private function script(array $files): array
    {
        foreach ($files as $path => $contents) {
            @mkdir(dirname($this->dir.'/.git/'.$path), 0777, true);
            file_put_contents($this->dir.'/.git/'.$path, $contents);
        }
        $process = new Process(['php', base_path('scripts/write-build-info.php'), $this->dir.'/.git', $this->dir.'/out.json']);
        $process->mustRun();

        return json_decode(file_get_contents($this->dir.'/out.json'), true);
    }

    public function test_the_script_reads_the_commit_from_a_branch_a_packed_ref_and_a_detached_head(): void
    {
        $branch = $this->script(['HEAD' => "ref: refs/heads/develop\n", 'refs/heads/develop' => self::SHA."\n"]);
        $this->assertSame(self::SHA, $branch['commit']);
        $this->assertSame(config('version.current'), $branch['version']);
        $this->assertNotFalse(strtotime($branch['built_at']));

        $packed = $this->script(['HEAD' => "ref: refs/heads/main\n", 'packed-refs' => "# pack-refs with: peeled\n".self::SHA." refs/heads/main\n"]);
        $this->assertSame(self::SHA, $packed['commit']);

        $detached = $this->script(['HEAD' => self::SHA."\n"]);
        $this->assertSame(self::SHA, $detached['commit']);
    }

    public function test_without_a_git_directory_the_script_records_only_the_date(): void
    {
        $process = new Process(['php', base_path('scripts/write-build-info.php'), $this->dir.'/missing/.git', $this->dir.'/out.json']);
        $process->mustRun();
        $info = json_decode(file_get_contents($this->dir.'/out.json'), true);

        $this->assertNull($info['commit']);
        $this->assertNotFalse(strtotime($info['built_at']));
    }

    public function test_the_recorded_build_is_read_for_the_running_version(): void
    {
        $this->writeInfo(['version' => config('version.current'), 'commit' => self::SHA, 'built_at' => '2026-12-11T15:34:33Z']);

        $this->assertSame(['commit' => self::SHA, 'built_at' => '2026-12-11T15:34:33Z'], BuildInfo::get());
    }

    public function test_no_file_says_nothing(): void
    {
        $this->assertSame(['commit' => null, 'built_at' => null], BuildInfo::get());
    }

    public function test_a_build_of_another_version_says_nothing(): void
    {
        $this->writeInfo(['version' => 'v0.0.1', 'commit' => self::SHA, 'built_at' => '2026-12-11T15:34:33Z']);

        $this->assertSame(['commit' => null, 'built_at' => null], BuildInfo::get());
    }

    public function test_after_an_update_the_build_is_forgotten(): void
    {
        $this->writeInfo(['version' => config('version.current'), 'commit' => self::SHA, 'built_at' => '2026-12-11T15:34:33Z']);
        $this->assertSame(self::SHA, BuildInfo::get()['commit']);

        BuildInfo::forget();
        Once::flush(); // the next request

        $this->assertFileDoesNotExist($this->dir.'/build-info.json');
        $this->assertSame(['commit' => null, 'built_at' => null], BuildInfo::get());
    }

    public function test_a_build_without_git_shows_the_date_but_no_commit(): void
    {
        $this->writeInfo(['version' => config('version.current'), 'commit' => null, 'built_at' => '2026-12-11T15:34:33Z']);

        $this->assertSame(['commit' => null, 'built_at' => '2026-12-11T15:34:33Z'], BuildInfo::get());
    }

    public function test_signed_in_users_get_the_build_and_visitors_do_not(): void
    {
        $this->writeInfo(['version' => config('version.current'), 'commit' => self::SHA, 'built_at' => '2026-12-11T15:34:33Z']);
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->get('/settings/system')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('appBuild.commit', self::SHA)->where('appBuild.built_at', '2026-12-11T15:34:33Z'));

        auth()->logout();
        $this->get('/login')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('appBuild', null));
    }
}
