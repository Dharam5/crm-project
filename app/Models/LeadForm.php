<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class LeadForm extends Model { protected $table='forms'; protected $fillable=['org_id','slug','title','description','status','agent_id','auto_call_delay_sec','fields','submission_count']; protected $casts=['fields'=>'array']; }
