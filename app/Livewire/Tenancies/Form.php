<?php

namespace App\Livewire\Tenancies;

use App\Exceptions\CapacityExceededException;
use App\Exceptions\PropertyDeactivatedException;
use App\Livewire\Concerns\ManagesTenancyTermFields;
use App\Models\Block;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Rules\ValidPhoneNumber;
use App\Services\TenancyProvisioningService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Attributes\Layout;

#[Layout('layouts.admin')]
class Form extends Component
{
    use ManagesTenancyTermFields;

    public ?int $property_id = null;

    public ?int $block_id = null;

    public ?int $house_id = null;

    public ?int $tenant_id = null;

    public bool $newTenant = false;

    public string $new_tenant_name = '';

    public string $new_tenant_business_name = '';

    public string $new_tenant_phone = '';

    public int $new_tenant_payment_due_day = 1;

    public string $move_in_date;

    public string $lease_end_date = '';

    public string $notice_period_days = '';

    public string $monthly_rent = '';

    public string $deposit_required = '';

    public string $initial_deposit_paid = '';

    public string $deposit_method = 'cash';

    public int $rent_due_day = 1;

    public bool $acknowledgeReturningTenant = false;

    // Cross-landlord returning-tenant search — see tenantSearchResults()'s
    // own docblock for why this exists as a deliberate, specific-criterion
    // lookup rather than availableTenants() ever loading the platform's
    // whole tenant directory.
    public string $tenantSearch = '';

    public function mount(): void
    {
        $this->authorize('create', Tenancy::class);
        $this->move_in_date = now()->format('Y-m-d');

        $landlordId = Auth::user()->landlordId();
        $defaultDueDay = $landlordId ? (int) LandlordSetting::get($landlordId, 'default_rent_due_day', 5) : 5;
        $this->rent_due_day = $defaultDueDay;
        $this->new_tenant_payment_due_day = $defaultDueDay;

        if (request()->query('house_id')) {
            $house = House::with('block')->find((int) request()->query('house_id'));
            if ($house) {
                $this->block_id = $house->block_id;
                $this->property_id = $house->block->property_id;
                $this->house_id = $house->id;
                $this->syncRentFromHouse();
            }
        } elseif (request()->query('property_id')) {
            // Arriving from a property dashboard with more than one vacant
            // unit — there's no single right house to preselect, but
            // narrowing straight to this property (instead of a blank
            // "pick any property" dropdown) still saves a step, and the
            // unit dropdown itself is already filtered to vacant units.
            $property = Property::find((int) request()->query('property_id'));
            if ($property) {
                $this->property_id = $property->id;
            }
        }
    }

    public function updatedPropertyId(): void
    {
        $this->block_id = null;
        $this->house_id = null;
    }

    public function updatedBlockId(): void
    {
        $this->house_id = null;
    }

    public function updatedHouseId(): void
    {
        $this->syncRentFromHouse();
    }

    public function updatedTenantId(): void
    {
        $tenant = Tenant::find($this->tenant_id);
        if ($tenant) {
            $this->rent_due_day = $tenant->payment_due_day;
        }

        // A different tenant than whatever history was being acknowledged
        // before — don't let a stale confirmation silently carry over.
        $this->acknowledgeReturningTenant = false;
    }

    /** Picks a tenantSearchResults() match without the landlord needing to copy an id by hand. */
    public function selectSearchedTenant(int $tenantId): void
    {
        $this->tenant_id = $tenantId;
        $this->tenantSearch = '';
        $this->updatedTenantId();
    }

    /**
     * Any tenancy this tenant has ever had, active or ended — flagged so the
     * landlord gets a chance to confirm this is intentional (e.g. re-adding
     * someone whose previous tenancy already ended) rather than a duplicate
     * pick. Tenant has no landlord_id (shared identity across landlords is
     * intentional — see TenancyProvisioningService/the "returning tenant"
     * flow itself), but that never meant a DIFFERENT landlord's property
     * name, address, dates and status belonged on screen just because the
     * same person is being picked. Each row is flagged is_own_history so
     * the view can show full detail only for this viewing landlord's own
     * tenancies and a bare count for anyone else's — the warning still
     * fires either way, so legitimate reuse is unaffected.
     */
    private function returningTenantHistory(): \Illuminate\Support\Collection
    {
        if ($this->newTenant || ! $this->tenant_id) {
            return collect();
        }

        $landlordId = Auth::user()->landlordId();

        return Tenant::find($this->tenant_id)?->tenancies()->with('house.block.property')->latest('move_in_date')->get()
            ->map(function (Tenancy $tenancy) use ($landlordId) {
                $tenancy->is_own_history = $landlordId !== null && $tenancy->house?->block?->property?->landlord_id === $landlordId;

                return $tenancy;
            }) ?? collect();
    }

    private function syncRentFromHouse(): void
    {
        $house = House::find($this->house_id);
        if ($house) {
            $this->monthly_rent = (string) $house->monthly_rent;
            $this->deposit_required = (string) $house->deposit_amount;
            $this->recalculateDepositFromOption();
        }
    }

    public function save(): void
    {
        $rules = [
            'property_id' => ['required', 'exists:properties,id'],
            'block_id' => ['required', 'exists:blocks,id'],
            'house_id' => ['required', 'exists:houses,id'],
            'move_in_date' => ['required', 'date'],
            'lease_end_date' => ['nullable', 'date', 'after:move_in_date'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'monthly_rent' => ['required', 'numeric', 'min:0'],
            'deposit_required' => ['required', 'numeric', 'min:0'],
            'initial_deposit_paid' => ['nullable', 'numeric', 'min:0'],
            'rent_due_day' => ['required', 'integer', 'min:1', 'max:31'],
        ];

        if ($this->newTenant) {
            $rules['new_tenant_name'] = ['required', 'string', 'max:255'];
            $rules['new_tenant_business_name'] = ['nullable', 'string', 'max:255'];
            // Phase 10: same rule as Tenant\Profile/Tenants\Form — Kenya-only,
            // since this creates a Tenant with no country context of its own.
            $rules['new_tenant_phone'] = ['required', 'string', 'max:32', new ValidPhoneNumber('KE')];
            $rules['new_tenant_payment_due_day'] = ['required', 'integer', 'min:1', 'max:31'];
        } else {
            $rules['tenant_id'] = ['required', 'exists:tenants,id'];
        }

        $this->validate($rules);

        // Re-checked server-side, same reasoning as the unpaid-balance
        // checkbox elsewhere — a landlord picking a tenant who already has
        // tenancy history (e.g. one that was ended and is now being added
        // again) should see that before it's too late to reconsider.
        if ($this->returningTenantHistory()->isNotEmpty() && ! $this->acknowledgeReturningTenant) {
            $this->addError('acknowledgeReturningTenant', 'This tenant has prior tenancy history — check the box below to confirm you want to add them again.');

            return;
        }

        $house = House::findOrFail($this->house_id);
        $this->authorize('update', $house);

        if ($house->status !== 'vacant') {
            $this->addError('house_id', 'This unit is no longer vacant — pick another one.');

            return;
        }

        // Checked against the actual Tenancy rows, not just the house's own
        // status flag — that flag is supposed to track this already, but
        // trusting it alone is exactly how two tenancies ended up active on
        // the same unit at once in the first place. A unit genuinely can't
        // have two occupants at the same time, so this is a hard stop, not
        // another confirmation checkbox.
        if (Tenancy::where('house_id', $house->id)->whereIn('status', Tenancy::OCCUPYING_STATUSES)->exists()) {
            $this->addError('house_id', 'This unit already has an active tenancy on record — end that one first before adding a new tenant here.');

            return;
        }

        $tenancyData = [
            'house_id' => $house->id,
            'move_in_date' => $this->move_in_date,
            'lease_end_date' => $this->lease_end_date ?: null,
            'notice_period_days' => $this->notice_period_days !== '' ? (int) $this->notice_period_days : null,
            'monthly_rent' => $this->monthly_rent,
            'deposit_required' => $this->deposit_required,
            'rent_due_day' => $this->rent_due_day,
            'initial_deposit_paid' => $this->initial_deposit_paid,
            'deposit_method' => $this->deposit_method,
        ];

        $provisioning = app(TenancyProvisioningService::class);

        try {
            if ($this->newTenant) {
                $tenancy = $provisioning->createTenantAndTenancy([
                    'name' => $this->new_tenant_name,
                    'business_name' => $this->new_tenant_business_name ?: null,
                    'phone' => $this->new_tenant_phone,
                    'payment_due_day' => $this->new_tenant_payment_due_day,
                ], $tenancyData);
            } else {
                $tenant = Tenant::findOrFail($this->tenant_id);
                $tenancy = $provisioning->createTenancyForExistingTenant($tenant, $tenancyData);
            }
        } catch (CapacityExceededException|PropertyDeactivatedException $e) {
            $this->addError('house_id', $e->getMessage());

            return;
        }

        // The "just created" signal travels as a query param on the
        // destination URL, not a session flash — Livewire's component
        // update requests run with middleware (including session
        // persistence) disabled, so a flash set here is not reliably
        // readable even on the very next real page load. A query param has
        // no such dependency.
        //
        // Not a Livewire navigate:true redirect either — that always
        // *pushes* a new history entry, leaving this now-completed form as
        // the entry right before the tenancy page. The browser's own Back
        // button (not just an in-page link) would then reopen a stale,
        // already-submitted form. Dispatching this and replacing the URL
        // client-side (see form.blade.php) instead collapses this form's
        // history entry into the tenancy page, so Back skips straight past
        // it.
        $this->dispatch('tenancy-created', url: route('manage.tenancies.show', ['tenancy' => $tenancy, 'created' => 1]));
    }

    public function render()
    {
        $user = Auth::user();

        $properties = Property::accessibleBy($user)->orderBy('name')->get(['id', 'name']);

        $blocks = collect();
        if ($this->property_id) {
            $blocks = Block::where('property_id', $this->property_id)->accessibleBy($user)->orderBy('name')->get(['id', 'name']);
        }

        $housesQuery = House::vacant()->with('block.property')->accessibleBy($user);
        if ($this->block_id) {
            $housesQuery->where('block_id', $this->block_id);
        } elseif ($this->property_id) {
            $housesQuery->whereHas('block', fn ($q) => $q->where('property_id', $this->property_id));
        }

        return view('livewire.tenancies.form', [
            'properties' => $properties,
            'blocks' => $blocks,
            'availableHouses' => $housesQuery->get(),
            // Security audit follow-up, SA-8: this used to be
            // Tenant::orderBy('name')->get() — every tenant on the whole
            // platform, name and phone, loaded unconditionally. Defaults to
            // this landlord's own known tenants; a cross-landlord returning
            // tenant is now only reachable through tenantSearchResults()'s
            // own deliberate, specific-criterion lookup below.
            'availableTenants' => $this->availableTenants($user),
            'tenantSearchResults' => $this->tenantSearchResults(),
            'returningTenantHistory' => $this->returningTenantHistory(),
            'depositPresetOptions' => $this->depositPresetOptions(),
        ]);
    }

    /**
     * The landlord's own known tenants, plus — only if one is already
     * selected via tenantSearchResults() — that single cross-landlord
     * tenant's name/phone, so the <select> below reflects the selection
     * instead of appearing blank. Never adds anyone who isn't already the
     * active selection.
     */
    private function availableTenants(\App\Models\User $user): \Illuminate\Support\Collection
    {
        $tenants = Tenant::accessibleBy($user)->orderBy('name')->get();

        if ($this->tenant_id && ! $tenants->contains('id', $this->tenant_id)) {
            $selected = Tenant::select(['id', 'name', 'phone'])->find($this->tenant_id);

            if ($selected) {
                $tenants->push($selected);
            }
        }

        return $tenants;
    }

    /**
     * A deliberate, specific-criterion lookup for the one legitimate case
     * availableTenants() above no longer covers: a genuinely returning
     * tenant whose only prior relationship was with a *different* landlord.
     * Requires a near-complete phone number or an exact email — short/
     * partial input returns nothing, so this can never be used to browse
     * or enumerate the platform's tenant directory the way the old
     * unconditional query could. Results carry only name + phone, the
     * minimum needed to confirm "is this the right person" — no tenancy,
     * property, rent or deposit data (that stays behind
     * returningTenantHistory()'s own is_own_history gate once a result is
     * actually selected).
     *
     * @return \Illuminate\Support\Collection<int, Tenant>
     */
    private function tenantSearchResults(): \Illuminate\Support\Collection
    {
        $term = trim($this->tenantSearch);

        if ($term === '') {
            return collect();
        }

        $query = Tenant::query()->select(['id', 'name', 'phone']);

        if (str_contains($term, '@')) {
            if (! filter_var($term, FILTER_VALIDATE_EMAIL)) {
                return collect();
            }

            $query->where('email', $term);
        } else {
            $digits = preg_replace('/\D+/', '', $term);

            // Kenyan numbers are 9-10 significant digits — anything
            // shorter is treated as "not specific enough" rather than a
            // wildcard substring search.
            if (strlen($digits) < 9) {
                return collect();
            }

            $query->where('phone', 'like', '%'.$digits.'%');
        }

        return $query->orderBy('name')->limit(5)->get();
    }
}
