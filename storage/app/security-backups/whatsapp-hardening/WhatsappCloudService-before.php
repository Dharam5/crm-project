<?php
namespace App\Services;
use App\Models\{Organization,WhatsappConversation,WhatsappMessage};
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
class WhatsappCloudService {
 private function config(Organization $org): array { return $org->whatsapp_config ?? []; }
 private function endpoint(Organization $org, string $phoneId): string { $c=$this->config($org); $version=trim($c['graph_api_version']??'v23.0','/'); return 'https://graph.facebook.com/'.$version.'/'.$phoneId.'/messages'; }
 public function sendText(Organization $org, WhatsappConversation $conversation, string $text, ?int $userId=null): WhatsappMessage {
  $c=$this->config($org); $this->assertConfigured($c);
  if(!$conversation->last_customer_message_at || $conversation->last_customer_message_at->lt(now()->subHours(24))) throw new RuntimeException('The 24-hour customer service window is closed. Send an approved template instead.');
  $response=Http::withToken($c['access_token'])->acceptJson()->post($this->endpoint($org,$c['phone_number_id']),['messaging_product'=>'whatsapp','recipient_type'=>'individual','to'=>$conversation->wa_id,'type'=>'text','text'=>['preview_url'=>false,'body'=>$text]]);
  if(!$response->successful()) throw new RuntimeException('WhatsApp API error: '.($response->json('error.message')??$response->body()));
  $wamid=$response->json('messages.0.id'); return WhatsappMessage::create(['org_id'=>$org->id,'conversation_id'=>$conversation->id,'wamid'=>$wamid,'direction'=>'outbound','type'=>'text','body'=>$text,'status'=>'sent','sent_at'=>now(),'sent_by'=>$userId,'raw_payload'=>$response->json()]);
 }
 public function sendTemplate(Organization $org, WhatsappConversation $conversation, string $name, string $language='en', array $components=[], ?int $userId=null): WhatsappMessage {
  $c=$this->config($org); $this->assertConfigured($c); if(!$conversation->customer_opted_in) throw new RuntimeException('Customer WhatsApp opt-in is not recorded.');
  $payload=['messaging_product'=>'whatsapp','to'=>$conversation->wa_id,'type'=>'template','template'=>['name'=>$name,'language'=>['code'=>$language]]]; if($components) $payload['template']['components']=$components;
  $response=Http::withToken($c['access_token'])->acceptJson()->post($this->endpoint($org,$c['phone_number_id']),$payload);
  if(!$response->successful()) throw new RuntimeException('WhatsApp API error: '.($response->json('error.message')??$response->body()));
  return WhatsappMessage::create(['org_id'=>$org->id,'conversation_id'=>$conversation->id,'wamid'=>$response->json('messages.0.id'),'direction'=>'outbound','type'=>'template','template_name'=>$name,'status'=>'sent','sent_at'=>now(),'sent_by'=>$userId,'raw_payload'=>$response->json()]);
 }
 private function assertConfigured(array $c): void { foreach(['access_token','phone_number_id'] as $key) if(empty($c[$key])) throw new RuntimeException('WhatsApp Cloud API credentials are not configured yet.'); }
 public function verifySignature(string $raw, ?string $signature, ?string $secret): bool { if(!$secret || !$signature || !Str::startsWith($signature,'sha256=')) return false; return hash_equals('sha256='.hash_hmac('sha256',$raw,$secret),$signature); }
}
