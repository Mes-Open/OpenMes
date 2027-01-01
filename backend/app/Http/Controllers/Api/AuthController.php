<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApiTokenScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ApiLoginRequest;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        protected AuthService $authService
    ) {}

    /**
     * Login and generate API token.
     */
    public function login(ApiLoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            $request->validated('username'),
            $request->validated('password'),
            $request->validated('code'),
            $request->validated('recovery_code'),
        );

        return response()->json([
            'message' => 'Login successful',
            'data' => $result,
        ]);
    }

    /**
     * Logout and revoke all tokens.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }

    /**
     * Change password.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        $this->authService->changePassword(
            $request->user(),
            $request->input('current_password'),
            $request->input('new_password')
        );

        return response()->json([
            'message' => 'Password changed successfully',
        ]);
    }

    /**
     * Get authenticated user info.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $this->authService->me($request->user());

        // What the calling token may do, so a client (e.g. an MCP server) can
        // offer only the actions that will succeed. Null for session auth.
        $token = $request->user()->currentAccessToken();

        return response()->json([
            'data' => $user,
            'token' => $token instanceof PersonalAccessToken ? [
                'scope' => ApiTokenScope::fromAbilities($token->abilities)->value,
                'abilities' => $token->abilities,
            ] : null,
            // The zone the plant runs on (Settings → System). Timestamps in the
            // API are UTC instants; a client needs this to show them in plant
            // time, and to know which day a plant-local date such as
            // `record_date` belongs to.
            'plant' => [
                'timezone' => (string) config('app.timezone'),
                'utc_offset' => now()->format('P'),
            ],
        ]);
    }

    /**
     * Refresh token (extend expiration).
     */
    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();

        // The new token can do what the old one could, no more: a token handed
        // out for one thing (changing a password) does not widen by refreshing.
        $current = $user->currentAccessToken();
        $abilities = $current instanceof PersonalAccessToken ? (array) $current->abilities : ['*'];

        // Delete old token
        $current?->delete();

        // Create new token
        $tokenTtl = config('openmmes.default_token_ttl_minutes', 15);
        $token = $user->createToken(
            'api-token',
            $abilities,
            now()->addMinutes($tokenTtl)
        )->plainTextToken;

        return response()->json([
            'message' => 'Token refreshed successfully',
            'data' => [
                'token' => $token,
            ],
        ]);
    }
}
