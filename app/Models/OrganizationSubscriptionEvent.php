<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationSubscriptionEvent extends Model
{
    protected $fillable = [
        'organization_name_snapshot', 'org_id', 'subscription_id', 'from_package_id',
        'to_package_id', 'event_type', 'billing_cycle',
        'price_snapshot', 'starts_at', 'expires_at',
        'actor_id', 'notes', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'price_snapshot' => 'decimal:2',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'subscription_id');
    }

    public function fromPackage(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPackage::class, 'from_package_id');
    }

    public function toPackage(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPackage::class, 'to_package_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
