<?php

namespace App\Exceptions;

use InvalidArgumentException;
use RuntimeException;

class JourneyPreflightRejectedException extends RuntimeException
{
    public readonly string $disposition;

    public function __construct(
        string $message,
        string $disposition = 'manual_required'
    ) {
        if (!in_array($disposition, [
            'pause',
            'stop',
            'manual_required',
            'rebase',
        ], true)) {
            throw new InvalidArgumentException(
                'Invalid WhatsApp journey preflight disposition.'
            );
        }

        $this->disposition = $disposition;

        parent::__construct($message);
    }
}
