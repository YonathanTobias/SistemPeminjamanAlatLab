<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminIt
{
    /**
     * Handle an incoming request.
     * Only users with role 'admin_it' are permitted.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user() || !$request->user()->isAdminIt()) {
            abort(403, 'Akses ditolak. Halaman ini khusus Administrator IT.');
        }

        return $next($request);
    }
}
