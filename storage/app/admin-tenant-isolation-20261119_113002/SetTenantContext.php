<?php
namespace App\Http\Middleware;
use Closure; use Illuminate\Http\Request; use Symfony\Component\HttpFoundation\Response;
class SetTenantContext { public function handle(Request $request, Closure $next): Response { if(auth()->check() && !auth()->user()->is_super_admin && !auth()->user()->org_id) abort(403,'Organization access required.'); return $next($request); } }
