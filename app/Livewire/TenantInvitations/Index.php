<?php

namespace App\Livewire\TenantInvitations;

use App\Models\TenantInvitation;
use App\Services\InvitationCommunicationService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    public ?int $dispatchingInvitationId = null;

    public ?string $dispatchResult = null;

    /** @var array<int, bool> invitation id => was it genuinely expired right before regenerate() rotated its token — captured there since regenerate() itself always resets status to 'pending', so it can't be told apart afterwards. */
    public array $wasExpiredOnRegenerate = [];

    /**
     * Actual platform-dispatched SMS (Communication corrections, section
     * 7) — "regenerate" above only ever rotated the token; nothing told
     * the tenant a new link exists until now. Picks template C ("resend")
     * or D ("expired replacement") based on whether this invitation had
     * actually expired before being regenerated — the two have genuinely
     * different approved wording, never interchangeable.
     */
    public function sendViaSms(int $invitationId): void
    {
        $invitation = TenantInvitation::findOrFail($invitationId);
        $this->authorize('update', $invitation);
        $this->dispatchingInvitationId = $invitationId;
        $wasExpired = $this->wasExpiredOnRegenerate[$invitationId] ?? false;

        $link = route('invitations.accept', $invitation->token);
        $communication = app(InvitationCommunicationService::class);
        $body = $wasExpired ? $communication->expiredReplacement($invitation, $link) : $communication->resend($invitation, $link);

        $eligibility = $communication->smsEligibility($invitation, $body);

        if (! $eligibility['eligible']) {
            $this->dispatchResult = 'not_sent:'.$eligibility['reason'];

            return;
        }

        app(NotificationService::class)->notify(
            $invitation, $wasExpired ? 'tenant_invitation_replacement_sms' : 'tenant_invitation_resend_sms',
            'Tenant Invitation', $body, ['sms'], $invitation,
        );

        $this->dispatchResult = 'sent';
    }

    public function cancel(int $invitationId): void
    {
        $invitation = TenantInvitation::findOrFail($invitationId);
        $this->authorize('update', $invitation);

        if (! $invitation->isUsable()) {
            return;
        }

        $invitation->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        if ($invitation->house->status === 'reserved') {
            $invitation->house->update(['status' => 'vacant']);
        }

        session()->flash('status', 'Invitation cancelled.');
    }

    public function regenerate(int $invitationId): void
    {
        $invitation = TenantInvitation::findOrFail($invitationId);
        $this->authorize('update', $invitation);

        if (in_array($invitation->status, ['completed'], true)) {
            return;
        }

        $this->wasExpiredOnRegenerate[$invitationId] = $invitation->isExpired();

        $invitation->update([
            'token' => TenantInvitation::generateToken(),
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
            'opened_at' => null,
            'cancelled_at' => null,
        ]);

        if ($invitation->house->status !== 'occupied') {
            $invitation->house->update(['status' => 'reserved']);
        }

        session()->flash('status', 'Invitation regenerated. The previous link no longer works.');
    }

    public function render()
    {
        $user = Auth::user();

        $query = TenantInvitation::with('house.block.property', 'existingTenant')
            ->latest()
            ->accessibleBy($user);

        $smsPreviews = [];
        foreach (array_keys($this->wasExpiredOnRegenerate) as $id) {
            $invitation = TenantInvitation::with('house.block.property')->find($id);

            if (! $invitation) {
                continue;
            }

            $link = route('invitations.accept', $invitation->token);
            $communication = app(InvitationCommunicationService::class);
            $body = $this->wasExpiredOnRegenerate[$id]
                ? $communication->expiredReplacement($invitation, $link)
                : $communication->resend($invitation, $link);

            $smsPreviews[$id] = [
                'body' => $body,
                'eligibility' => $communication->smsEligibility($invitation, $body),
                'segmentInfo' => app(\App\Services\MessageSegmentEstimator::class)->describe($body),
            ];
        }

        return view('livewire.tenant-invitations.index', [
            'invitations' => $query->paginate(20),
            'smsPreviews' => $smsPreviews,
        ]);
    }
}
