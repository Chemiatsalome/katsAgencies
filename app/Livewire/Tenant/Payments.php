<?php

namespace App\Livewire\Tenant;

use App\Models\Payment;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.tenant')]
class Payments extends Component
{
    use WithPagination;

    public ?int $requestingCorrectionFor = null;

    public string $correction_note = '';

    public function startRequestingCorrection(int $paymentId): void
    {
        $this->requestingCorrectionFor = $paymentId;
        $this->correction_note = '';
    }

    public function cancelRequestingCorrection(): void
    {
        $this->reset(['requestingCorrectionFor', 'correction_note']);
    }

    /**
     * Phase 2.3: a tenant can ask their landlord to look at a mistake in
     * their own still-pending offline-payment claim, but never changes the
     * claim or the ledger themselves — only a landlord-side Edit Payment
     * (Tenancies\Show::updatePayment()) or dispute actually does that.
     * Scoped to a payment that both belongs to this tenant and is still
     * awaiting confirmation; once a landlord confirms or disputes it, this
     * tenant has no further unilateral action here, matching the spec's
     * "cannot directly change a landlord-confirmed payment" rule.
     */
    public function requestCorrection(int $paymentId): void
    {
        $tenant = Auth::user()->tenant;
        $tenancyIds = $tenant ? $tenant->tenancies()->pluck('id') : collect();

        $payment = Payment::whereIn('tenancy_id', $tenancyIds)->findOrFail($paymentId);

        if (! $payment->needsLandlordConfirmation()) {
            $this->cancelRequestingCorrection();

            return;
        }

        $note = trim($this->correction_note);

        if ($note === '') {
            $this->addError('correction_note', 'Please describe what needs correcting.');

            return;
        }

        $landlord = $payment->tenancy->house->block->property->landlord;

        if ($landlord) {
            app(NotificationService::class)->notify(
                $landlord,
                'tenant_requested_payment_correction',
                'Tenant Requested a Payment Correction',
                "{$tenant->name} asked you to review their KSh ".number_format((float) $payment->amount, 2)." payment claim: \"{$note}\"",
                ['in_app', 'email'],
                $payment,
            );
        }

        $this->cancelRequestingCorrection();

        session()->flash('status', 'Your landlord has been notified.');
    }

    public function render()
    {
        $tenant = Auth::user()->tenant;
        $tenancyIds = $tenant ? $tenant->tenancies()->pluck('id') : collect();

        $payments = Payment::whereIn('tenancy_id', $tenancyIds)
            ->with('rentCharge')
            ->latest('payment_date')
            ->latest('id')
            ->paginate(20);

        return view('livewire.tenant.payments', [
            'payments' => $payments,
        ]);
    }
}
