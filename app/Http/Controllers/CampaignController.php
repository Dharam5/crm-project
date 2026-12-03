<?php
namespace App\Http\Controllers;
use App\Models\Campaign; use App\Models\Lead; use App\Models\Organization; use App\Models\CrmCall; use App\Services\DograhService; use Illuminate\Http\Request; use Illuminate\Support\Facades\DB;
class CampaignController extends Controller {
 public function index(){ $campaigns=Campaign::where('org_id',auth()->user()->org_id)->withCount('campaignLeads')->latest()->paginate(15); return view('campaigns.index',compact('campaigns')); }
 public function create(){ return view('campaigns.create'); }
 public function store(Request $r){ $d=$r->validate(['name'=>'required|string|max:160','agent_id'=>'nullable|string|max:120','stage'=>'nullable|in:new,contacted,qualified,appointment,proposal,won,lost']); $d['org_id']=$r->user()->org_id; $d['status']='draft'; $d['filter_config']=['stage'=>$d['stage']??'new']; unset($d['stage']); $c=Campaign::create($d); return redirect()->route('campaigns.show',$c)->with('success','Campaign created.'); }
 public function show(Request $r,Campaign $campaign){ $this->tenant($r,$campaign); $campaign->load(['campaignLeads.lead','campaignLeads.call']); return view('campaigns.show',compact('campaign')); }
 public function launch(Request $r,Campaign $campaign,DograhService $dograh){$this->tenant($r,$campaign);return back()->withErrors(['campaign'=>'Bulk AI campaign calling is disabled. AUTOLEADS PRO makes only one initial AI call per new lead. Use the lead record for permitted manual human calls.']);}
 public function pause(Request $r,Campaign $campaign){$this->tenant($r,$campaign);$campaign->update(['status'=>'paused']);return back()->with('success','Campaign paused.');}
 private function tenant(Request $r,Campaign $c):void{abort_unless($c->org_id===$r->user()->org_id || $r->user()->is_super_admin,404);}
}
