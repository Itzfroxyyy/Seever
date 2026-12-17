<?php

namespace DriveBackups\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** The signed-in Panel user for the session-based account routes. */
final class CurrentUser
{
    public static function get(Request $request): mixed
    {
        $user = $request->user();
        if ($user !== null) {
            return $user;
        }

        foreach ([null, 'web', 'sanctum', 'api'] as $guard) {
            try {
                $found = $guard === null ? Auth::user() : Auth::guard($guard)->user();
            } catch (Throwable) {
                continue;
            }

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
