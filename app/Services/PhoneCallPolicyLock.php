<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;

class PhoneCallPolicyLock
{
    public function run(int $orgId, string $normalizedPhone, Closure $callback): mixed
    {
        $phoneHash = hash('sha256', $normalizedPhone);
        $lockName = "phone-call-policy:{$orgId}:{$phoneHash}";

        try {
            return Cache::lock($lockName, 120)->block(5, $callback);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            throw new \App\Exceptions\CallPreflightRejectedException(
                'Another call or compliance update is in progress for this phone. Please try again.'
            );
        }
    }
}
