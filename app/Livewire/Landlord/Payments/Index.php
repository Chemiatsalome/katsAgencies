<?php

namespace App\Livewire\Landlord\Payments;

use App\Models\MpesaTransaction;
use App\Models\Property;
use App\Services\MpesaInvestigationService;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Landlord-owned counterpart to Admin\Payments\Index — direct-collection
 * rent/deposit money never touches Kats' account, so a landlord browsing
 * their own portfolio's stuck/failed attempts (not just one they were
 * notified about) is this page's reason to exist, alongside
 * Tenancies\MpesaInvestigation (reached only from a specific notification).
 * Both pages share the exact same resolve dialog and the exact same
 * MpesaInvestigationService authorization (assertCanResolve()) — this page
 * adds no new way to close out a transaction, only a portfolio-wide list to
 * find one from. Never shows subscription_payment/sms_topup — those are
 * Kats-owned (the landlord is the payer there, not the recipient) and stay
 * on Landlord\Subscription\Index / Landlord\SmsWallet instead.
 */
#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $status = 'all';

    #[Url]
    public string $purpose = 'all';

    #[Url]
    public string $propertyId = 'all';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    public ?int $resolvingTransactionId = null;

    public string $resolveAction = '';

    public string $resolveReason = '';

    public string $resolveReference = '';

    public function mount(): void
    {
        // Landlord-only, never delegable to a manager — same access model
        // as Finance Overview and My Payouts before it (real money, never a
        // manager's call).
        abort_unless(Auth::user()->hasRole('landlord'), 403);
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingPurpose(): void
    {
        $this->resetPage();
    }

    public function updatingPropertyId(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public function startResolve(int $transactionId, string $action): void
    {
        $this->resetErrorBag();
        $this->resolvingTransactionId = $transactionId;
        $this->resolveAction = $action;
        $this->resolveReason = '';
        $this->resolveReference = '';
    }

    public function cancelResolve(): void
    {
        $this->reset(['resolvingTransactionId', 'resolveAction', 'resolveReason', 'resolveReference']);
    }

    public function requery(int $transactionId): void
    {
        $transaction = $this->scopedTransactions()->unresolved()->find($transactionId);

        if (! $transaction) {
            session()->flash('status', 'That transaction is no longer unresolved — refresh to see its current state.');

            return;
        }

        $query = app(MpesaInvestigationService::class)->queryAndInterpret($transaction, 'landlord_requery', Auth::user());

        session()->flash('status', match ($query->interpreted_as) {
            'inconclusive' => 'Safaricom had no definitive answer — recorded in this transaction\'s query history.',
            'escalated_manual_verification' => 'Safaricom confirms this succeeded, but with no receipt/amount to credit from — needs manual verification.',
            default => 'Resolved from Safaricom\'s response.',
        });
    }

    public function confirmResolve(): void
    {
        $this->validate([
            'resolveReason' => ['required', 'string', 'max:500'],
            'resolveReference' => $this->resolveAction === 'successful' ? ['required', 'string', 'max:100'] : ['nullable', 'string', 'max:100'],
        ]);

        $transaction = $this->scopedTransactions()->find($this->resolvingTransactionId);

        if (! $transaction) {
            $this->cancelResolve();

            return;
        }

        $service = app(MpesaInvestigationService::class);

        try {
            match ($this->resolveAction) {
                'failed' => $service->resolveAsFailed($transaction, Auth::user(), $this->resolveReason),
                'cancelled' => $service->resolveAsCancelled($transaction, Auth::user(), $this->resolveReason),
                'successful' => $service->resolveAsSuccessful($transaction, Auth::user(), $this->resolveReference, $this->resolveReason),
                default => throw new InvalidArgumentException('Unknown resolution action.'),
            };
        } catch (InvalidArgumentException|\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->addError('resolveReason', $e->getMessage());

            return;
        }

        session()->flash('status', 'Transaction resolved.');
        $this->cancelResolve();
    }

    /** Every rent/deposit M-Pesa transaction attempt across this landlord's own portfolio — never subscription_payment/sms_topup (Kats-owned, not this landlord's money to resolve). */
    private function scopedTransactions()
    {
        return MpesaTransaction::query()
            ->whereNotIn('purpose', ['sms_topup', 'subscription_payment'])
            ->whereHas('tenancy.house.block.property', fn ($q) => $q->where('landlord_id', Auth::id()));
    }

    public function render()
    {
        $query = $this->scopedTransactions()
            ->with(['tenancy.tenant', 'tenancy.house.block.property', 'statusQueries', 'investigatedBy', 'cancellationRequestedBy'])
            ->latest('created_at');

        if ($this->status !== 'all') {
            $query->where('status', $this->status);
        }

        if ($this->purpose !== 'all') {
            $query->where('purpose', $this->purpose);
        }

        if ($this->propertyId !== 'all') {
            $query->whereHas('tenancy.house.block.property', fn ($q) => $q->where('id', $this->propertyId));
        }

        if (filled($this->dateFrom)) {
            $query->whereDate('created_at', '>=', $this->dateFrom);
        }

        if (filled($this->dateTo)) {
            $query->whereDate('created_at', '<=', $this->dateTo);
        }

        $transactions = $query->paginate(25);

        $statusCounts = $this->scopedTransactions()
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return view('livewire.landlord.payments.index', [
            'transactions' => $transactions,
            'statusCounts' => $statusCounts,
            'properties' => Property::forLandlord(Auth::id())->orderBy('name')->get(),
        ]);
    }
}
