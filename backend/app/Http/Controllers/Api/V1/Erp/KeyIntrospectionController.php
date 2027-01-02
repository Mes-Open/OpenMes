<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Tenant;
use App\Support\ApiScopeRegistry;
use App\Support\ModuleRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/erp/me` — tells an integration what its own key can do: name,
 * granted and missing scopes, tenant, expiry, the ERP-relevant modules and the
 * app version. Open to any valid key (no scope needed) so a misconfigured
 * integration can diagnose itself.
 *
 * The response is an explicit allowlist: the key's id, prefix, hash and IP
 * allowlist are never serialised.
 */
class KeyIntrospectionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');

        $available = collect(ApiScopeRegistry::options());
        $scopes = $available->pluck('value')->intersect($key->scopes ?? [])->values();
        // Another module's scopes are only for modules this key already works
        // with: which modules are installed is not every integration's business.
        $modules = $available->whereIn('value', $scopes)->pluck('module')->filter();
        $missing = $available
            ->filter(fn (array $scope) => $scope['source'] === 'core' || $modules->contains($scope['module']))
            ->pluck('value')->diff($scopes)->values();
        $tenant = $key->tenant_id !== null ? Tenant::find($key->tenant_id, ['id', 'name']) : null;

        return response()->json([
            'data' => [
                'name' => $key->name,
                'scopes' => $scopes,
                'missing_scopes' => $missing,
                'tenant' => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name] : null,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'modules' => [
                    'erp' => ModuleRegistry::isModuleEnabled('erp'),
                    'warehouse' => ModuleRegistry::isModuleEnabled('warehouse'),
                ],
                'app_version' => config('version.current'),
                // Which build exactly (#248); null when the image was built without git.
                'app_commit' => \App\Support\BuildInfo::get()['commit'],
                'app_built_at' => \App\Support\BuildInfo::get()['built_at'],
            ],
        ]);
    }
}
