<?php

namespace App\Livewire\Tenancies;

use App\Models\MpesaTransaction;
use App\Services\MpesaInvestigationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The landlord-facing counterpart to Admin\Payments\Index — reached only
 * from a notification about one specific stuck transaction
 * (mpesa_cancellation_requested / mpesa_callback_missed; see
 * AppNotification::actionUrl()), never browsed to directly.
 *
 * Direct-collection rent/deposit money never touches Kats' account, so the
 * landlord here is this transaction's actual resolving authority — not a
 * relay to admin. `confirmReceived()`/`confirmNotReceived()` stay as a
 * lightweight, no-reference-required acknowledgement (see
 * MpesaInvestigationService::recordLandlordReceivedPayment()/
 * recordLandlordDidNotReceivePayment()'s docblocks) for when the landlord
 * wants to flag this immediately but hasn't located the M-Pesa receipt yet;
 * `startResolve()`/`confirmResolve()` below are the real, terminal
 * resolution, mirroring Admin\Payments\Index's own dialog exactly.
 */
#[Layout('layouts.admin')]
class MpesaInvestigation extends Component
{
    public MpesaTransaction $transaction;

    public string $resolveAction = '';

    public string $resolveReason = '';

    public string $resolveReference = '';

    public bool $resolving = false;

    public function mount(MpesaTransaction $transaction): void
    {
        // Same policy Tenancies\Show itself is gated by — ultimately the
        // same Property::accessibleBy() chain, so a manager restricted to
        // specific properties is restricted here identically, never
        // granted their landlord's full portfolio by mistake.
        $this->authorize('view', $transaction->tenancy);

        abort_if($transaction->purpose === 'sms_topup', 404);

        $this->transaction = $transaction;
    }

    public function confirmReceived(): void
    {
        $this->respond(fn () => app(MpesaInvestigationService::class)
            ->recordLandlordReceivedPayment($this->transaction, Auth::user()));
    }

    public function confirmNotReceived(): void
    {
        $this->respond(fn () => app(MpesaInvestigationService::class)
            ->recordLandlordDidNotReceivePayment($this->transaction, Auth::user()));
    }

    private function respond(\Closure $action): void
    {
        try {
            $this->transaction = $action();
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        session()->flash('status', 'Your response has been recorded.');
    }

    public function startResolve(string $action): void
    {
        $this->resetErrorBag();
        $this->resolving = true;
        $this->resolveAction = $action;
        $this->resolveReason = '';
        $this->resolveReference = '';
    }

    public function cancelResolve(): void
    {
        $this->reset(['resolving', 'resolveAction', 'resolveReason', 'resolveReference']);
    }

    public function confirmResolve(): void
    {
        $this->validate([
            'resolveReason' => ['required', 'string', 'max:500'],
            'resolveReference' => $this->resolveAction === 'successful' ? ['required', 'string', 'max:100'] : ['nullable', 'string', 'max:100'],
        ]);

        $service = app(MpesaInvestigationService::class);

        try {
            $this->transaction = match ($this->resolveAction) {
                'successful' => $service->resolveAsSuccessful($this->transaction, Auth::user(), $this->resolveReference, $this->resolveReason),
                'failed' => $service->resolveAsFailed($this->transaction, Auth::user(), $this->resolveReason),
                'cancelled' => $service->resolveAsCancelled($this->transaction, Auth::user(), $this->resolveReason),
                default => throw new InvalidArgumentException('Unknown resolution action.'),
            };
        } catch (InvalidArgumentException|AuthorizationException $e) {
            $this->addError('resolveReason', $e->getMessage());

            return;
        }

        session()->flash('status', 'Transaction resolved.');
        $this->cancelResolve();
    }

    public function render()
    {
        $this->transaction->load([
            'tenancy.tenant', 'tenancy.house.block.property',
            'statusQueries', 'cancellationRequestedBy', 'landlordResponseBy',
        ]);

        return view('livewire.tenancies.mpesa-investigation');
    }
}
