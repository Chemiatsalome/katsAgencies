<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centralized Platform Payment Architecture + the callback-URL incident fix
 * (see SUBSCRIPTION_CORRECTIVE_CHECKLIST.md, Stage 1 items 1/1a/1b and
 * Stage 3-9 item 13):
 *
 * 1. subscription_payments gets a provider-agnostic shape
 *    (payment_method/gateway/provider_reference) in the same migration the
 *    centralization work needs it for, rather than twice.
 * 2. The subscription-specific Paybill Settings (subscription_paybill_*,
 *    built in the STK-push phase) are superseded by PaymentGatewayService's
 *    platform mpesa_* Settings — this backfills mpesa_shortcode_type from
 *    the subscription Paybill's type if the platform side never had one.
 * 3. mpesa_callback_url (a free-text field an admin could paste a full
 *    URL — including the secret — into, the exact incident this closes)
 *    is superseded by mpesa_callback_domain (domain only; the path+secret
 *    are now always generated, never hand-entered). Any existing
 *    mpesa_callback_url is parsed for its domain so a live deployment's
 *    ngrok/production host isn't lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            // 'mpesa_manual' | 'mpesa_stk' — matches the two existing
            // verification paths (SubscriptionPaymentService's docblock).
            // Backfilled below from mpesa_receipt presence/verified_by for
            // every pre-existing row.
            $table->string('payment_method', 20)->default('mpesa_manual')->after('currency');
            $table->string('gateway', 20)->default('mpesa')->after('payment_method');
            // Reserved for a future provider's own transaction id (e.g. a
            // hosted-card checkout session) — mpesa_receipt already covers
            // M-Pesa, so this stays null for every M-Pesa row.
            $table->string('provider_reference', 100)->nullable()->after('gateway');
        });

        \Illuminate\Support\Facades\DB::table('subscription_payments')
            ->whereNotNull('mpesa_receipt')
            ->where(function ($q) {
                $q->whereNull('verified_by')->orWhereNotNull('verified_by');
            })
            ->update(['payment_method' => 'mpesa_manual']);

        // An auto-verified row (verified_by null but status verified) came
        // through the STK path, not manual entry.
        \Illuminate\Support\Facades\DB::table('subscription_payments')
            ->where('status', 'verified')
            ->whereNull('verified_by')
            ->update(['payment_method' => 'mpesa_stk']);

        $oldShortcodeType = Setting::get('subscription_paybill_type');
        if ($oldShortcodeType && ! Setting::get('mpesa_shortcode_type')) {
            Setting::set('mpesa_shortcode_type', $oldShortcodeType);
        }

        $oldCallbackUrl = Setting::get('mpesa_callback_url');
        if ($oldCallbackUrl && ! Setting::get('mpesa_callback_domain')) {
            $parsed = parse_url((string) $oldCallbackUrl);
            if (! empty($parsed['scheme']) && ! empty($parsed['host'])) {
                $domain = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');
                Setting::set('mpesa_callback_domain', $domain);
            }
        }

        // Explicit defaults rather than relying on Setting::get()'s
        // call-site default forever — an admin browsing raw Settings should
        // see these exist, not infer them from code.
        if (Setting::get('mpesa_gateway_enabled') === null) {
            Setting::set('mpesa_gateway_enabled', '1');
        }
        if (Setting::get('sms_topups_enabled') === null) {
            Setting::set('sms_topups_enabled', '1');
        }
        if (Setting::get('subscription_payments_enabled') === null) {
            Setting::set('subscription_payments_enabled', '1');
        }
        if (Setting::get('subscription_advance_payments_enabled') === null) {
            // Off by default — advance payments carry the "schedule it for
            // the enforcement date, don't consume the free period" business
            // logic (Stage 3-9 item 5); an admin opts in deliberately.
            Setting::set('subscription_advance_payments_enabled', '0');
        }
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'gateway', 'provider_reference']);
        });
    }
};
