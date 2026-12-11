<?php

namespace App\Support;

/**
 * The catalogue of communication EVENTS this app actually sends, and their
 * original default wording — the code-defined counterpart to
 * App\Models\CommunicationTemplateOverride (which only ever stores a
 * DEVIATION from what's defined here, never the catalogue itself). This is
 * deliberately a static PHP registry, not a database table: the set of
 * events this app can trigger is a code fact (a new event needs a new
 * delivery call site regardless), and every default below is the EXACT
 * existing wording already live in this app before the Communication
 * Template Centre existed — ported here verbatim from
 * App\Services\RentCommunicationService, App\Mail\*, and the various
 * Console\Commands that build a notification body inline. Nothing here
 * invents new wording.
 *
 * 'scope':
 *   - 'landlord_overridable' — a landlord may override the platform
 *     default for their own tenants; an administrator may edit the
 *     platform-wide default itself, which every landlord who has not set
 *     their own override still falls back to.
 *   - 'platform_only' — editable by an administrator; no per-landlord
 *     override exists (the message is not about one landlord's own
 *     tenant-facing wording, e.g. a landlord's own account-status
 *     notice, or there genuinely is no "landlord" party involved).
 *   - 'protected' — not editable by anyone through this centre. Shown
 *     read-only with 'protected_reason' explaining why (almost always: it
 *     carries a live security link/token, a real-time financial/
 *     verification status, or is a one-off operational action rather than
 *     a recurring business communication).
 *
 * 'editor_type':
 *   - 'plain' — matches how this event is actually delivered today: ONE
 *     plain-text body reused verbatim across in_app/email/sms (see
 *     NotificationService::notify()/notifyPropertyStakeholders() — email
 *     delivery wraps it in the shared GenericNotificationMail layout as
 *     plain text, never HTML, today). The template editor offers a plain
 *     textarea, not Quill, for these — introducing rich HTML into a
 *     channel that has never rendered HTML would be a bigger change than
 *     this task asks for, and plain text is what SMS/in-app need anyway.
 *   - 'html' — a standalone branded HTML email with its own Mailable/Blade
 *     view (the four App\Mail\LandlordApplication*Mail classes). The
 *     editable portion is the body HTML region only ($bodyHtml in each of
 *     those views); each view's own fixed shell (logo badge, footer
 *     tagline) and any login/verification CTA button stay outside what's
 *     editable — both are always built from the real URL for that
 *     recipient, never from customisable content.
 */
class CommunicationTemplateCatalog
{
    public const SCOPE_LANDLORD_OVERRIDABLE = 'landlord_overridable';

    public const SCOPE_PLATFORM_ONLY = 'platform_only';

    public const SCOPE_PROTECTED = 'protected';

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        return array_merge(
            self::rentAndPaymentTemplates(),
            self::tenancyTemplates(),
            self::maintenanceTemplates(),
            self::accountAndSubscriptionTemplates(),
            self::onboardingEmailTemplates(),
            self::protectedTemplates(),
        );
    }

    public static function find(string $key): ?array
    {
        return self::definitions()[$key] ?? null;
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::definitions());
    }

    /** @return string[] distinct category labels, in display order */
    public static function categories(): array
    {
        return array_values(array_unique(array_map(fn (array $d) => $d['category'], self::definitions())));
    }

    /** Fictional sample data for every preview pane across the catalogue — never real tenant/landlord data. */
    public static function sampleTokens(): array
    {
        return [
            'tenant_first_name' => 'Jane',
            'management_name' => 'Acacia Properties Ltd',
            'property_name' => 'Acacia Heights',
            'unit' => 'Block A — A3',
            'amount_due' => 'KSh 15,000.00',
            'period' => 'March 2026',
            'due_date' => '5 March 2026',
            'portal_link' => 'https://app.katsagencies.com/tenant/rent',
            'days_overdue' => '4',
            'late_fee_amount' => 'KSh 750.00',
            'total_payable' => 'KSh 15,750.00',
            'total_outstanding' => 'KSh 42,000.00',
            'periods_summary' => 'January 2026 (KSh 15,000.00), February 2026 (KSh 15,000.00)',
            'remaining_balance' => 'KSh 7,500.00',
            'amount_paid' => 'KSh 15,000.00',
            'payment_reference' => 'QGH7T2K9XJ',
            'payment_date' => '2 March 2026',
            'payment_history_link' => 'https://app.katsagencies.com/tenant/payments',
            'reason' => 'the transaction reference could not be matched to a received payment',
            'tenant_name' => 'Jane Wanjiru',
            'days_remaining' => '5',
            'review_date' => '20 March 2026',
            'task_description' => 'Leaking kitchen tap',
            'contact_line' => ' For questions about this, contact Kats Agencies administration at support@katsagencies.com.',
            'reason_text' => 'Repeated late rent payments.',
            'enforcement_date' => '1 April 2026',
            'applicant_name' => 'John Otieno',
            'login_url' => 'https://app.katsagencies.com/login',
            'verification_url' => 'https://app.katsagencies.com/verify-email/abc123',
            'contact_email' => 'support@katsagencies.com',
            'rejection_reason' => 'We were unable to verify the supplied business details.',
        ];
    }

    private static function rentAndPaymentTemplates(): array
    {
        $category = 'Rent & Payments';
        $recipient = 'Tenant';
        $channels = ['email', 'sms', 'in_app'];

        $portalVars = [
            'tenant_first_name' => true, 'management_name' => true, 'property_name' => true,
            'unit' => true, 'due_date' => true, 'amount_due' => true, 'period' => true, 'portal_link' => true,
        ];

        return [
            'rent_reminder_upcoming' => [
                'label' => 'Rent Reminder — Upcoming', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Reminds a tenant that rent is due soon, before the due date.',
                'trigger' => 'Automatically, on each of the landlord\'s configured "days before due date" reminder days; also sendable manually from the tenant\'s rent ledger.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars($portalVars),
                'default_subject' => 'Upcoming Rent Reminder',
                'default_content' => "Dear {{tenant_first_name}},\n\nThis is a friendly reminder from {{management_name}} that your rent payment of {{amount_due}} for {{period}} at {{property_name}}, {{unit}}, is due on {{due_date}}.\n\nKindly arrange payment on or before the due date. To view your rent statement, confirm the amount payable and access your landlord's payment instructions, log in to your Kats Agencies tenant account: {{portal_link}}\n\nIf you have already made this payment, please check whether it has been reflected in your account or contact your property manager for assistance.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'rent_reminder_due_today' => [
                'label' => 'Rent Reminder — Due Today', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells a tenant that rent is due today.',
                'trigger' => 'Automatically, on the rent due date itself; also sendable manually.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars($portalVars),
                'default_subject' => 'Rent Due Today',
                'default_content' => "Dear {{tenant_first_name}},\n\nYour rent payment of {{amount_due}} for {{period}} at {{property_name}}, {{unit}}, is due today, {{due_date}}.\n\nKindly make your payment using the payment instructions provided by your landlord. You can view your outstanding balance, payment instructions and payment history through your Kats Agencies tenant account: {{portal_link}}\n\nIf you have already paid, please confirm that the payment has been reflected in your account. For assistance, contact {{management_name}}.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'rent_reminder_overdue' => [
                'label' => 'Rent Reminder — Overdue', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells a tenant that a rent payment is now overdue (no late fee charged).',
                'trigger' => 'Automatically, once a rent charge passes its due date unpaid; also sendable manually.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars(array_merge($portalVars, ['days_overdue' => true])),
                'default_subject' => 'Overdue Rent Reminder',
                'default_content' => "Dear {{tenant_first_name}},\n\nOur records indicate that your rent payment for {{period}} at {{property_name}}, {{unit}}, remains outstanding.\n\nOutstanding rent: {{amount_due}}\nOriginal payment due date: {{due_date}}\nDays overdue: {{days_overdue}}\n\nKindly arrange settlement of the outstanding balance as soon as possible. Log in to your Kats Agencies tenant account to review your rent statement, confirm the outstanding amount and access your landlord's payment instructions: {{portal_link}}\n\nIf you have already made payment and it has not been reflected in your account, please contact your property manager for assistance.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'rent_reminder_overdue_latefee' => [
                'label' => 'Rent Reminder — Overdue With Late Fee', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells a tenant that a rent payment is overdue and a late fee has been charged.',
                'trigger' => 'Automatically, once a late fee has been applied to an overdue rent charge; also sendable manually.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars(array_merge($portalVars, ['late_fee_amount' => true, 'total_payable' => true])),
                'default_subject' => 'Overdue Rent — Late Fee Applied',
                'default_content' => "Dear {{tenant_first_name}},\n\nYour rent payment for {{period}} at {{property_name}}, {{unit}}, was due on {{due_date}} and remains outstanding.\n\nOutstanding rent: {{amount_due}}\nApplicable late fee: {{late_fee_amount}}\nTotal amount payable: {{total_payable}}\n\nThe late fee has been applied in accordance with the applicable terms of your tenancy agreement. Kindly review and settle the outstanding balance.\n\nYour Kats Agencies tenant account contains a breakdown of your rent, applicable charges and payment instructions: {{portal_link}}\n\nIf you have questions regarding the charges, please contact your property manager.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'rent_reminder_multi_period' => [
                'label' => 'Rent Reminder — Multiple Outstanding Periods', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells a tenant they have more than one unpaid billing period outstanding.',
                'trigger' => 'Automatically, whenever a tenant has more than one outstanding rent charge at once; also sendable manually.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'total_outstanding' => true, 'periods_summary' => true, 'portal_link' => true,
                ]),
                'default_subject' => 'Multiple Outstanding Rent Periods',
                'default_content' => "Dear {{tenant_first_name}},\n\nOur records indicate that you have outstanding rent payments for multiple billing periods at {{property_name}}, {{unit}}.\n\nTotal outstanding rent: {{total_outstanding}}\nOutstanding billing periods: {{periods_summary}}\n\nKindly review and arrange settlement of your outstanding rent. Your Kats Agencies tenant account provides a detailed breakdown of each outstanding billing period, previous payments, remaining balances and your landlord's payment instructions.\n\nView your rent statement here: {{portal_link}}\n\nIf you believe any payment has not been correctly recorded, please contact your property manager with the relevant payment details.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'rent_reminder_partial' => [
                'label' => 'Rent Reminder — Partial Payment', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Thanks a tenant for a partial rent payment and reminds them of the remaining balance.',
                'trigger' => 'Automatically, whenever a rent charge is partially (not fully) paid; also sendable manually.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'period' => true, 'amount_due' => true, 'amount_paid' => true, 'remaining_balance' => true,
                    'due_date' => true, 'portal_link' => true,
                ]),
                'default_subject' => 'Partial Rent Payment Reminder',
                'default_content' => "Dear {{tenant_first_name}},\n\nThank you for your recent rent payment for {{property_name}}, {{unit}}. Our records indicate that your rent for {{period}} has been partially paid.\n\nOriginal rent amount: {{amount_due}}\nPayments received: {{amount_paid}}\nRemaining outstanding balance: {{remaining_balance}}\nPayment due date: {{due_date}}\n\nKindly arrange payment of the remaining balance. You can review your payment history, outstanding balance and payment instructions through your Kats Agencies tenant account: {{portal_link}}\n\nFor any questions regarding your rent statement, please contact your property manager.\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'payment_confirmation_submitted' => [
                'label' => 'Payment Confirmation — Submitted, Awaiting Verification', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Acknowledges a manually-reported rent payment that has not yet been verified.',
                'trigger' => 'Automatically, immediately after a tenant submits a manual/offline rent payment record.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'amount_due' => true, 'payment_reference' => true, 'payment_date' => true, 'payment_history_link' => true,
                ]),
                'default_subject' => 'Payment Submitted — Awaiting Verification',
                'default_content' => "Dear {{tenant_first_name}},\n\nYour rent payment submission of {{amount_due}} for {{property_name}}, {{unit}}, has been received.\n\nPayment reference: {{payment_reference}}\nSubmission date: {{payment_date}}\n\nYour payment is currently awaiting verification and has not yet been confirmed against your rent balance. You will receive a confirmation once the payment has been successfully verified.\n\nYou can track the status of your payment through your Kats Agencies tenant account: {{payment_history_link}}\n\nPlease retain your payment confirmation or transaction reference for your records. For assistance, contact your property manager.\n\n{{management_name}} | Powered by Kats Agencies",
            ],
            'payment_confirmation_settled' => [
                'label' => 'Payment Confirmation — Fully Settled', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Confirms a rent payment that fully settles the billing period.',
                'trigger' => 'Automatically, once a verified payment fully settles a tenant\'s rent for a billing period.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'amount_due' => true, 'payment_date' => true, 'payment_reference' => true, 'period' => true, 'payment_history_link' => true,
                ]),
                'default_subject' => 'Rent Payment Confirmed — Fully Settled',
                'default_content' => "Dear {{tenant_first_name}},\n\nWe confirm receipt of your rent payment of {{amount_due}} for {{property_name}}, {{unit}}.\n\nPayment date: {{payment_date}}\nPayment reference: {{payment_reference}}\n\nYour rent for {{period}} has been fully settled.\n\nYou can view your updated rent statement and download your payment receipt through your Kats Agencies tenant account: {{payment_history_link}}\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'payment_confirmation_balance_remaining' => [
                'label' => 'Payment Confirmation — Balance Remaining', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Confirms a rent payment that only partially settles the billing period.',
                'trigger' => 'Automatically, once a verified payment is recorded but a balance remains.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'amount_due' => true, 'payment_date' => true, 'payment_reference' => true, 'remaining_balance' => true, 'payment_history_link' => true,
                ]),
                'default_subject' => 'Rent Payment Confirmed — Balance Remaining',
                'default_content' => "Dear {{tenant_first_name}},\n\nWe confirm receipt of your rent payment of {{amount_due}} for {{property_name}}, {{unit}}.\n\nPayment date: {{payment_date}}\nPayment reference: {{payment_reference}}\nRemaining outstanding rent: {{remaining_balance}}\n\nYour payment has been recorded against your rent account. Kindly arrange settlement of the remaining outstanding balance.\n\nYou can view your updated rent statement, payment history and receipt through your Kats Agencies tenant account: {{payment_history_link}}\n\nThank you.\n{{management_name}} | Powered by Kats Agencies",
            ],
            'payment_unverified' => [
                'label' => 'Payment Could Not Be Verified', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells a tenant that a submitted payment could not be verified.',
                'trigger' => 'Automatically, when a submitted manual payment is reviewed and rejected/disputed.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => $channels,
                'variables' => self::vars([
                    'tenant_first_name' => true, 'management_name' => true, 'property_name' => true, 'unit' => true,
                    'amount_due' => true, 'payment_reference' => true, 'reason' => true, 'payment_history_link' => true,
                ]),
                'default_subject' => 'Payment Could Not Be Verified',
                'default_content' => "Dear {{tenant_first_name}},\n\nWe were unable to verify your submitted rent payment of {{amount_due}} for {{property_name}}, {{unit}}.\n\nPayment reference: {{payment_reference}}\nReason: {{reason}}\n\nThe submitted payment has not been credited to your rent account. If the money has already been deducted from your payment account, please do not make another payment until you have confirmed the status of the original transaction with your property manager or payment provider.\n\nYou can review your payment submission and its current status here: {{payment_history_link}}\n\nPlease contact your property manager for assistance.\n\n{{management_name}} | Powered by Kats Agencies",
            ],
        ];
    }

    private static function tenancyTemplates(): array
    {
        $category = 'Tenancy';

        return [
            'tenancy_lease_expiring_tenant' => [
                'label' => 'Lease Expiring Soon — Tenant', 'category' => $category, 'recipient' => 'Tenant',
                'description' => 'Tells a tenant their tenancy agreement is expiring soon.',
                'trigger' => 'Automatically, a configured number of days before a tenancy\'s lease end date.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars(['days_remaining' => true]),
                'default_subject' => 'Tenancy Agreement Expiring Soon',
                'default_content' => 'Your tenancy agreement expires in {{days_remaining}} days.',
            ],
            'tenancy_renewal_due_tenant' => [
                'label' => 'Tenancy Renewal Review Due — Tenant', 'category' => $category, 'recipient' => 'Tenant',
                'description' => 'Tells a tenant their tenancy is due for a renewal review.',
                'trigger' => 'Automatically, when a tenancy reaches its configured renewal review point.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars([]),
                'default_subject' => 'Your Tenancy Is Due for Renewal Review',
                'default_content' => 'Your tenancy is approaching its renewal review. You can request a renewal from your My Tenancy page.',
            ],
            'tenancy_lease_expiring_landlord' => [
                'label' => 'Lease Expiring Soon — Landlord/Managers', 'category' => $category, 'recipient' => 'Landlord and eligible managers',
                'description' => 'Alerts the landlord (and managers with tenancy-view access) that a tenant\'s lease is expiring soon.',
                'trigger' => 'Automatically, a configured number of days before a tenancy\'s lease end date.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['in_app'],
                'variables' => self::vars(['tenant_name' => true, 'property_name' => true, 'unit' => true, 'days_remaining' => true]),
                'default_subject' => 'Lease Expiring Soon',
                'default_content' => "{{tenant_name}}'s lease at {{property_name}} — {{unit}} expires in {{days_remaining}} day(s).",
            ],
            'tenancy_renewal_due_landlord' => [
                'label' => 'Tenancy Renewal Review Due — Landlord/Managers', 'category' => $category, 'recipient' => 'Landlord and eligible managers',
                'description' => 'Alerts the landlord (and managers with tenancy-view access) that a tenancy is due for a renewal review.',
                'trigger' => 'Automatically, when a tenancy reaches its configured renewal review point.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['in_app'],
                'variables' => self::vars(['tenant_name' => true, 'property_name' => true, 'unit' => true]),
                'default_subject' => 'Tenancy Renewal Review Due',
                'default_content' => "{{tenant_name}}'s tenancy at {{property_name}} — {{unit}} is due for a renewal review.",
            ],
        ];
    }

    private static function maintenanceTemplates(): array
    {
        return [
            'maintenance_resolved' => [
                'label' => 'Maintenance Request Resolved', 'category' => 'Maintenance', 'recipient' => 'Tenant',
                'description' => 'Tells a tenant their maintenance request has been resolved.',
                'trigger' => 'Automatically, when a landlord/manager marks a maintenance task resolved.',
                'scope' => self::SCOPE_LANDLORD_OVERRIDABLE, 'editor_type' => 'plain', 'channels' => ['in_app'],
                'variables' => self::vars([]),
                'default_subject' => 'Maintenance Request Update',
                'default_content' => 'Your maintenance request has been resolved.',
            ],
        ];
    }

    private static function accountAndSubscriptionTemplates(): array
    {
        $category = 'Account & Subscription';

        return [
            'landlord_account_suspended' => [
                'label' => 'Landlord Account Suspended', 'category' => $category, 'recipient' => 'Landlord',
                'description' => 'Tells a landlord their account has been suspended by Kats Agencies administration.',
                'trigger' => 'Automatically, when an administrator suspends a landlord account.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars(['reason_text' => true, 'contact_line' => false]),
                'default_subject' => 'Your Account Status Has Changed',
                'default_content' => 'Your Kats Agencies account has been suspended by Kats Agencies administration. Reason: {{reason_text}}.{{contact_line}}',
            ],
            'landlord_account_deactivated' => [
                'label' => 'Landlord Account Deactivated', 'category' => $category, 'recipient' => 'Landlord',
                'description' => 'Tells a landlord their account has been deactivated by Kats Agencies administration.',
                'trigger' => 'Automatically, when an administrator deactivates a landlord account.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars(['reason_text' => true, 'contact_line' => false]),
                'default_subject' => 'Your Account Status Has Changed',
                'default_content' => 'Your Kats Agencies account has been deactivated by Kats Agencies administration. Reason: {{reason_text}}.{{contact_line}}',
            ],
            'landlord_account_reinstated' => [
                'label' => 'Landlord Account Reinstated', 'category' => $category, 'recipient' => 'Landlord',
                'description' => 'Tells a landlord their account is active again.',
                'trigger' => 'Automatically, when an administrator reinstates a previously-suspended landlord account.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars([]),
                'default_subject' => 'Your Account Is Active Again',
                'default_content' => 'Your Kats Agencies account is active again.',
            ],
            'subscription_enforcement_reminder' => [
                'label' => 'Subscription Enforcement Coming Up', 'category' => $category, 'recipient' => 'Landlord',
                'description' => 'Warns a landlord that subscription enforcement begins soon.',
                'trigger' => 'Automatically, on each configured reminder day before subscription enforcement begins.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'plain', 'channels' => ['email', 'in_app'],
                'variables' => self::vars(['enforcement_date' => true, 'days_remaining' => true]),
                'default_subject' => 'Subscription Enforcement Coming Up',
                'default_content' => 'Starting {{enforcement_date}} ({{days_remaining}} day(s) from now), continuing to use some platform features will require an active Kats Agencies subscription. See your Subscription page for plans and payment instructions.',
            ],
        ];
    }

    private static function onboardingEmailTemplates(): array
    {
        $category = 'Onboarding';
        $recipient = 'Prospective/applicant landlord';

        return [
            'landlord_application_received' => [
                'label' => 'Landlord Application Received', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Acknowledges receipt of a new landlord application.',
                'trigger' => 'Automatically, immediately after a prospective landlord submits an application.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'html', 'channels' => ['email'],
                'variables' => self::vars(['applicant_name' => true]),
                'default_subject' => 'We’ve Received Your Kats Agencies Application',
                'default_content' => "<h2>Application Received</h2><p>Hi {{applicant_name}},</p><p>Thanks for registering to list properties on Kats Agencies. We've received your application and it's now with our team for review.</p><p>In the meantime, please confirm your email address using the separate verification link we just sent you — you'll need both that and our team's approval before you can log in.</p><p>You'll get another email as soon as a decision is made — usually within a short while.</p>",
            ],
            'landlord_application_approved' => [
                'label' => 'Landlord Application Approved', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells an applicant their landlord application was approved. The "Log In" button below this text always links to the real login page and is not itself editable.',
                'trigger' => 'Automatically, when an administrator approves a landlord application whose email is already verified.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'html', 'channels' => ['email'],
                'variables' => self::vars(['applicant_name' => true, 'login_url' => false]),
                'default_subject' => 'Your Kats Agencies Account Is Approved',
                'default_content' => "<h2>You're Approved!</h2><p>Hi {{applicant_name}},</p><p>Good news — your Kats Agencies landlord account has been approved. You can log in now and start setting up your properties, units, and tenants.</p>",
            ],
            'landlord_application_approved_pending_verification' => [
                'label' => 'Landlord Application Approved — Pending Verification', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells an applicant their application was approved, pending email verification. The "Verify Your Email" button below this text always links to that applicant\'s own real, time-limited verification link and is not itself editable.',
                'trigger' => 'Automatically, when an administrator approves a landlord application whose email is not yet verified.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'html', 'channels' => ['email'],
                'variables' => self::vars(['applicant_name' => true, 'verification_url' => false]),
                'default_subject' => 'Your Kats Agencies Account Is Approved — One Step Left',
                'default_content' => "<h2>You're Approved — One Step Left</h2><p>Hi {{applicant_name}},</p><p>Good news — your Kats Agencies landlord account has been approved. Before you can log in, we just need you to confirm the email address you registered with.</p><p>Once verified, your account activates automatically and you can log in right away — no further action needed.</p>",
            ],
            'landlord_application_rejected' => [
                'label' => 'Landlord Application Rejected', 'category' => $category, 'recipient' => $recipient,
                'description' => 'Tells an applicant their landlord application was not approved.',
                'trigger' => 'Automatically, when an administrator rejects a landlord application.',
                'scope' => self::SCOPE_PLATFORM_ONLY, 'editor_type' => 'html', 'channels' => ['email'],
                'variables' => self::vars(['applicant_name' => true, 'rejection_reason' => true, 'contact_email' => true]),
                'default_subject' => 'About Your Kats Agencies Landlord Application',
                'default_content' => "<h2>Your Landlord Application</h2><p>Hi {{applicant_name}},</p><p>Thanks for registering to list properties on Kats Agencies. After review, we're not able to activate this application right now.</p><div><p><strong>Reason given:</strong></p><p>{{rejection_reason}}</p></div><p>If this doesn't look right, or you'd like us to take another look, reply to this email or reach out directly at <a href=\"mailto:{{contact_email}}\">{{contact_email}}</a> — let us know the reason above and we can advise what to correct before you register again.</p>",
            ],
        ];
    }

    private static function protectedTemplates(): array
    {
        $category = 'Protected System Communications';

        return [
            'tenant_invitation_first_time' => [
                'label' => 'Tenant Invitation (First Send)', 'category' => $category, 'recipient' => 'Prospective tenant',
                'description' => 'Invites a prospective tenant to activate their account via SMS.',
                'trigger' => 'Automatically, when a landlord/manager invites a tenant.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['sms'],
                'protected_reason' => 'Carries a live, time-limited account-activation link (a security token). Editable wording around that link could make the activation flow confusing or be used to disguise a different link; the full message is kept as a single verified unit.',
            ],
            'tenant_invitation_resend' => [
                'label' => 'Tenant Invitation (Resend)', 'category' => $category, 'recipient' => 'Prospective tenant',
                'description' => 'Re-sends an activation link to a tenant who has not yet activated their account.',
                'trigger' => 'Manually, when a landlord/manager resends an invitation.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['sms'],
                'protected_reason' => 'Carries a live account-activation link — see Tenant Invitation (First Send).',
            ],
            'tenant_invitation_replacement' => [
                'label' => 'Tenant Invitation (Replacement — Expired)', 'category' => $category, 'recipient' => 'Prospective tenant',
                'description' => 'Sends a fresh activation link after a previous one expired.',
                'trigger' => 'Automatically/manually, when an expired invitation is replaced.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['sms'],
                'protected_reason' => 'Carries a live account-activation link — see Tenant Invitation (First Send).',
            ],
            'tenant_account_activated' => [
                'label' => 'Tenant Account Activated', 'category' => $category, 'recipient' => 'Tenant',
                'description' => 'Confirms a tenant has successfully activated their account.',
                'trigger' => 'Automatically, immediately after a tenant completes account activation.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['email', 'in_app'],
                'protected_reason' => 'Composed in the same security-sensitive activation flow as the invitation itself (App\\Services\\InvitationCommunicationService); kept protected for consistency with the other invitation messages.',
            ],
            'admin_welcome' => [
                'label' => 'Administrator Welcome Email', 'category' => $category, 'recipient' => 'New administrator',
                'description' => 'Sends a newly-provisioned administrator their initial login details.',
                'trigger' => 'Manually, once, when an administrator account is created via the admin:create console command.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['email'],
                'protected_reason' => 'A one-off operational provisioning action carrying initial login credentials, not a recurring business communication — editable wording here is not worth the risk of someone obscuring or altering the credential it carries.',
            ],
            'payment_verification_status' => [
                'label' => 'Payment Verification / Dispute Notices', 'category' => $category, 'recipient' => 'Tenant or landlord',
                'description' => 'Covers M-Pesa callback discrepancies, payments needing manual verification, and payment disputes/corrections.',
                'trigger' => 'Automatically, from the M-Pesa payment callback and manual payment-review actions.',
                'scope' => self::SCOPE_PROTECTED, 'channels' => ['email', 'in_app'],
                'protected_reason' => 'States a real-time, authoritative payment/verification status. Allowing this wording to be edited risks a misleading transactional message about money — kept protected and always generated from the live payment record.',
            ],
        ];
    }

    /** @return array<string, array{required: bool, description: string}> */
    private static function vars(array $keys): array
    {
        $descriptions = [
            'tenant_first_name' => "Tenant's first name",
            'management_name' => "Landlord's management/display name",
            'property_name' => 'Property name',
            'unit' => 'Unit identifier (block and house/unit number)',
            'amount_due' => 'Amount due or paid, formatted as currency',
            'period' => 'Billing period, e.g. "March 2026"',
            'due_date' => 'Due date, formatted',
            'portal_link' => "Tenant's rent portal link",
            'days_overdue' => 'Number of days overdue',
            'late_fee_amount' => 'Applicable late fee, formatted as currency',
            'total_payable' => 'Outstanding rent plus late fee, formatted as currency',
            'total_outstanding' => 'Total outstanding across all periods, formatted as currency',
            'periods_summary' => 'Summary of each outstanding billing period and its amount',
            'remaining_balance' => 'Remaining outstanding balance after a payment, formatted as currency',
            'amount_paid' => 'Amount paid so far, formatted as currency',
            'payment_reference' => "Payment's reference/transaction number",
            'payment_date' => 'Date the payment was made or submitted, formatted',
            'payment_history_link' => "Tenant's payment history link",
            'reason' => 'Reason a payment could not be verified',
            'tenant_name' => "Tenant's full name",
            'days_remaining' => 'Number of days remaining',
            'applicant_name' => "Applicant's name",
            'login_url' => 'Link to the login page (always shown as a fixed button below the message; mentioning it in the text is optional)',
            'verification_url' => "Applicant's own time-limited email verification link (always shown as a fixed button below the message; mentioning it in the text is optional)",
            'contact_email' => 'Platform support contact email address',
            'rejection_reason' => 'The reason given for not approving the application',
            'reason_text' => 'The reason given for the account action',
            'contact_line' => 'Administrator contact sentence, only present when a contact email is configured (optional)',
            'enforcement_date' => 'Date subscription enforcement begins, formatted',
        ];

        $out = [];
        foreach ($keys as $key => $required) {
            $out[$key] = ['required' => (bool) $required, 'description' => $descriptions[$key] ?? $key];
        }

        return $out;
    }
}
