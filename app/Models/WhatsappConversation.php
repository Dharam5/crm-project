<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class WhatsappConversation extends Model {
 protected $fillable=['org_id','lead_id','wa_id','customer_name','status','assigned_to','assigned_user_id','last_message_at','last_customer_message_at','unread_count','ai_enabled','customer_opted_in','opted_in_at'];
 protected $casts=['last_message_at'=>'datetime','last_customer_message_at'=>'datetime','opted_in_at'=>'datetime','ai_enabled'=>'boolean','customer_opted_in'=>'boolean'];
 public function lead(){return $this->belongsTo(Lead::class);} public function assignee(){return $this->belongsTo(User::class,'assigned_user_id');} public function messages(){return $this->hasMany(WhatsappMessage::class,'conversation_id')->orderBy('created_at');} public function notes(){return $this->hasMany(WhatsappInternalNote::class,'conversation_id')->with('user');}
}
