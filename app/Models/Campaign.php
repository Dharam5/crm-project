<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Campaign extends Model { protected $fillable=['org_id','name','status','agent_id','filter_config','schedule_config','stats']; protected $casts=['filter_config'=>'array','schedule_config'=>'array','stats'=>'array']; public function campaignLeads(){return $this->hasMany(CampaignLead::class);} }
