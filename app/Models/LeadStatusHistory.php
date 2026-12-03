<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadStatusHistory extends Model
{
    protected $fillable = [
        'lead_id', 'org_id', 'changed_by', 'from_status', 'to_status', 'changed_at', 'change_source', 'change_reason', 'conversation_reference',
    ];

    protected $casts = ['changed_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }
}
