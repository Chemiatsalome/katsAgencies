<?php

namespace App\Livewire\Admin\Payments;

use App\Models\MpesaTransaction;
use App\Models\User;
use App\Services\MpesaInvestigationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Transaction-level admin visibility into every raw incoming M-Pesa
 * attempt, including ones that never became a Payment at all (failed,
 * cancelled, or stuck pending/unresolved).
 *
 * Phase 4 audit, Finding 4: extended from read-only to also surface and act
 * on a transaction that's stuck unresolved — re-querying Safaricom, or
 * recording an evidence-based resolution — through MpesaInvestigationService.
 * Every action re-asserts admin authorisation itself (defence in depth
 * beyond this page's own role:admin route middleware) and never bypasses
 * that service's locking/idempotency guarantees. A genuine ledger
 * discrepancy on an already-confirmed Payment still gets resolved the way
 * it always has (the landlord's own Tenancies\Show confirm/dispute flow).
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
    public string $search = '';

    #[Url]
    public string $landlordId = 'all';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    public ?int $resolvingTransactionId = null;

    public string $resolveAction = '';

    public string $resolveReason = '';

    public string $resolveReference = '';

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingPurpose(): void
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

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingLandlordId(): void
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
        abort_unless(Auth::user()->hasRole('admin'), 403);

        $transaction = MpesaTransaction::unresolved()->find($transactionId);

        if (! $transaction) {
            session()->flash('status', 'That transaction is no longer unresolved — refresh to see its current state.');

            return;
        }

        $query = app(MpesaInvestigationService::class)->queryAndInterpret($transaction, 'admin_requery', Auth::user());

        session()->flash('status', match ($query->interpreted_as) {
            'inconclusive' => 'Safaricom had no definitive answer — recorded in this transaction\'s query history.',
            'escalated_manual_verification' => 'Safaricom confirms this succeeded, but with no receipt/amount to credit from — escalated for manual verification.',
            default => 'Resolved from Safaricom\'s response.',
        });
    }

    public function confirmResolve(): void
    {
        abort_unless(Auth::user()->hasRole('admin'), 403);

        $this->validate([
            'resolveReason' => ['required', 'string', 'max:500'],
            'resolveReference' => $this->resolveAction === 'successful' ? ['required', 'string', 'max:100'] : ['nullable', 'string', 'max:100'],
        ]);

        $transaction = MpesaTransaction::find($this->resolvingTransactionId);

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
                'escalate' => $service->escalateForManualVerification($transaction, Auth::user(), $this->resolveReason),
                default => throw new InvalidArgumentException('Unknown resolution action.'),
            };
        } catch (InvalidArgumentException|AuthorizationException $e) {
            // AuthorizationException reaches here for a direct-collection
            // rent/deposit transaction — the UI never offers these buttons
            // for one, but the service re-asserts it independently (defence
            // in depth), so this must degrade to a form error, not a 500.
            $this->addError('resolveReason', $e->getMessage());

            return;
        }

        session()->flash('status', 'Transaction resolved.');
        $this->cancelResolve();
    }

    public function render()
    {
        // tenancy.tenant is deliberately not eager-loaded: this cross-
        // portfolio list never displays a direct-collection tenant's
        // identity (see the view), so there's no reason to fetch it either.
        $query = MpesaTransaction::query()
            ->with(['tenancy.house.block.property.landlord', 'landlord', 'statusQueries', 'investigatedBy', 'cancellationRequestedBy', 'landlordResponseBy'])
            ->latest('created_at');

        if ($this->status !== 'all') {
            $query->where('status', $this->status);
        }

        // Purpose filter (Stage 1-2 item 10): distinguishes subscription
        // collections from SMS top-ups from tenant rent/deposit — all share
        // this one table, so this is the actual separation, not a cosmetic
        // label. 'rent' bundles the two legacy purposes that aren't their
        // own distinct business (plain rent charges and null/'deposit').
        if ($this->purpose === 'rent') {
            $query->whereNotIn('purpose', ['sms_topup', 'subscription_payment']);
        } elseif ($this->purpose !== 'all') {
            $query->where('purpose', $this->purpose);
        }

        if (filled($this->dateFrom)) {
            $query->whereDate('created_at', '>=', $this->dateFrom);
        }

        if (filled($this->dateTo)) {
            $query->whereDate('created_at', '<=', $this->dateTo);
        }

        if ($this->landlordId !== 'all') {
            // An sms_topup row has no tenancy — it's landlord_id directly,
            // not derived through tenancy->house->block->property.
            $query->where(fn ($q) => $q
                ->whereHas('tenancy.house.block.property', fn ($q2) => $q2->where('landlord_id', $this->landlordId))
                ->orWhere('landlord_id', $this->landlordId));
        }

        if (filled($this->search)) {
            $query->where(function ($q) {
                $q->where('mpesa_receipt_number', 'like', "%{$this->search}%")
                    ->orWhere('checkout_request_id', 'like', "%{$this->search}%")
                    ->orWhere('phone', 'like', "%{$this->search}%");
            });
        }

        $transactions = $query->paginate(25);

        // Counts for the filter chips reflect the whole table, not just the
        // current page — an admin scanning for problems needs to see "12
        // failed" even while looking at a filtered, paginated list.
        $statusCounts = MpesaTransaction::query()
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $purposeCounts = [
            'subscription_payment' => MpesaTransaction::where('purpose', 'subscription_payment')->count(),
            'sms_topup' => MpesaTransaction::where('purpose', 'sms_topup')->count(),
            'rent' => MpesaTransaction::whereNotIn('purpose', ['sms_topup', 'subscription_payment'])->count(),
        ];

        return view('livewire.admin.payments.index', [
            'transactions' => $transactions,
            'statusCounts' => $statusCounts,
            'purposeCounts' => $purposeCounts,
            'landlords' => User::role('landlord')->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
