<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registration is only for creating the panel's first user.
 * Later users are added with `php artisan panel:user`.
 */
class EnsureRegistrationIsOpen
{
    public static function isOpen(): bool
    {
        return ! User::query()->exists();
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('register', 'register.store') && ! self::isOpen()) {
            abort(404);
        }

        return $next($request);
    }
}
