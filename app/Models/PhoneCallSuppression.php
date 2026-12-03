<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhoneCallSuppression extends Model
{
    protected $fillable = [
        'org_id',
        'phone',
        'reason',
        'source',
        'evidence_reference',
        'notes',
        'is_active',
        'suppressed_at',
        'released_at',
        'released_by',
        'release_notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'suppressed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
