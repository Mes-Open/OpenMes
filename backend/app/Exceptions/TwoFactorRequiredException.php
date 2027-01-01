<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * The password was right, but the account signs in with a second step and no
 * code came with it. The client asks for the code and sends the login again
 * with it; no token is issued until then.
 */
class TwoFactorRequiredException extends Exception
{
    public function __construct()
    {
        parent::__construct(__('Enter the 6-digit code from your authenticator app.'));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'two_factor_required' => true,
            'errors' => ['code' => [$this->getMessage()]],
        ], 422);
    }
}
