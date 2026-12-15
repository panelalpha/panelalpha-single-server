<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController as FortifyConfirmablePasswordController;

/**
 * POST /api/user/confirm-password – Fortify's confirmation, with a `password`
 * that is not a string refused as a wrong password (422); Fortify types it `?string`.
 */
final class ConfirmablePasswordController extends FortifyConfirmablePasswordController
{
    /**
     * @return Responsable
     */
    public function store(Request $request)
    {
        $password = $request->input('password');
        if ($password !== null && ! is_string($password)) {
            return app(FailedPasswordConfirmationResponse::class);
        }

        return parent::store($request);
    }
}
