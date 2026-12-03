<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CampaignLead extends Model { protected $fillable=['campaign_id','lead_id','status','call_id']; public function lead(){return $this->belongsTo(Lead::class);} public function call(){return $this->belongsTo(CrmCall::class);} }
