<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationServiceControl extends Model
{
    protected $fillable = [
        'org_id', 'organization_enabled',
        'ai_calling_enabled', 'whatsapp_automation_enabled',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_enabled' => 'boolean',
            'ai_calling_enabled' => 'boolean',
            'whatsapp_automation_enabled' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
