<?php

namespace App\Livewire\TenantPortalInvites;

use App\Models\Tenant;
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
    public Tenant $tenant;

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->tenant = Tenant::where('portal_invite_token', $token)->firstOrFail();
        $this->email = $this->tenant->email ?? '';
    }

    /**
     * Security audit finding: hasPortalAccess() was checked before
     * createPortalAccount(), with no lock in between — two concurrent
     * submits could both pass and each create a User, with the second
     * update() silently overwriting the first's user_id link, orphaning
     * that first account. Same lockForUpdate() pattern as the other two
     * invitation-acceptance flows.
     */
    public function register(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $user = DB::transaction(function () {
            $locked = Tenant::where('id', $this->tenant->id)->lockForUpdate()->first();

            if (! $locked || $locked->hasPortalAccess()) {
                return null;
            }

            $user = app(TenancyProvisioningService::class)->createPortalAccount(
                $locked,
                $locked->name,
                $this->email,
                $this->password,
            );

            $locked->update([
                'email' => $this->email,
                'portal_invite_token' => null,
            ]);

            return $user;
        });

        $this->tenant->refresh();

        if (! $user) {
            $this->addError('password', 'This account has already been set up — please log in instead.');

            return;
        }

        Auth::login($user);

        // Template E — "Account Activated" (Communication corrections,
        // section 8) — same welcome confirmation the TenantInvitations
        // (brand-new tenant) path now also sends; this tenant/tenancy
        // already existed, so the real current tenancy supplies the
        // property/unit/management context instead of an invitation row.
        $tenancy = $this->tenant->currentTenancy();

        if ($tenancy) {
            $tenancy->loadMissing('house.block.property.landlord');
            $property = $tenancy->house->block->property;
            $body = app(InvitationCommunicationService::class)->accountActivated(
                $this->tenant,
                $property->name,
                'Block '.$tenancy->house->block->name.' — '.$tenancy->house->house_number,
                $property->landlord->managementDisplayName(),
                route('tenant.dashboard'),
            );

            app(NotificationService::class)->notify(
                $this->tenant, 'tenant_account_activated', 'Welcome to Kats Agencies', $body, ['in_app', 'email'], $tenancy,
            );
        }

        $this->redirectRoute('tenant.dashboard', navigate: true);
    }

    public function render()
    {
        return view('livewire.tenant-portal-invites.accept');
    }
}
