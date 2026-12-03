<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
class CallModeController extends Controller {
 public function show(Request $r){$u=$r->user();$org=$u->organization;return response()->json(['orgMode'=>$org?->call_mode ?? 'manual','userOverride'=>$u->call_mode,'effective'=>$u->effectiveCallMode()]);}
 public function updateOrg(Request $r){$u=$r->user();abort_unless(in_array($u->role,['owner','admin'],true),403);$org=$u->organization;abort_unless($org && $org->is_active,403);$data=$r->validate(['mode'=>'required|in:auto,manual']);$org->update(['call_mode'=>$data['mode']]);return back()->with('success','Organization call mode updated.');}
 public function updateUser(Request $r){$data=$r->validate(['mode'=>'nullable|in:auto,manual']);$r->user()->update(['call_mode'=>$data['mode'] ?? null]);return back()->with('success','Your call mode updated.');}
}
