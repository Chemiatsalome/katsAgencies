<?php

namespace App\Services;

use App\Exceptions\CapacityExceededException;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\Tenancy;

/**
 * Centralized portfolio-capacity evaluation and enforcement. The
 * *display* methods (usage/limits/remaining) always compute real numbers,
 * since NOTICE_PERIOD must show future limits/recommendations without
 * enforcing them. The *enforcing* methods (assertCan...) apply the same
 * mode gate FeatureEntitlementService::isRestricted() uses — outside
 * ENFORCED mode they always succeed, since FREE_ACCESS/NOTICE_PERIOD
 * suspend capacity restriction entirely.
 *
 * Every assertCan*() caller is expected to run inside a DB::transaction()
 * with the landlord's own User row already locked (User first, then any
 * other row such as Manager — fixed order to avoid deadlocks) so the
 * capacity check and the resulting write happen atomically.
 */
class LandlordCapacityService
{
    public function __construct(private FeatureEntitlementService $entitlements) {}

    /** @return array{properties: int, units: int, team_seats: int, tenancies: int} */
    public function usage(int $landlordId): array
    {
        return [
            'properties' => Property::where('landlord_id', $landlordId)->where('status', 'active')->count(),
            'units' => House::whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlordId)->where('status', 'active'))->count(),
            'team_seats' => Manager::where('landlord_id', $landlordId)->whereIn('status', ['invited', 'active'])->count(),
            'tenancies' => Tenancy::whereIn('status', Tenancy::OCCUPYING_STATUSES)
                ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlordId))
                ->count(),
        ];
    }

    /** @return array{properties: ?int, units: ?int, team_seats: ?int, tenancies: ?int} null = unlimited */
    public function limits(int $landlordId): array
    {
        $l = $this->entitlements->capacityLimitsFor($landlordId);

        return [
            'properties' => $l['properties_limit'],
            'units' => $l['units_limit'],
            'team_seats' => $l['team_seats_limit'],
            'tenancies' => $l['tenancies_limit'],
        ];
    }

    /** @return array{properties: ?int, units: ?int, team_seats: ?int, tenancies: ?int} null = unlimited, never negative */
    public function remaining(int $landlordId): array
    {
        $usage = $this->usage($landlordId);
        $limits = $this->limits($landlordId);

        $remaining = [];

        foreach ($limits as $key => $limit) {
            $remaining[$key] = $limit === null ? null : max(0, $limit - $usage[$key]);
        }

        return $remaining;
    }

    private function isEnforced(): bool
    {
        return app(SubscriptionService::class)->mode() === SubscriptionService::MODE_ENFORCED;
    }

    public function canAddProperties(int $landlordId, int $additional = 1): bool
    {
        return $this->fits($landlordId, 'properties', $additional);
    }

    public function canAddUnits(int $landlordId, int $additional = 1): bool
    {
        return $this->fits($landlordId, 'units', $additional);
    }

    public function canAddTeamSeat(int $landlordId): bool
    {
        return $this->fits($landlordId, 'team_seats', 1);
    }

    public function canAddTenancy(int $landlordId, int $additional = 1): bool
    {
        return $this->fits($landlordId, 'tenancies', $additional);
    }

    private function fits(int $landlordId, string $key, int $additional): bool
    {
        if (! $this->isEnforced()) {
            return true;
        }

        $limit = $this->limits($landlordId)[$key];

        if ($limit === null) {
            return true;
        }

        return $this->usage($landlordId)[$key] + $additional <= $limit;
    }

    /**
     * Validates the Property Wizard's WHOLE proposed batch (one property
     * plus every unit in it) atomically before any row is written — a
     * partial failure must reject the entire operation, never create some
     * of the batch.
     */
    public function assertCanProvision(int $landlordId, int $additionalProperties, int $additionalUnits): void
    {
        if (! $this->isEnforced()) {
            return;
        }

        $this->assertFits($landlordId, 'properties', $additionalProperties, 'property');
        $this->assertFits($landlordId, 'units', $additionalUnits, 'unit');
    }

    /** A single unit added to an existing property, outside the Wizard's batch path (see app/Livewire/Houses/Form.php). */
    public function assertCanAddUnits(int $landlordId, int $additional = 1): void
    {
        if (! $this->isEnforced()) {
            return;
        }

        $this->assertFits($landlordId, 'units', $additional, 'unit');
    }

    public function assertCanAddManager(int $landlordId): void
    {
        if (! $this->isEnforced()) {
            return;
        }

        $this->assertFits($landlordId, 'team_seats', 1, 'team seat');
    }

    public function assertCanAddTenancy(int $landlordId, int $additional = 1): void
    {
        if (! $this->isEnforced()) {
            return;
        }

        $this->assertFits($landlordId, 'tenancies', $additional, 'tenancy');
    }

    private function assertFits(int $landlordId, string $key, int $additional, string $label): void
    {
        if ($additional <= 0) {
            return;
        }

        $limit = $this->limits($landlordId)[$key];

        if ($limit === null) {
            return;
        }

        $usage = $this->usage($landlordId)[$key];

        if ($usage + $additional > $limit) {
            throw new CapacityExceededException(
                limitType: $key,
                limit: $limit,
                usage: $usage,
                requested: $additional,
                message: "This would exceed your plan's {$label} limit ({$usage}/{$limit} used, {$additional} requested). Upgrade your plan to continue.",
            );
        }
    }
}
