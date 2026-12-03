<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Platform administrators have no tenant context and must never enter tenant routes.
        abort_unless(
            $user && !$user->is_super_admin && $user->org_id && $user->organization && $user->organization->is_active,
            403,
            'An active organization account is required.'
        );

        return $next($request);
    }
}