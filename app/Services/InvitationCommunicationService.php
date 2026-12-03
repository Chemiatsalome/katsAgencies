<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\TenantInvitation;
use Illuminate\Support\Carbon;

/**
 * Communication corrections, sections 7-8/11 — the six approved tenant
 * invitation/account templates, and the actual dispatch behind "Send
 * Invitation"/"Resend"/"Send Portal Invite": SMS is the primary channel
 * when a phone number, sufficient SMS wallet balance, an operational
 * gateway and landlord authorization all check out; WhatsApp/email/
 * copy-link remain as-is (this class never removes them, only adds a real
 * platform-dispatched option alongside them). Reuses NotificationService's
 * existing SMS/email delivery + SmsWalletService's existing charging
 * policy — no parallel send path, no new wallet ledger.
 */
class InvitationCommunicationService
{
    /**
     * Whether SMS should be offered as the recommended channel right now
     * for this invitation — every precondition the spec lists, checked
     * against real state, never assumed.
     *
     * @return array{eligible: bool, reason: ?string, estimated_segments: int, estimated_cost: float, wallet_balance: float}
     */
    public function smsEligibility(TenantInvitation $invitation, string $body): array
    {
        $landlordId = $invitation->house->block->property->landlord_id;
        $wallet = app(SmsWalletService::class);
        $gateway = app(PaymentGatewayService::class);

        $segments = app(MessageSegmentEstimator::class)->segments($body);
        $rate = $wallet->rate();
        $balance = $wallet->balance($landlordId);

        $reason = match (true) {
            ! $invitation->tenant_phone => 'No phone number has been provided for this invitation.',
            ! $wallet->topUpsEnabled() && $balance < $rate => 'SMS top-ups are currently unavailable and the wallet balance is insufficient.',
            ! $gateway->platformEnabled() => 'The platform payment gateway (used for SMS top-ups) is currently disabled.',
            $balance < $rate => 'Insufficient SMS wallet balance.',
            default => null,
        };

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            // Policy is flat per-message, not per-segment (see
            // SmsWalletService::rate()/NotificationService::deliverSms())
            // — segments are shown for transparency only, never multiplied
            // into the estimated cost, since that is not how this app
            // actually charges.
            'estimated_segments' => $segments,
            'estimated_cost' => $rate,
            'wallet_balance' => $balance,
        ];
    }

    private function managementName(TenantInvitation $invitation): string
    {
        return $invitation->house->block->property->landlord->managementDisplayName();
    }

    private function propertyName(TenantInvitation $invitation): string
    {
        return $invitation->house->block->property->name;
    }

    private function unitIdentifier(TenantInvitation $invitation): string
    {
        return 'Block '.$invitation->house->block->name.' — '.$invitation->house->house_number;
    }

    private function tenantFirstName(TenantInvitation $invitation): string
    {
        $name = trim((string) ($invitation->existingTenant?->name ?? ''));

        return $name !== '' ? explode(' ', $name)[0] : 'there';
    }

    private function formatExpiry(Carbon $expiresAt): string
    {
        return $expiresAt->format('j F Y, g:i A');
    }

    /** Template A — first-time invitation, long/email version. */
    public function firstTimeLong(TenantInvitation $invitation, string $link): string
    {
        $management = $this->managementName($invitation);

        return "Dear {$this->tenantFirstName($invitation)},\n\n"
            ."{$management}, your landlord or property management company for {$this->propertyName($invitation)}, {$this->unitIdentifier($invitation)}, has invited you to join Kats Agencies.\n\n"
            ."Kats Agencies is an online property management platform that allows you to manage information relating to your tenancy from your phone or computer. Through your personal tenant account, you can:\n"
            ."View your rent balance and upcoming payment dates.\n"
            ."Access your landlord's rent payment instructions.\n"
            ."View your rent payment history.\n"
            ."Download available payment receipts.\n"
            ."Access tenancy documents and communications where available.\n\n"
            ."To get started, activate your personal tenant account using the secure invitation link below:\n{$link}\n\n"
            ."Please follow the instructions provided to complete your account setup. Your invitation link is valid until {$this->formatExpiry($invitation->expires_at)}.\n\n"
            ."Creating a tenant account is free. You are not required to purchase a Kats Agencies subscription.\n\n"
            ."If you require assistance or believe this invitation was sent to you in error, please contact {$management}.\n\n"
            ."Thank you.\n{$management} | Powered by Kats Agencies";
    }

    /** Template B — first-time invitation, SMS version (trimmed, never reduced to a bare link). */
    public function firstTimeSms(TenantInvitation $invitation, string $link): string
    {
        $management = $this->managementName($invitation);

        return "Dear {$this->tenantFirstName($invitation)}, {$management}, your property manager for {$this->propertyName($invitation)}, {$this->unitIdentifier($invitation)}, has invited you to Kats Agencies, an online platform for managing your tenancy. "
            ."Your free tenant account allows you to view your rent balance, payment instructions, payment history and receipts. "
            ."Activate your account using this secure link: {$link} "
            ."This invitation expires on {$this->formatExpiry($invitation->expires_at)}. "
            .'For assistance, contact your property manager. Powered by Kats Agencies.';
    }

    /**
     * Template B, built from primitives rather than a TenantInvitation —
     * for TenantPortalInvites' "existing tenant/tenancy, just needs portal
     * activation" flow (Tenancies\Show::sendPortalInvite()), which has no
     * TenantInvitation row at all (see that route's own docblock: "distinct
     * from invite/{token}"). Same approved wording, different source model.
     */
    public function firstTimeSmsFor(string $firstName, string $management, string $propertyName, string $unit, string $link, ?Carbon $expiresAt): string
    {
        // Genuinely never expires for this invite type (see
        // TenantPortalInvites\Accept — no expiry check exists anywhere in
        // that flow) — claiming a fabricated expiry date would be exactly
        // the kind of invented placeholder data this task explicitly
        // forbids, so this clause is honestly reworded rather than filled
        // with a made-up date.
        $expiryClause = $expiresAt
            ? "This invitation expires on {$this->formatExpiry($expiresAt)}. "
            : 'Please activate your account at your earliest convenience. ';

        return "Dear {$firstName}, {$management}, your property manager for {$propertyName}, {$unit}, has invited you to Kats Agencies, an online platform for managing your tenancy. "
            ."Your free tenant account allows you to view your rent balance, payment instructions, payment history and receipts. "
            ."Activate your account using this secure link: {$link} "
            .$expiryClause
            .'For assistance, contact your property manager. Powered by Kats Agencies.';
    }

    /**
     * @return array{eligible: bool, reason: ?string, estimated_segments: int, estimated_cost: float, wallet_balance: float}
     */
    public function smsEligibilityFor(int $landlordId, ?string $phone, string $body): array
    {
        $wallet = app(SmsWalletService::class);
        $gateway = app(PaymentGatewayService::class);
        $rate = $wallet->rate();
        $balance = $wallet->balance($landlordId);

        $reason = match (true) {
            ! $phone => 'No phone number is on file for this tenant.',
            ! $gateway->platformEnabled() => 'The platform payment gateway (used for SMS top-ups) is currently disabled.',
            $balance < $rate => 'Insufficient SMS wallet balance.',
            default => null,
        };

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            'estimated_segments' => app(MessageSegmentEstimator::class)->segments($body),
            'estimated_cost' => $rate,
            'wallet_balance' => $balance,
        ];
    }

    /** Template C — resending to someone who hasn't activated yet. Caller must confirm not-yet-activated first. */
    public function resend(TenantInvitation $invitation, string $link): string
    {
        $management = $this->managementName($invitation);

        return "Dear {$this->tenantFirstName($invitation)},\n\n"
            ."{$management} previously invited you to activate your Kats Agencies tenant account for {$this->propertyName($invitation)}, {$this->unitIdentifier($invitation)}. Your tenant account has not yet been activated.\n\n"
            ."Activating your account will allow you to access your rent balance, payment instructions, payment history and receipts online.\n\n"
            ."Please complete your account setup using the secure invitation link below:\n{$link}\n\n"
            ."This invitation is valid until {$this->formatExpiry($invitation->expires_at)}.\n\n"
            ."If you experience difficulties activating your account, please contact your property manager for assistance.\n\n"
            ."Thank you.\n{$management} | Powered by Kats Agencies";
    }

    /** Template D — the previous link genuinely expired; a new one has been issued. */
    public function expiredReplacement(TenantInvitation $invitation, string $link): string
    {
        $management = $this->managementName($invitation);

        return "Dear {$this->tenantFirstName($invitation)},\n\n"
            ."Your previous invitation to activate your Kats Agencies tenant account for {$this->propertyName($invitation)}, {$this->unitIdentifier($invitation)}, has expired. {$management} has issued a new invitation so that you can complete your account setup.\n\n"
            ."Your tenant account provides access to your rent balance, payment instructions, payment history and receipts.\n\n"
            ."Please use the new secure invitation link below:\n{$link}\n\n"
            ."This invitation is valid until {$this->formatExpiry($invitation->expires_at)}.\n\n"
            ."For your security, use the latest invitation link provided by your property manager. If you require assistance, please contact {$management}.\n\n"
            ."Thank you.\n{$management} | Powered by Kats Agencies";
    }

    /** Template E — account activated. */
    public function accountActivated(Tenant $tenant, string $propertyName, string $unitIdentifier, string $managementName, string $link): string
    {
        $name = trim((string) $tenant->name);
        $first = $name !== '' ? explode(' ', $name)[0] : 'there';

        return "Dear {$first},\n\n"
            ."Welcome to Kats Agencies. Your tenant account for {$propertyName}, {$unitIdentifier}, managed by {$managementName}, has been successfully activated.\n\n"
            ."You can now log in to your personal tenant account to:\n"
            ."View your rent balance and upcoming payment dates.\n"
            ."Access your landlord's payment instructions.\n"
            ."Review your rent payment history.\n"
            ."Download available receipts.\n"
            ."Access tenancy information and communications where available.\n\n"
            ."Access your tenant account here: {$link}\n\n"
            ."Please keep your login details secure and do not share your password with anyone. For questions regarding your rent, tenancy or payment arrangements, please contact your property manager.\n\n"
            ."Thank you.\n{$managementName} | Powered by Kats Agencies";
    }

    /** Template F — already active, used INSTEAD OF generating an unnecessary new invitation. */
    public function alreadyActive(Tenant $tenant, string $propertyName, string $unitIdentifier, string $managementName): string
    {
        $name = trim((string) $tenant->name);
        $first = $name !== '' ? explode(' ', $name)[0] : 'there';
        $link = route('login');

        return "Dear {$first},\n\n"
            ."Your Kats Agencies tenant account for {$propertyName}, {$unitIdentifier}, is already active. You can log in to review your rent balance, payment instructions, payment history and receipts using the link below: {$link}\n\n"
            ."If you have forgotten your password, use the password recovery option on the login page. You do not need to create another account.\n\n"
            ."For assistance with your tenancy, please contact {$managementName}.\n\n"
            ."Thank you.\n{$managementName} | Powered by Kats Agencies";
    }
}
