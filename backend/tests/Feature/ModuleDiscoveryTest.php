<?php

namespace Tests\Feature;

use App\Services\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Only a directory named after its module is a module (#333). A rollback copy
 * an updater keeps next to it carries the same module.json and used to show up
 * as a second, enabled install of the same module.
 */
class ModuleDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private string $modulesPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->modulesPath = sys_get_temp_dir().'/openmes-module-discovery-'.uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);

        parent::tearDown();
    }

    private function manager(): ModuleManager
    {
        return new class($this->modulesPath) extends ModuleManager
        {
            public function __construct(string $modulesPath)
            {
                parent::__construct();
                $this->modulesPath = $modulesPath;
            }
        };
    }

    private function writeModule(string $directory, string $name, string $version = '1.0.0'): void
    {
        File::ensureDirectoryExists("{$this->modulesPath}/{$directory}");
        File::put("{$this->modulesPath}/{$directory}/module.json", json_encode([
            'name' => $name,
            'display_name' => $name,
            'version' => $version,
        ]));
    }

    public function test_a_backup_copy_of_a_module_is_not_listed_as_a_second_install(): void
    {
        $this->writeModule('Foo', 'Foo', '0.3.5');
        $this->writeModule('Foo.poprzednia-20260930195044', 'Foo', '0.3.4');
        DB::table('system_settings')->updateOrInsert(['key' => 'modules_enabled'], ['value' => json_encode(['Foo'])]);

        $modules = $this->manager()->discover()->values();

        $this->assertCount(1, $modules);
        $this->assertSame('Foo', $modules[0]['directory']);
        $this->assertSame('0.3.5', $modules[0]['version']);
        $this->assertTrue($modules[0]['enabled']);
    }

    public function test_a_stray_directory_is_logged(): void
    {
        Log::spy();
        $this->writeModule('Foo.backup-123', 'Foo');

        $this->assertCount(0, $this->manager()->discover());

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context) => $context === ['directory' => 'Foo.backup-123', 'module' => 'Foo'],
        );
    }

    public function test_modules_in_their_own_directories_are_all_listed(): void
    {
        $this->writeModule('Foo', 'Foo');
        $this->writeModule('Bar', 'Bar');

        $this->assertSame(['Bar', 'Foo'], $this->manager()->discover()->pluck('name')->values()->all());
    }
}
