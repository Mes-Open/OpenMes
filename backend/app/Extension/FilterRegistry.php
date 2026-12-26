<?php

namespace App\Extension;

use Illuminate\Support\Facades\Log;

/**
 * Filter hooks — let a module extend a value the application computed.
 *
 * Several registries in this application are hardcoded `const` arrays: the tab
 * matrix, the optional-module list, the soft-delete model list, the example
 * datasets. They are constants on purpose — they are contracts the migrations,
 * the seeders and the access matrix all read. A filter keeps them constants and
 * still lets an installed module add to them, without changing their shape.
 *
 * Registered as a singleton, like HookRegistry: a module adds its filters once,
 * in its provider's boot(), which under Octane runs once per worker. A worker
 * therefore keeps the filters of a module disabled since; see contributions().
 *
 * Usage in a module ServiceProvider::boot():
 *   app(FilterRegistry::class)->addFilter('tabs.registry', fn ($tabs) => $tabs + [
 *       'example' => ['label' => 'Example', 'prefixes' => ['/admin/example']],
 *   ]);
 *
 * And at the definition site:
 *   public static function all(): array
 *   {
 *       return app(FilterRegistry::class)->filter('tabs.registry', self::TABS);
 *   }
 */
class FilterRegistry
{
    /** @var array<string, list<array{order: int, fn: callable, module: ?string}>> */
    private array $filters = [];

    /** The module whose provider is running right now; owns the filters it adds. */
    private ?string $registering = null;

    /** @var array<string, true> problems already logged */
    private array $told = [];

    /**
     * Transform a named value whenever the application computes it.
     *
     * The callback receives the current value and the context, and returns the
     * new value. A callback that returns null is ignored rather than trusted —
     * a filter that accidentally drops the whole tab matrix would lock every
     * user out of the application.
     *
     * @param  callable(mixed, array<string, mixed>): mixed  $fn
     * @param  int  $order  Sort weight — lower runs first
     */
    public function addFilter(string $name, callable $fn, int $order = 50): void
    {
        $this->filters[$name][] = ['order' => $order, 'fn' => $fn, 'module' => $this->registering];
    }

    /** Run a module's provider, recording the filters it adds as that module's. */
    public function registeringFor(string $module, callable $register): void
    {
        $previous = $this->registering;
        $this->registering = $module;

        try {
            $register();
        } finally {
            $this->registering = $previous;
        }
    }

    public function has(string $name): bool
    {
        return ! empty($this->filters[$name]);
    }

    /**
     * Run a value through its filters. With none registered the value is
     * returned untouched — that is the community path, and it must stay free.
     *
     * @param  array<string, mixed>  $context
     */
    public function filter(string $name, mixed $value, array $context = []): mixed
    {
        if (! $this->has($name)) {
            return $value;
        }

        foreach ($this->sorted($name) as $filter) {
            $result = ($filter['fn'])($value, $context);

            if ($result !== null) {
                $value = $result;
            }
        }

        return $value;
    }

    /**
     * What each module answers on its own, for a value that grants access.
     *
     * Unlike filter(), every callback receives the same `$value`, so a module
     * cannot change or drop what another one contributed; the answers come with
     * the name of the module that gave them. Only modules in `$enabledModules`
     * are asked: a worker not reloaded yet still holds the filters of a module
     * disabled a moment ago. A filter with no known module is not asked either,
     * and a callback that throws costs that module alone, as in
     * ModuleProviderGuard.
     *
     * @param  list<string>  $enabledModules
     * @return list<array{module: string, value: mixed}>
     */
    public function contributions(string $name, mixed $value, array $enabledModules): array
    {
        $answers = [];

        foreach ($this->has($name) ? $this->sorted($name) : [] as $filter) {
            $module = $filter['module'];

            if ($module === null) {
                $this->once("{$name}:unowned", fn () => Log::warning('Ignored a filter that was not added in a module provider\'s register() or boot().', ['filter' => $name]));

                continue;
            }

            if (! in_array($module, $enabledModules, true)) {
                continue;
            }

            try {
                $answers[] = ['module' => $module, 'value' => ($filter['fn'])($value, [])];
            } catch (\Throwable $e) {
                $this->once("{$name}:{$module}", fn () => report($e));
            }
        }

        return $answers;
    }

    /** Once per worker: these values are computed on every request, a broken module must not flood the log. */
    private function once(string $problem, callable $tell): void
    {
        if (! isset($this->told[$problem])) {
            $this->told[$problem] = true;
            $tell();
        }
    }

    /** @return list<array{order: int, fn: callable, module: ?string}> */
    private function sorted(string $name): array
    {
        $filters = $this->filters[$name];
        usort($filters, fn ($a, $b) => $a['order'] <=> $b['order']);

        return $filters;
    }
}
