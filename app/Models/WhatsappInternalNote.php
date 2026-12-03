<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class WhatsappInternalNote extends Model { protected $fillable=['org_id','conversation_id','user_id','body']; public function user(){return $this->belongsTo(User::class);} }
