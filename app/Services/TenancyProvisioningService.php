<?php

namespace App\Services;

use App\Exceptions\PropertyDeactivatedException;
use App\Models\DepositPayment;
use App\Models\House;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The single place a Tenancy (and, where needed, its Tenant) gets created —
 * shared by manual "Add Tenant", invitation self-registration, and bulk
 * import, so all three produce the exact same tenant/tenancy shape.
 */
class TenancyProvisioningService
{
    /**
     * Create a Tenancy for an existing Tenant profile — used when a tenant
     * already has an account (or a landlord picks an existing tenant record)
     * and is simply moving into a new/second unit. Preserves tenancy history.
     */
    public function createTenancyForExistingTenant(Tenant $tenant, array $tenancyData): Tenancy
    {
        return $this->createTenancy($tenant, $tenancyData);
    }

    /**
     * Create a brand-new Tenant profile plus its first Tenancy in one step
     * — one transaction, so a PropertyDeactivatedException/
     * CapacityExceededException thrown by createTenancy() rolls the Tenant
     * row back too, rather than leaving an orphan Tenant with no Tenancy at
     * all (the bug this used to have: the Tenant was created unconditionally
     * before the capacity/deactivation check ever ran).
     */
    public function createTenantAndTenancy(array $tenantData, array $tenancyData): Tenancy
    {
        return DB::transaction(function () use ($tenantData, $tenancyData) {
            $tenant = Tenant::create($tenantData);

            return $this->createTenancy($tenant, $tenancyData);
        });
    }

    /**
     * Attach portal login credentials to a Tenant record — the same
     * User+role+link sequence the landlord's manual "Add Tenant" form uses.
     */
    public function createPortalAccount(Tenant $tenant, string $name, string $email, string $password): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ]);
        $user->syncRoles(['tenant']);
        $tenant->update(['user_id' => $user->id]);

        return $user;
    }

    private function createTenancy(Tenant $tenant, array $data): Tenancy
    {
        $house = House::with('block.property')->findOrFail($data['house_id']);
        $property = $house->block->property;
        $landlordId = $property->landlord_id;

        // A deactivated property is excluded from active-capacity counting
        // — starting a new tenancy on one of its units would let a landlord
        // keep renting it out "for free" against their portfolio limit.
        if ($property->status !== 'active') {
            throw new PropertyDeactivatedException();
        }

        return DB::transaction(function () use ($tenant, $data, $landlordId) {
            // Only a NEW occupying tenancy consumes tenancy capacity — the
            // same lock order (User before any other row) and atomic
            // check-and-write pattern as every other capacity-affecting
            // write. A tenancy created with a non-occupying status (e.g.
            // 'pending') doesn't yet count — see
            // LandlordCapacityService::usage()'s Tenancy::OCCUPYING_STATUSES
            // filter — but checking against +1 here is always safe/
            // conservative for whichever status is actually being created.
            User::where('id', $landlordId)->lockForUpdate()->first();
            app(LandlordCapacityService::class)->assertCanAddTenancy($landlordId);

            $tenancy = Tenancy::create([
                'tenant_id' => $tenant->id,
                'house_id' => $data['house_id'],
                'move_in_date' => $data['move_in_date'],
                'lease_end_date' => $data['lease_end_date'] ?? null,
                'notice_period_days' => $data['notice_period_days'] ?? null,
                'monthly_rent' => $data['monthly_rent'],
                'deposit_required' => $data['deposit_required'] ?? 0,
                'rent_due_day' => $data['rent_due_day'],
                'status' => $data['status'] ?? 'active',
            ]);

            if (! empty($data['initial_deposit_paid']) && (float) $data['initial_deposit_paid'] > 0) {
                DepositPayment::create([
                    'tenancy_id' => $tenancy->id,
                    'amount' => $data['initial_deposit_paid'],
                    'payment_date' => $data['move_in_date'],
                    'method' => $data['deposit_method'] ?? 'cash',
                    'recorded_by' => $data['recorded_by'] ?? Auth::id(),
                ]);
            }

            return $tenancy;
        });
    }
}
