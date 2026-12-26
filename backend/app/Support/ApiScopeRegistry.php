<?php

namespace App\Support;

use App\Enums\ApiScope;
use App\Extension\FilterRegistry;
use App\Services\ModuleManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Every scope an API key can be granted: core's (the ApiScope enum), while the
 * ERP integration module they belong to is on, plus the ones enabled modules
 * register for their own endpoints (#345).
 *
 * A module adds its scopes in its provider's boot():
 *   app(FilterRegistry::class)->addFilter('api.scopes', fn (array $scopes) => $scopes + [
 *       'piecework:payroll:read' => ['label' => __('Piecework: read closed months'), 'description' => __('…')],
 *       'piecework:entries:write' => __('Piecework: register entries'),
 *   ]);
 * and guards its routes with `auth.apikey` and `scope:piecework:payroll:read`.
 *
 * Core scopes cannot be changed or removed, and the `erp:` prefix is core's
 * alone, so a key is never granted more than its label says.
 */
final class ApiScopeRegistry
{
    /** `<module>:<resource>:<action>` */
    private const FORMAT = '/\A[a-z0-9_]+(:[a-z0-9_]+){2}\z/';

    private const RESERVED_PREFIX = 'erp:';

    /**
     * Shape for a scope picker: core scopes first, then the modules'. `group` is
     * the heading a scope is listed under.
     *
     * @return list<array{value: string, label: string, description: string, source: string, module: ?string, group: string}>
     */
    public static function options(): array
    {
        return [...self::coreOptions(), ...self::moduleOptions()];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::options(), 'value');
    }

    /** False for a scope whose module is disabled: a key may still hold it, but it grants nothing. */
    public static function exists(string $scope): bool
    {
        return in_array($scope, self::values(), true);
    }

    /** @return list<array{value: string, label: string, description: string, source: string, module: null, group: string}> */
    private static function coreOptions(): array
    {
        if (! ModuleRegistry::isModuleEnabled('erp')) {
            return [];
        }

        return array_map(
            fn (array $option) => $option + ['source' => 'core', 'module' => null, 'group' => __('ERP integration')],
            ApiScope::options(),
        );
    }

    /** @return list<array{value: string, label: string, description: string, source: string, module: string, group: string}> */
    private static function moduleOptions(): array
    {
        $registry = app(FilterRegistry::class);
        if (! $registry->has('api.scopes')) {
            return [];
        }

        $core = array_column(ApiScope::options(), 'label', 'value');
        // Asked now, not at boot: a worker that has not been reloaded yet still
        // holds the scopes of a module disabled a moment ago.
        $enabled = app(ModuleManager::class)->enabledNames();
        $added = array_diff_key((array) $registry->filter('api.scopes', $core, enabledModules: $enabled), $core);

        $options = [];
        foreach ($added as $scope => $meta) {
            $meta = is_array($meta) ? $meta : ['label' => $meta];
            $label = $meta['label'] ?? null;

            if (! preg_match(self::FORMAT, (string) $scope) || str_starts_with((string) $scope, self::RESERVED_PREFIX)
                || ! is_string($label) || trim($label) === '') {
                Log::warning('Ignored an API scope registered by a module: it needs a label and a name like module:resource:action, outside the reserved erp: prefix.', ['scope' => $scope]);

                continue;
            }

            $module = strstr($scope, ':', true);
            $options[] = [
                'value' => $scope,
                'label' => $label,
                'description' => is_string($meta['description'] ?? null) ? $meta['description'] : '',
                'source' => 'module',
                'module' => $module,
                'group' => __(Str::headline($module)),
            ];
        }

        return $options;
    }
}
