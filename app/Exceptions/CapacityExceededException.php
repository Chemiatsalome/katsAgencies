<?php

namespace App\Exceptions;

use RuntimeException;

class CapacityExceededException extends RuntimeException
{
    public function __construct(
        public readonly string $limitType, // properties | units | team_seats | tenancies
        public readonly int $limit,
        public readonly int $usage,
        public readonly int $requested,
        string $message,
    ) {
        parent::__construct($message);
    }
}
