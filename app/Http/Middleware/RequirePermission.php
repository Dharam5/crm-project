<?php
namespace App\Http\Middleware;
use Closure;use Illuminate\Http\Request;use Symfony\Component\HttpFoundation\Response;
class RequirePermission { public function handle(Request $request,Closure $next,string $permission):Response { $u=$request->user();if(!$u)abort(401);if($u->is_super_admin||$u->role==='owner'||$u->role==='admin')return $next($request);$defaults=['member'=>['leads.view','leads.create','leads.edit','calls.view','pipeline.view','reminders.view','whatsapp.view','whatsapp.send']];$permissions=$u->permissions??$defaults[$u->role]??[];abort_unless(in_array($permission,$permissions,true),403,'You do not have permission to perform this action.');return $next($request); } }
