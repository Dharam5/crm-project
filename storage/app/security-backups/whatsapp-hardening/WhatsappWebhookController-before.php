<?php
namespace App\Http\Controllers;
use App\Models\{Organization,WhatsappConversation,WhatsappMessage,Lead};
use App\Services\WhatsappCloudService;
use App\Jobs\GenerateWhatsappAiReply;
use Illuminate\Http\Request;
class WhatsappWebhookController extends Controller {
 public function verify(Request $r,string $slug){
  $org=Organization::where('slug',$slug)->where('is_active',true)->firstOrFail();$c=$org->whatsapp_config??[];
  $mode=$r->query->get('hub.mode');$token=$r->query->get('hub.verify_token');$challenge=$r->query->get('hub.challenge');if($mode==='subscribe'&&!empty($c['verify_token'])&&hash_equals((string)$c['verify_token'],(string)$token))return response($challenge,200)->header('Content-Type','text/plain');
  return response('Verification failed',403);
 }
 public function receive(Request $r,string $slug,WhatsappCloudService $wa){
  $org=Organization::where('slug',$slug)->where('is_active',true)->firstOrFail();$raw=$r->getContent();$cfg=$org->whatsapp_config??[];
  if(!$wa->verifySignature($raw,$r->header('X-Hub-Signature-256'),$cfg['app_secret']??null))return response('Invalid signature',401);
  $payload=$r->json()->all();
  foreach($payload['entry']??[] as $entry){
   foreach($entry['changes']??[] as $change){
    $value=$change['value']??[];
    foreach($value['messages']??[] as $m){
     $waId=$m['from']??null;if(!$waId||empty($m['id']))continue;
     $contact=collect($value['contacts']??[])->firstWhere('wa_id',$waId);$name=$contact['profile']['name']??null;
     $digits=substr(preg_replace('/\D/','',$waId),-10);
     $lead=Lead::where('org_id',$org->id)->whereRaw("RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-',''),'(',''),10) = ?",[$digits])->latest()->first();
     $conversation=WhatsappConversation::firstOrCreate(['org_id'=>$org->id,'wa_id'=>$waId],['lead_id'=>$lead?->id,'customer_name'=>$name,'status'=>'open']);
     if(!$conversation->lead_id&&$lead)$conversation->update(['lead_id'=>$lead->id]);
     $type=$m['type']??'unknown';$body=$m[$type]['text']['body']??$m['text']['body']??($m[$type]['caption']??null);$media=$m[$type]['id']??null;
     $created=WhatsappMessage::firstOrCreate(['wamid'=>$m['id']],['org_id'=>$org->id,'conversation_id'=>$conversation->id,'direction'=>'inbound','type'=>$type,'body'=>$body,'media_id'=>$media,'mime_type'=>$m[$type]['mime_type']??null,'file_name'=>$m[$type]['filename']??null,'status'=>'received','raw_payload'=>$m,'sent_at'=>now()]);
     if($created->wasRecentlyCreated){$conversation->update(['customer_name'=>$name?:$conversation->customer_name,'last_message_at'=>now(),'last_customer_message_at'=>now(),'unread_count'=>($conversation->unread_count??0)+1,'status'=>$conversation->status==='resolved'?'open':$conversation->status]);if($conversation->ai_enabled&&$conversation->customer_opted_in)GenerateWhatsappAiReply::dispatch($org->id,$conversation->id);}
    }
    foreach($value['statuses']??[] as $s){
     $msg=WhatsappMessage::where('wamid',$s['id']??'')->where('org_id',$org->id)->first();if(!$msg)continue;
     $status=$s['status']??$msg->status;$fields=['status'=>$status];if($status==='delivered')$fields['delivered_at']=now();if($status==='read')$fields['read_at']=now();if($status==='failed'){$fields['error_code']=$s['errors'][0]['code']??null;$fields['error_message']=$s['errors'][0]['title']??null;}$msg->update($fields);
    }
   }
  }
  return response()->json(['received'=>true]);
 }
}
