<?php

namespace App\Services;

use App\Models\LandlordPaymentInstruction;
use App\Models\LandlordPaymentInstructionAudit;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manual Payment Tracking's own payment destinations — where a tenant pays
 * a manual-tracking landlord directly, outside the app. Deliberately
 * separate from PaymentGatewayService (Daraja/M-Pesa gateway credentials
 * for Direct Collection) and SubscriptionPaymentService (Kats' own
 * subscription/SMS billing) — this class owns none of that, has no Daraja
 * dependency at all, and never initiates an STK push. A landlord-wide
 * default (property_id null) can be overridden per property; a tenant
 * only ever resolves the one set applicable to their own tenancy.
 */
class PaymentInstructionService
{
    /**
     * @var array<string, array{label: string, fields: array<string, array{label: string, required: bool}>}>
     */
    public const METHODS = [
        'mpesa_paybill' => [
            'label' => 'M-Pesa Paybill',
            'fields' => [
                'paybill_number' => ['label' => 'Paybill Number', 'required' => true],
                'recipient_name' => ['label' => 'Registered Business / Recipient Name', 'required' => true],
                'account_instructions' => ['label' => 'Account Number / Instructions', 'required' => true],
            ],
        ],
        'mpesa_till' => [
            'label' => 'M-Pesa Till',
            'fields' => [
                'till_number' => ['label' => 'Till Number', 'required' => true],
                'recipient_name' => ['label' => 'Registered Business Name', 'required' => true],
            ],
        ],
        'bank_transfer' => [
            'label' => 'Bank Transfer',
            'fields' => [
                'bank_name' => ['label' => 'Bank Name', 'required' => true],
                'account_holder_name' => ['label' => 'Account Holder Name', 'required' => true],
                'account_number' => ['label' => 'Account Number', 'required' => true],
                'reference_instructions' => ['label' => 'Payment Reference Instructions', 'required' => true],
            ],
        ],
        'mpesa_send_money' => [
            'label' => 'M-Pesa Send Money',
            'fields' => [
                'recipient_phone' => ['label' => 'Recipient Phone Number', 'required' => true],
                'recipient_name' => ['label' => 'Registered Recipient Name', 'required' => true],
            ],
        ],
        'cash' => [
            'label' => 'Cash Payment',
            'fields' => [
                'payment_location' => ['label' => 'Payment Location', 'required' => true],
                'authorized_recipient' => ['label' => 'Authorized Recipient / Management Office', 'required' => true],
            ],
        ],
    ];

    /** @return Collection<int, LandlordPaymentInstruction> landlord-wide defaults (property_id null), one row per method at most. */
    public function defaultsFor(int $landlordId): Collection
    {
        return LandlordPaymentInstruction::where('user_id', $landlordId)->whereNull('property_id')->get()->keyBy('method');
    }

    /** @return Collection<int, LandlordPaymentInstruction> this property's own overrides only, never the defaults. */
    public function overridesFor(int $landlordId, int $propertyId): Collection
    {
        return LandlordPaymentInstruction::where('user_id', $landlordId)->where('property_id', $propertyId)->get()->keyBy('method');
    }

    /**
     * The merged, resolved view for one property: a property-specific row
     * for a method entirely replaces the landlord-wide default for that
     * same method (never merged field-by-field); a method with no
     * property-specific row falls back to the landlord-wide default.
     * Disabled rows are excluded — this is "what should a tenant here
     * actually see," not raw configuration.
     *
     * @return Collection<int, LandlordPaymentInstruction>
     */
    public function resolvedFor(int $landlordId, ?int $propertyId): Collection
    {
        $defaults = $this->defaultsFor($landlordId);
        $overrides = $propertyId ? $this->overridesFor($landlordId, $propertyId) : collect();

        // Deliberately ->toBase() first: Eloquent\Collection::merge() merges
        // by each MODEL's own primary key, not by this collection's keyBy()
        // string keys — it would append both the default and the override
        // as two separate items instead of the override replacing the
        // default. The plain Support Collection's merge() does a normal
        // array_merge(), which is what "override replaces default for the
        // same method" actually needs here.
        return $defaults->toBase()->merge($overrides->toBase())
            ->filter(fn (LandlordPaymentInstruction $i) => $i->enabled)
            ->values();
    }

    public function hasAnyConfigured(int $landlordId, ?int $propertyId): bool
    {
        return $this->resolvedFor($landlordId, $propertyId)->isNotEmpty();
    }

    /**
     * The one shared shape both the tenant-facing page and the landlord's
     * own "preview what tenants will see" panel render through
     * (resources/views/partials/payment-instructions-list.blade.php) — so
     * the two can never drift apart. Field keys become their human label,
     * never the raw column name, since this is the last stop before
     * display.
     *
     * @param  Collection<int, LandlordPaymentInstruction>  $resolved
     * @return array<int, array{label: string, details: array<string, string>, additional_instructions: ?string}>
     */
    public function presentationFor(Collection $resolved): array
    {
        return $resolved->map(function (LandlordPaymentInstruction $instruction) {
            $definition = self::METHODS[$instruction->method] ?? ['label' => $instruction->method, 'fields' => []];

            $details = [];

            foreach ($definition['fields'] as $key => $field) {
                $value = $instruction->details[$key] ?? null;

                if (filled($value)) {
                    $details[$field['label']] = $value;
                }
            }

            return [
                'label' => $definition['label'],
                'details' => $details,
                'additional_instructions' => $instruction->additional_instructions,
            ];
        })->all();
    }

    /** @return string[] */
    public function validateDetails(string $method, array $details): array
    {
        if (! array_key_exists($method, self::METHODS)) {
            throw new InvalidArgumentException('Unknown payment method.');
        }

        $errors = [];

        foreach (self::METHODS[$method]['fields'] as $key => $field) {
            if ($field['required'] && blank($details[$key] ?? null)) {
                $errors[$key] = $field['label'].' is required for '.self::METHODS[$method]['label'].'.';
            }
        }

        return $errors;
    }

    /**
     * Upsert (one row per landlord+property+method, per the unique index),
     * audit the change, and — only when something a tenant would actually
     * see genuinely changed — notify the tenants it applies to. First-time
     * setup (nothing existed before) is treated as a change too: tenants
     * who previously saw no instructions at all for this method are now
     * seeing one for the first time.
     */
    public function save(User $actor, int $landlordId, ?int $propertyId, string $method, array $details, ?string $additionalInstructions, bool $enabled): LandlordPaymentInstruction
    {
        $errors = $enabled ? $this->validateDetails($method, $details) : [];

        if ($errors) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        return DB::transaction(function () use ($actor, $landlordId, $propertyId, $method, $details, $additionalInstructions, $enabled) {
            $existing = LandlordPaymentInstruction::where('user_id', $landlordId)
                ->where('property_id', $propertyId)
                ->where('method', $method)
                ->first();

            $before = $existing ? [
                'enabled' => $existing->enabled,
                'details' => $existing->details,
                'additional_instructions' => $existing->additional_instructions,
            ] : null;

            $instruction = LandlordPaymentInstruction::updateOrCreate(
                ['user_id' => $landlordId, 'property_id' => $propertyId, 'method' => $method],
                ['enabled' => $enabled, 'details' => $details, 'additional_instructions' => $additionalInstructions, 'updated_by' => $actor->id]
            );

            $after = ['enabled' => $instruction->enabled, 'details' => $instruction->details, 'additional_instructions' => $instruction->additional_instructions];
            $changed = $before !== $after;

            LandlordPaymentInstructionAudit::create([
                'user_id' => $landlordId,
                'property_id' => $propertyId,
                'method' => $method,
                'action' => $before === null ? 'created' : ($enabled ? 'updated' : 'disabled'),
                'changed_by' => $actor->id,
                'snapshot' => $after,
            ]);

            if ($changed) {
                $this->notifyAffectedTenants($landlordId, $propertyId, $method);
            }

            return $instruction;
        });
    }

    /**
     * A landlord-wide default change notifies every active tenant of this
     * landlord EXCEPT those whose own property has its own override for
     * this exact method (their effective destination for it didn't move
     * at all). A property-specific change notifies only that property's
     * own active tenants.
     */
    private function notifyAffectedTenants(int $landlordId, ?int $propertyId, string $method): void
    {
        $notifications = app(NotificationService::class);

        if ($propertyId !== null) {
            $tenancies = Tenancy::active()->whereHas('house.block', fn ($q) => $q->where('property_id', $propertyId))->with('tenant')->get();
        } else {
            $overriddenPropertyIds = LandlordPaymentInstruction::where('user_id', $landlordId)
                ->where('method', $method)
                ->whereNotNull('property_id')
                ->pluck('property_id');

            $tenancies = Tenancy::active()
                ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlordId))
                ->when($overriddenPropertyIds->isNotEmpty(), fn ($q) => $q->whereDoesntHave(
                    'house.block',
                    fn ($qq) => $qq->whereIn('property_id', $overriddenPropertyIds)
                ))
                ->with('tenant')
                ->get();
        }

        $methodLabel = self::METHODS[$method]['label'] ?? $method;

        foreach ($tenancies as $tenancy) {
            if (! $tenancy->tenant) {
                continue;
            }

            $notifications->notify(
                $tenancy->tenant,
                'payment_instructions_changed',
                'Payment Instructions Updated',
                "Your landlord has updated how to pay rent by {$methodLabel}. Check the Pay Rent page for the current details before your next payment.",
                ['in_app'],
                $tenancy,
            );
        }
    }
}
