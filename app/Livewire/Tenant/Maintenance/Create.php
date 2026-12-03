<?php

namespace App\Livewire\Tenant\Maintenance;

use App\Models\Complaint;
use App\Models\Document;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.tenant')]
class Create extends Component
{
    use WithFileUploads;

    public const CATEGORIES = ['plumbing', 'electrical', 'water', 'security', 'structural', 'cleaning', 'appliance', 'other'];

    public string $category = 'other';

    public string $subject = '';

    public string $description = '';

    public string $priority = 'normal';

    public $photo;

    public function mount(): void
    {
        $this->authorize('create', Complaint::class);
        $this->blockedByUnsignedContract();
    }

    // Per the tenancy-access-gating spec: everything else in the tenant
    // portal (login, rent payment, contract, notifications) stays reachable
    // pre-signature — only new maintenance requests are held back. Redirects
    // rather than abort(403) — that rendered as a bare, unstyled error page
    // with no way back into the app, which looked like the feature was
    // simply broken rather than gated on a specific, fixable reason.
    private function blockedByUnsignedContract(): bool
    {
        $tenancy = Auth::user()->tenant?->currentTenancy();

        if (! $tenancy?->hasUnsignedContract()) {
            return false;
        }

        session()->flash('error', 'Please sign your tenancy agreement before submitting maintenance requests.');
        $this->redirectRoute('tenant.contract', navigate: true);

        return true;
    }

    public function submit(): void
    {
        $this->authorize('create', Complaint::class);

        if ($this->blockedByUnsignedContract()) {
            return;
        }

        $this->validate([
            'category' => ['required', 'in:'.implode(',', self::CATEGORIES)],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            // Phase 7B, F1: 'emergency' added — previously capped at 'urgent'
            // (mapped to 'high'), so a tenant had no way to flag a genuinely
            // dangerous issue (fire, gas leak, major flooding) any
            // differently from a routine urgent repair. The landlord's own
            // emergency-priority dashboard tile/sort already existed and
            // worked for landlord-created tasks — it just could never be
            // reached from this form.
            'priority' => ['required', 'in:low,normal,urgent,emergency'],
            'photo' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf'],
        ]);

        $tenant = Auth::user()->tenant;
        $tenancy = $tenant?->currentTenancy();
        $tenancy?->load('house.block.property');
        abort_if(! $tenancy, 404, 'No active tenancy is linked to your account.');

        $priorityMap = ['low' => 'low', 'normal' => 'medium', 'urgent' => 'high', 'emergency' => 'emergency'];

        $complaint = Complaint::create([
            'tenant_id' => $tenant->id,
            'house_id' => $tenancy->house_id,
            'property_id' => $tenancy->house->block->property_id,
            // §8: the one point this is ever reliably known — never
            // reconstructed later from tenant_id/house_id/created_at.
            'tenancy_id' => $tenancy->id,
            'category' => $this->category,
            'subject' => $this->subject,
            'description' => $this->description,
            'priority' => $priorityMap[$this->priority],
            'status' => 'submitted',
            'submitted_by' => Auth::id(),
        ]);

        if ($this->photo) {
            $path = $this->photo->store('documents', 'local');

            Document::create([
                'documentable_type' => $complaint->getMorphClass(),
                'documentable_id' => $complaint->id,
                'category' => 'other',
                'original_filename' => $this->photo->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $this->photo->getMimeType(),
                'size' => $this->photo->getSize(),
                'uploaded_by' => Auth::id(),
            ]);
        }

        // Phase 7B, F11: every maintenance notification used to be in-app
        // only, regardless of severity — an emergency sitting unseen in a
        // bell the landlord hasn't opened is not an adequate response. SMS
        // was deliberately not added here: NotificationService's SMS channel
        // only meters/debits a landlord's wallet when the *notifiable* is a
        // Tenant (see resolveBillableLandlordId()) — a landlord themselves
        // receiving an SMS bypasses that check entirely, which is not a
        // reliable, cost-clear basis for firing SMS on every tenant-reported
        // emergency. In-app + email only, until that's addressed.
        $channels = $complaint->priority === 'emergency' ? ['in_app', 'email'] : ['in_app'];

        app(NotificationService::class)->notifyPropertyStakeholders(
            $tenancy->house->block->property,
            'complaint_submitted',
            $complaint->priority === 'emergency' ? 'EMERGENCY Maintenance Request' : 'New Maintenance Request',
            "{$tenant->name} ({$tenancy->house->house_number}) reported: {$this->subject}",
            $channels,
            $complaint,
            'complaints.view',
        );

        session()->flash('status', 'Your request has been submitted.');
        $this->redirectRoute('tenant.maintenance.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.tenant.maintenance.create');
    }
}
