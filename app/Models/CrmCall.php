<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmCall extends Model
{
    protected $table = 'calls';

    protected $fillable = [
        'org_id',
        'lead_id',
        'dograh_call_id',
        'direction',
        'status',
        'outcome',
        'duration_sec',
        'recording_url',
        'transcript',
        'ai_summary',
        'gathered_context',
        'cost_usd',
        'initiated_by',
        'post_call_whatsapp_status',
        'post_call_whatsapp_attempted_at',
        'post_call_whatsapp_message_id',
        'post_call_whatsapp_error',
    ];

    protected $casts = [
        'transcript' => 'array',
        'gathered_context' => 'array',
        'cost_usd' => 'decimal:4',
        'post_call_whatsapp_attempted_at' => 'datetime',
    ];

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function campaignEntries()
    {
        return $this->hasMany(CampaignLead::class, 'call_id');
    }

    public function postCallWhatsappMessage()
    {
        return $this->belongsTo(WhatsappMessage::class, 'post_call_whatsapp_message_id');
    }
}
