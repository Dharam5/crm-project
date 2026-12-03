<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPackage extends Model
{
    protected $fillable = [
        'slug', 'name', 'description', 'features',
        'monthly_price', 'annual_price', 'currency',
        'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(OrganizationSubscription::class, 'package_id');
    }

    public function upgradeRequests(): HasMany
    {
        return $this->hasMany(PackageUpgradeRequest::class, 'requested_package_id');
    }
}
