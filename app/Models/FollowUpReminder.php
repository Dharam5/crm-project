<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class FollowUpReminder extends Model { protected $fillable=['org_id','lead_id','user_id','due_at','sent_at','channel']; protected $casts=['due_at'=>'datetime','sent_at'=>'datetime']; }
