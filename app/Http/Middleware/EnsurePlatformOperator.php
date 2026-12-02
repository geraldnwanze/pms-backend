<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `platform` — only a platform operator may pass: someone who runs the service itself and belongs to no customer. A customer's own
 * administrators, superadmin included, never can.
 */
class EnsurePlatformOperator
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isPlatformOperator(), 403, 'This is for the people who run the service.');

        return $next($request);
    }
}
