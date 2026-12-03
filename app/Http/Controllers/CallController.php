<?php
namespace App\Http\Controllers;
use App\Models\CrmCall; use Illuminate\Http\Request;
class CallController extends Controller {
 public function index(Request $r){$q=CrmCall::with('lead')->where('org_id',$r->user()->org_id)->latest(); if($r->filled('status'))$q->where('status',$r->status); if($r->filled('initiated_by'))$q->where('initiated_by',$r->initiated_by); return view('calls.index',['calls'=>$q->paginate(25)->withQueryString()]);}
 public function show(Request $r,CrmCall $call){abort_unless($call->org_id===$r->user()->org_id,404);$call->load('lead');return view('calls.show',compact('call'));}
}
