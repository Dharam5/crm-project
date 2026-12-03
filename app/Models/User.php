<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Authenticatable
{
    use Notifiable;

    protected $fillable = [
        'org_id',
        'name',
        'city',
        'email',
        'password',
        'role',
        'call_mode',
        'is_super_admin',
        'permissions',
        'invited_at',
        'joined_at',
        'profile_photo_path',
        'password_changed_at',
        'failed_login_count',
        'locked_until',
        'notification_prefs',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_super_admin' => 'boolean',
        'permissions' => 'array',
        'invited_at' => 'datetime',
        'joined_at' => 'datetime',
        'profile_photo_path' => 'string',
        'password_changed_at' => 'datetime',
        'failed_login_count' => 'integer',
        'locked_until' => 'datetime',
        'notification_prefs' => 'array',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function leads()
    {
        return $this->hasMany(Lead::class, 'assigned_to');
    }

    public function assignedSubscriptions(): HasMany
    {
        return $this->hasMany(OrganizationSubscription::class, 'assigned_by');
    }

    public function recordedSubscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'recorded_by');
    }

    public function subscriptionEvents(): HasMany
    {
        return $this->hasMany(OrganizationSubscriptionEvent::class, 'actor_id');
    }

    public function reviewedPackageRequests(): HasMany
    {
        return $this->hasMany(PackageUpgradeRequest::class, 'reviewed_by');
    }

    public function platformAuditLogs(): HasMany
    {
        return $this->hasMany(PlatformAuditLog::class, 'actor_user_id');
    }

    public function effectiveCallMode(): string
    {
        return $this->call_mode ?: ($this->organization?->call_mode ?? 'manual');
    }
}
