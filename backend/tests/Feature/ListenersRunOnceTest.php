<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Listeners are registered in AppServiceProvider. With Laravel's own discovery
 * on as well, each of them ran twice: every sign-in was logged twice.
 */
class ListenersRunOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_listener_of_the_application_is_registered_twice(): void
    {
        $found = [];
        foreach (Event::getRawListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                $name = is_array($listener) ? implode('@', array_map(fn ($part) => is_object($part) ? $part::class : $part, $listener)) : $listener;
                if (is_string($name) && str_starts_with($name, 'App\\Listeners\\')) {
                    $found[] = $event.' → '.(str_contains($name, '@') ? $name : $name.'@handle');
                }
            }
        }

        $this->assertNotEmpty($found);
        $this->assertSame([], array_keys(array_filter(array_count_values($found), fn (int $times) => $times > 1)));

        // Every listener is still registered.
        foreach (glob(app_path('Listeners/*.php')) as $file) {
            $class = 'App\\Listeners\\'.basename($file, '.php');
            $this->assertNotEmpty(array_filter($found, fn (string $name) => str_contains($name, $class.'@')), "{$class} is not registered");
        }
    }

    public function test_a_sign_out_is_logged_once(): void
    {
        $user = User::factory()->create();

        event(new Logout('web', $user));

        $this->assertSame(1, AuditLog::where('user_id', $user->id)->where('action', 'logout')->count());
    }
}
