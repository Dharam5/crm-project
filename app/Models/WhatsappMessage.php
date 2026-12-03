<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class WhatsappMessage extends Model { protected $fillable=['org_id','conversation_id','wamid','direction','type','body','media_id','media_url','mime_type','file_name','status','template_name','error_code','error_message','raw_payload','sent_at','delivered_at','read_at','sent_by']; protected $casts=['raw_payload'=>'array','sent_at'=>'datetime','delivered_at'=>'datetime','read_at'=>'datetime']; public function conversation(){return $this->belongsTo(WhatsappConversation::class,'conversation_id');} }
