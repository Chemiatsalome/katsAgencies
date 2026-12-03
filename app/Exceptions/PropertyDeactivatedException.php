<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a write that would continue active rental operations on a
 * deactivated Property is attempted — e.g. starting a new tenancy on one of
 * its units. Deactivated properties are excluded from
 * LandlordCapacityService's active-only capacity count, so left unchecked
 * this would let a landlord keep renting a property "for free" against
 * their portfolio limit.
 */
class PropertyDeactivatedException extends RuntimeException
{
    public function __construct(string $message = 'This property is deactivated and cannot accept new tenancies.')
    {
        parent::__construct($message);
    }
}
