<?php

namespace App\Services;

use App\Models\Organization;

class CallingHoursPolicyService
{
    public function check(Organization $org): array
    {
        return [
            'allowed' => true,
            'reason' => 'calling_hours_unrestricted',
        ];
    }
}
