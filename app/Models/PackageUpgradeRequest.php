<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackageUpgradeRequest extends Model
{
    protected $fillable = [
        'organization_name_snapshot', 'org_id', 'requested_package_id', 'requested_by',
        'source', 'status', 'message', 'reviewed_by',
        'reviewed_at', 'admin_notes',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function requestedPackage(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPackage::class, 'requested_package_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
