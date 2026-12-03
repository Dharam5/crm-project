<?php
namespace App\Http\Controllers;
use App\Models\{WhatsappConversation,WhatsappMessage,WhatsappInternalNote,User,Lead};
use App\Services\WhatsappCloudService;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
class WhatsappController extends Controller {
 private function org(){ $u=auth()->user(); abort_unless($u && $u->org_id,403,'Select an organization to use WhatsApp.'); return $u->organization; }
 private function assertInboxEntitlement($org): void {
  $entitlements = app(OrganizationEntitlementService::class);
  abort_unless(
   $org &&
   $entitlements->allows($org, 'whatsapp_inbox') &&
   $entitlements->allowsWhatsApp($org),
   403,
   'WhatsApp inbox requires an active Scale or AUTOLEAD PRO subscription and enabled WhatsApp automation.'
  );
 }
 public function index(Request $r){ $org=$this->org(); $this->assertInboxEntitlement($org); $q=WhatsappConversation::where('org_id',$org->id)->with(['lead','assignee'])->withCount('messages'); if($r->filled('q')) $q->where(function($x)use($r){$x->where('customer_name','like','%'.$r->q.'%')->orWhere('wa_id','like','%'.$r->q.'%');}); if($r->filled('status') && in_array($r->status,['open','pending','resolved'],true)) $q->where('status',$r->status); $conversations=$q->orderByDesc('last_message_at')->paginate(30)->withQueryString(); $selected=null; if($r->filled('conversation')) $selected=WhatsappConversation::where('org_id',$org->id)->with(['lead','assignee','messages','notes'])->findOrFail($r->integer('conversation')); $team=User::where('org_id',$org->id)->orderBy('name')->get(); $hasVerifiedConsent=false; if($selected){$hasVerifiedConsent=app(WhatsappPhoneNumberService::class)->hasVerifiedWhatsAppIdConsent((int)$org->id,(string)$selected->wa_id);} return view('whatsapp.index',compact('org','conversations','selected','team','hasVerifiedConsent')); }
 public function send(Request $r, WhatsappCloudService $wa){ $data=$r->validate(['conversation_id'=>'required|integer','body'=>'required|string|max:4000']); $org=$this->org(); $this->assertInboxEntitlement($org); $c=WhatsappConversation::where('org_id',$org->id)->findOrFail($data['conversation_id']); try{$wa->sendText($org,$c,$data['body'],$r->user()->id);}catch(RuntimeException $e){return back()->withErrors($e->getMessage())->withInput();} $c->update(['last_message_at'=>now(),'status'=>'open']); return redirect()->route('whatsapp.index',['conversation'=>$c->id])->with('success','WhatsApp message sent.'); }
 public function sendTemplate(Request $r, WhatsappCloudService $wa){ $data=$r->validate(['conversation_id'=>'required|integer','template_name'=>'required|string|max:255','language'=>'required|string|max:12']); $org=$this->org(); $this->assertInboxEntitlement($org); $c=WhatsappConversation::where('org_id',$org->id)->findOrFail($data['conversation_id']); try{$wa->sendTemplate($org,$c,$data['template_name'],$data['language'],[],$r->user()->id);}catch(RuntimeException $e){return back()->withErrors($e->getMessage());} $c->update(['last_message_at'=>now()]); return back()->with('success','WhatsApp template submitted.'); }
 public function assign(Request $r, int $id){ $data=$r->validate(['assigned_user_id'=>'nullable|integer']); $org=$this->org(); $this->assertInboxEntitlement($org); $c=WhatsappConversation::where('org_id',$org->id)->findOrFail($id); if($data['assigned_user_id']) abort_unless(User::where('org_id',$org->id)->whereKey($data['assigned_user_id'])->exists(),422); $c->update(['assigned_user_id'=>$data['assigned_user_id']]); return back()->with('success','Conversation assignment updated.'); }
 public function note(Request $r,int $id){$data=$r->validate(['body'=>'required|string|max:4000']);$org=$this->org(); $this->assertInboxEntitlement($org);$c=WhatsappConversation::where('org_id',$org->id)->findOrFail($id);WhatsappInternalNote::create(['org_id'=>$org->id,'conversation_id'=>$c->id,'user_id'=>$r->user()->id,'body'=>$data['body']]);return back()->with('success','Internal note added.');}
 public function updateConversation(Request $r,int $id){
  $data=$r->validate(['status'=>'required|in:open,pending,resolved','ai_enabled'=>'nullable|boolean']);
  $org=$this->org();
  $this->assertInboxEntitlement($org);
  $enableAi=(bool)($data['ai_enabled']??false);

  if($enableAi && !app(OrganizationEntitlementService::class)->allows($org,'whatsapp_ai_replies')){
   return back()->withErrors(['ai_enabled'=>'AI-generated WhatsApp replies require the AUTOLEAD PRO package.']);
  }

  $updated=DB::transaction(function()use($org,$id,$data,$enableAi){
   $c=WhatsappConversation::query()
    ->where('org_id',$org->id)
    ->whereKey($id)
    ->lockForUpdate()
    ->firstOrFail();

   if($enableAi){
    $consent=app(WhatsappPhoneNumberService::class)
     ->hasVerifiedWhatsAppIdConsent((int)$org->id,(string)$c->wa_id);

    if(!$c->customer_opted_in || !$consent){
     return false;
    }
   }

   $c->update(['status'=>$data['status'],'ai_enabled'=>$enableAi]);
   return true;
  });

  if(!$updated){
   return back()->withErrors(['ai_enabled'=>'Verified customer WhatsApp consent is required before enabling AI replies.']);
  }

  return back()->with('success','Conversation settings updated.');
 }

 public function recordConsent(Request $r,int $id){
  $org=$this->org(); $this->assertInboxEntitlement($org);
  WhatsappConversation::where('org_id',$org->id)->findOrFail($id);
  return back()->withErrors([
   'consent' => 'Manual consent recording is disabled. Customer permission must be captured through an auditable customer-originated process.'
  ]);
 }

 public function revokeConsent(Request $r,int $id){
  $org=$this->org(); $this->assertInboxEntitlement($org);
  $c=WhatsappConversation::where('org_id',$org->id)->findOrFail($id);
  $timestamp=now();

  DB::transaction(function()use($org,$c,$timestamp){
   $lockedConversation=WhatsappConversation::query()
    ->where('org_id',$org->id)
    ->whereKey($c->id)
    ->lockForUpdate()
    ->firstOrFail();

   $canonicalPhone=app(WhatsappPhoneNumberService::class)
    ->normalizeWhatsAppId((string)$lockedConversation->wa_id);

   $existing=$canonicalPhone !== null && DB::table('whatsapp_consents')
    ->where('org_id',$org->id)
    ->where('phone',$canonicalPhone)
    ->exists();

   if($existing){
    DB::table('whatsapp_consents')
     ->where('org_id',$org->id)
     ->where('phone',$canonicalPhone)
     ->update([
      'status'=>'opted_out',
      'source'=>'manual_revocation',
      'opted_out_at'=>$timestamp,
      'updated_at'=>$timestamp
     ]);
   }elseif($canonicalPhone !== null){
    DB::table('whatsapp_consents')->insert([
     'org_id'=>$org->id,
     'phone'=>$canonicalPhone,
     'status'=>'opted_out',
     'source'=>'manual_revocation',
     'consented_at'=>null,
     'opted_out_at'=>$timestamp,
     'created_at'=>$timestamp,
     'updated_at'=>$timestamp
    ]);
   }

   $lockedConversation->update([
    'customer_opted_in'=>false,
    'opted_in_at'=>null,
    'ai_enabled'=>false
   ]);
  });

  return back()->with('success','WhatsApp consent revoked. Future outbound messages are blocked.');
 }

 public function messages(Request $r,int $id){$org=$this->org(); $this->assertInboxEntitlement($org);$c=WhatsappConversation::where('org_id',$org->id)->findOrFail($id);$after=(int)$r->query('after',0);$items=WhatsappMessage::where('org_id',$org->id)->where('conversation_id',$c->id)->when($after>0,fn($q)=>$q->where('id','>',$after))->orderBy('id')->get(['id','direction','type','body','status','created_at']);$c->update(['unread_count'=>0]);return response()->json(['messages'=>$items]);}
 public function markRead(int $id){$org=$this->org(); $this->assertInboxEntitlement($org);$c=WhatsappConversation::where('org_id',$org->id)->findOrFail($id);$c->update(['unread_count'=>0]);return response()->json(['ok'=>true]);}
 public function configure(Request $r){$u=$r->user();abort_unless(in_array($u->role,['owner','admin'],true),403);$org=$this->org(); $this->assertInboxEntitlement($org);$d=$r->validate(['phone_number_id'=>'nullable|string|max:100','waba_id'=>'nullable|string|max:100','access_token'=>'nullable|string|max:5000','verify_token'=>'nullable|string|max:255','graph_api_version'=>'nullable|string|max:20','ai_enabled'=>'nullable|boolean','ai_api_base_url'=>'nullable|url','ai_api_key'=>'nullable|string|max:5000','ai_model'=>'nullable|string|max:255','ai_system_prompt'=>'nullable|string|max:10000']);$old=$org->whatsapp_config??[];foreach(['access_token','ai_api_key'] as $secret) if(empty($d[$secret])) unset($d[$secret]);unset($old['app_secret']);$org->whatsapp_config=array_merge($old,$d);$org->save();return back()->with('success','WhatsApp integration settings saved securely.');}
}
