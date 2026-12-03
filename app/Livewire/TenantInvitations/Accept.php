<?php

namespace App\Livewire\TenantInvitations;

use App\Exceptions\CapacityExceededException;
use App\Exceptions\PropertyDeactivatedException;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Rules\ValidPhoneNumber;
use App\Services\InvitationCommunicationService;
use App\Services\NotificationService;
use App\Services\TenancyProvisioningService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.guest')]
class Accept extends Component
{
    public TenantInvitation $invitation;

    public bool $wantsToLogIn = false;

    // New-account registration fields
    public string $name = '';

    public string $business_name = '';

    public string $phone = '';

    public string $email = '';

    public string $id_number = '';

    public string $emergency_contact_name = '';

    public string $emergency_contact_phone = '';

    public string $password = '';

    public string $password_confirmation = '';

    // Existing-account login fields
    public string $login_email = '';

    public string $login_password = '';

    public function mount(string $token): void
    {
        $this->invitation = TenantInvitation::with('house.block.property', 'existingTenant')
            ->where('token', $token)
            ->firstOrFail();

        $this->invitation->markOpened();
    }

    public function switchToLogin(): void
    {
        $this->wantsToLogIn = true;
        $this->resetErrorBag();
    }

    public function switchToRegister(): void
    {
        $this->wantsToLogIn = false;
        $this->resetErrorBag();
    }

    public function acceptAsCurrentTenant(): void
    {
        if (! $this->guardUsable()) {
            return;
        }

        $user = Auth::user();

        if (! $user || ! $user->hasRole('tenant') || ! $user->tenant) {
            return;
        }

        $this->completeWithTenant($user->tenant);
    }

    public function logInAndAccept(): void
    {
        if (! $this->guardUsable()) {
            return;
        }

        $this->validate([
            'login_email' => ['required', 'email'],
            'login_password' => ['required', 'string'],
        ]);

        if (! Auth::attempt(['email' => $this->login_email, 'password' => $this->login_password])) {
            $this->addError('login_email', 'Those credentials do not match an existing account.');

            return;
        }

        $user = Auth::user();

        if (! $user->hasRole('tenant') || ! $user->tenant) {
            Auth::logout();
            $this->addError('login_email', 'This account is not a tenant account.');

            return;
        }

        $this->completeWithTenant($user->tenant);
    }

    public function register(): void
    {
        if (! $this->guardUsable()) {
            return;
        }

        // The invitation has no country field of its own — the tenant is
        // moving into a specific property, so that property's landlord's
        // own registered country is the only sensible context to validate
        // against (falling back to Kenya if that's somehow unset).
        $countryCode = $this->invitation->house?->block?->property?->landlord?->country_code ?? 'KE';

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'business_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32', new ValidPhoneNumber($countryCode)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'id_number' => ['nullable', 'string', 'max:64'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $provisioning = app(TenancyProvisioningService::class);

        $tenant = Tenant::create([
            'name' => $this->name,
            'business_name' => $this->business_name ?: null,
            'phone' => $this->phone,
            'email' => $this->email,
            'id_number' => $this->id_number ?: null,
            'emergency_contact_name' => $this->emergency_contact_name ?: null,
            'emergency_contact_phone' => $this->emergency_contact_phone ?: null,
            'payment_due_day' => $this->invitation->rent_due_day,
        ]);

        $user = $provisioning->createPortalAccount($tenant, $this->name, $this->email, $this->password);

        Auth::login($user);

        $this->completeWithTenant($tenant->fresh());
    }

    private function guardUsable(): bool
    {
        $this->invitation->refresh();

        if (! $this->invitation->isUsable()) {
            $this->addError('name', 'This invitation is no longer available.');

            return false;
        }

        return true;
    }

    /**
     * Security audit finding: the usability check (pending/opened, not
     * expired) and the final status='completed' update weren't atomic —
     * two concurrent submissions of the same invitation link (a double-
     * click, or a deliberate race) could both pass guardUsable() before
     * either had written 'completed', each creating its own Tenancy (and
     * DepositPayment, if an initial deposit was recorded on the
     * invitation). Locking the row for the whole operation, the same
     * pattern MpesaCallbackController already uses for the equivalent
     * M-Pesa-callback race, makes the second concurrent request see the
     * first one's completed status and stop before creating anything.
     */
    private function completeWithTenant(Tenant $tenant): void
    {
        try {
            $tenancy = $this->createTenancyForInvitation($tenant);
        } catch (CapacityExceededException|PropertyDeactivatedException $e) {
            $this->invitation->refresh();
            $this->addError('name', $e->getMessage());

            return;
        }

        $this->invitation->refresh();

        if (! $tenancy) {
            $this->addError('name', 'This invitation is no longer available.');

            return;
        }

        $this->notifyAndRedirect($tenant, $tenancy);
    }

    private function createTenancyForInvitation(Tenant $tenant): ?Tenancy
    {
        return DB::transaction(function () use ($tenant) {
            $locked = TenantInvitation::where('id', $this->invitation->id)->lockForUpdate()->first();

            if (! $locked || ! $locked->isUsable()) {
                return null;
            }

            $provisioning = app(TenancyProvisioningService::class);

            $tenancy = $provisioning->createTenancyForExistingTenant($tenant, [
                'house_id' => $locked->house_id,
                'move_in_date' => $locked->move_in_date,
                'lease_end_date' => $locked->lease_end_date,
                'notice_period_days' => $locked->notice_period_days,
                'monthly_rent' => $locked->monthly_rent,
                'deposit_required' => $locked->deposit_required,
                'initial_deposit_paid' => $locked->initial_deposit_paid,
                'deposit_method' => $locked->deposit_method,
                // Whoever is authenticated at this exact moment is the tenant
                // themselves (they just logged in or registered) — the deposit
                // was collected by the landlord who created the invitation,
                // before the tenant ever had an account, so that's who this
                // DepositPayment record needs to be attributed to instead of
                // falling through to TenancyProvisioningService's Auth::id() default.
                'recorded_by' => $locked->invited_by,
                'rent_due_day' => $locked->rent_due_day,
                'status' => 'active',
            ]);

            $locked->update([
                'status' => 'completed',
                'completed_at' => now(),
                'resulting_tenancy_id' => $tenancy->id,
            ]);

            return $tenancy;
        });
    }

    private function notifyAndRedirect(Tenant $tenant, Tenancy $tenancy): void
    {
        app(NotificationService::class)->notifyPropertyStakeholders(
            $this->invitation->house->block->property,
            'tenant_registered',
            'New Tenant Registered',
            "{$tenant->name} completed registration for {$this->invitation->house->block->property->name} — {$this->invitation->house->house_number}.",
            ['in_app'],
            $tenancy,
            'tenancies.view',
        );

        // Template E — "Account Activated" (Communication corrections,
        // section 8) — the tenant themselves never received any
        // confirmation of their own successful activation before this;
        // only the landlord/stakeholders did.
        $property = $this->invitation->house->block->property;
        $body = app(InvitationCommunicationService::class)->accountActivated(
            $tenant,
            $property->name,
            'Block '.$this->invitation->house->block->name.' — '.$this->invitation->house->house_number,
            $property->landlord->managementDisplayName(),
            route('tenant.dashboard'),
        );

        app(NotificationService::class)->notify(
            $tenant, 'tenant_account_activated', 'Welcome to Kats Agencies', $body, ['in_app', 'email'], $tenancy,
        );

        $this->redirectRoute('tenant.dashboard', navigate: true);
    }

    public function render()
    {
        return view('livewire.tenant-invitations.accept');
    }
}
