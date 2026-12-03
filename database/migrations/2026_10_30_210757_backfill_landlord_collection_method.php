<?php

use App\Models\LandlordSetting;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * One-time grandfather pass for the new mandatory collection-method
 * onboarding (see PaymentGatewayService::isCollectionMethodConfirmed()).
 * Without this, every landlord who was already successfully collecting
 * rent before this feature existed would hit the onboarding banner and
 * locked navigation on their very next login — exactly what the feature's
 * own requirements say must not happen.
 *
 * A landlord counts as "already decided" if their real payment history (or,
 * for direct collection, already-saved credentials) shows what they were
 * actually doing, inferred in this priority order:
 *
 *   1. Already has a genuine 'direct' M-Pesa payment settle → direct,
 *      active (the only real proof this system has that it works).
 *   2. Direct credentials saved but never actually used → direct,
 *      pending_validation (they clearly intended it; let it keep
 *      validating on the next real attempt rather than losing the setup).
 *   3. Any genuine 'platform' M-Pesa payment → platform (they were already
 *      using Kats' own paybill, whether they ever visited Settings or not).
 *   4. Any genuine payment at all with no mpesa history → manual (they were
 *      already recording payments by hand).
 *   5. No payment history whatsoever → left alone. A landlord with
 *      literally nothing on the books yet is a new landlord in every sense
 *      that matters here, onboarding banner and all.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Migrations run before any seeding — on a fresh install, and in
        // every test run (RefreshDatabase re-runs every migration before
        // $this->seed() ever executes), the 'landlord' role itself doesn't
        // exist yet at this point. Spatie's role() scope throws
        // RoleDoesNotExist rather than returning empty in that case, which
        // would otherwise take down every single migration run behind it.
        // Nothing to grandfather if there's no role (and so no landlords)
        // yet anyway.
        if (! Role::where('name', 'landlord')->where('guard_name', 'web')->exists()) {
            return;
        }

        $landlordIds = User::role('landlord')->pluck('id');

        foreach ($landlordIds as $landlordId) {
            // Never overwrite a choice a landlord has already explicitly
            // made through the real Settings flow (possible if this
            // migration runs more than once across environments, or after
            // a landlord already onboarded through a pre-release build).
            if (LandlordSetting::get($landlordId, 'collection_method_confirmed_at')) {
                continue;
            }

            $tenancyIds = DB::table('tenancies')
                ->join('houses', 'houses.id', '=', 'tenancies.house_id')
                ->join('blocks', 'blocks.id', '=', 'houses.block_id')
                ->join('properties', 'properties.id', '=', 'blocks.property_id')
                ->where('properties.landlord_id', $landlordId)
                ->pluck('tenancies.id');

            $hasGenuineDirect = Payment::genuine()
                ->where('method', 'mpesa')->where('collection_mode', 'direct')
                ->whereIn('tenancy_id', $tenancyIds)->exists();

            $hasGenuinePlatform = Payment::genuine()
                ->where('method', 'mpesa')->where('collection_mode', 'platform')
                ->whereIn('tenancy_id', $tenancyIds)->exists();

            $hasAnyGenuinePayment = Payment::genuine()->whereIn('tenancy_id', $tenancyIds)->exists();

            $isDirectlyConfigured = (bool) LandlordSetting::get($landlordId, 'payout_shortcode')
                && (bool) LandlordSetting::get($landlordId, 'mpesa_passkey'); // presence check only — never decrypted here

            $method = match (true) {
                $hasGenuineDirect, ($isDirectlyConfigured && ! $hasGenuinePlatform && ! $hasAnyGenuinePayment) => 'direct',
                $hasGenuinePlatform => 'platform',
                $hasAnyGenuinePayment => 'manual',
                default => null,
            };

            if ($method === null) {
                continue; // genuinely new landlord — let onboarding run normally
            }

            LandlordSetting::set($landlordId, 'collection_method', $method);
            LandlordSetting::set($landlordId, 'collection_method_confirmed_at', now()->toDateTimeString());

            if ($method === 'direct') {
                LandlordSetting::set($landlordId, 'direct_collection_status', $hasGenuineDirect ? 'active' : 'pending_validation');
            }
        }
    }

    public function down(): void
    {
        // Deliberately not reversed — undoing this would re-trigger
        // mandatory onboarding for landlords who were already collecting
        // rent successfully before this feature ever existed, which is
        // exactly the outcome this migration exists to prevent.
    }
};
