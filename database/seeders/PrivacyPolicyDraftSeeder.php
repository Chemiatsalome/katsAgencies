<?php

namespace Database\Seeders;

use App\Models\LegalDocument;
use Illuminate\Database\Seeder;

/**
 * Seeds the FIRST Privacy Policy as a DRAFT only — never published by this
 * seeder, and status is checked so it never overwrites or duplicates
 * anything an administrator has since created or edited in the Legal &
 * Compliance admin UI (Admin\Settings\LegalDocuments). It exists so the
 * business has a real, reviewable starting point informed by this
 * codebase's own actual data processing, instead of an empty text box.
 *
 * This content was prepared directly from the application's models,
 * migrations and config (User/Tenant/Manager PII fields, Document
 * categories and storage, the M-Pesa Daraja and Africa's Talking
 * integrations, spatie/activitylog, and config/legal.php) — nothing in it
 * invents a business practice, retention period, registration status or
 * compliance claim that isn't actually true of the code today. Several
 * matters are genuinely unknown from the code alone (data retention
 * periods, Office of the Data Protection Commissioner registration status,
 * a named Data Protection Officer, sub-processor list) and are marked
 * in-line with "[CONFIRM: ...]" placeholders — deliberately visible in the
 * admin editor so nobody mistakes this for a finished, reviewed document.
 * See the task's final completion report for the full list.
 *
 * Kenyan Data Protection Act, 2019 and ODPC-registration specifics are
 * referenced only in general terms below (the Act's existence and its
 * general categories of data-subject rights) — this is not, and is not a
 * substitute for, advice from a qualified Kenyan data-protection lawyer.
 */
class PrivacyPolicyDraftSeeder extends Seeder
{
    private const DRAFT_VERSION = '0.1-draft';

    public function run(): void
    {
        if (LegalDocument::ofType(LegalDocument::TYPE_PRIVACY_POLICY)->exists()) {
            return;
        }

        LegalDocument::createDraft(
            type: LegalDocument::TYPE_PRIVACY_POLICY,
            version: self::DRAFT_VERSION,
            content: $this->draftContent(),
            effectiveDate: now()->toDateString(),
            authorId: null,
        );
    }

    private function draftContent(): string
    {
        return <<<'HTML'
            <p><strong>DRAFT — not reviewed, not approved, not published. Prepared for business-owner review and professional legal review before any publication decision. Sections marked "[CONFIRM: ...]" record an open question this draft cannot answer on its own.</strong></p>

            <h2>1. Introduction and Scope</h2>
            <p>This Privacy Policy explains how {{platform_name}}, operated by {{business_name}} ({{legal_structure}}), collects, uses, stores and shares personal information when landlords, property managers, tenants and administrators use the platform.</p>
            <p>This Policy is a notice about how personal data is processed. It does not itself constitute consent to any specific processing activity where the Data Protection Act, 2019 (Kenya) requires consent to be obtained separately and for a specific purpose; where that applies, consent is captured at the point that specific processing actually happens, not by acknowledging this Policy.</p>

            <h2>2. Who Is Responsible for Your Data</h2>
            <p>{{platform_name}} is operated by {{business_name}}, registered under Business Registration No. {{registration_number}} on {{registration_date}}, proprietor {{proprietor}}.</p>
            <p>For account-level information about landlords, property managers and administrators who use the platform directly, {{business_name}} acts as the data controller.</p>
            <p>For tenant and property information that a landlord or their authorised manager enters into the platform, {{business_name}} acts as a data processor on that landlord's instructions, and the landlord is the data controller for their own tenants' information. [CONFIRM: this controller/processor characterisation, and whether a separate data-processing agreement with landlords is needed, should be confirmed with a qualified Kenyan data-protection lawyer before publication.]</p>

            <h2>3. Personal Information We Collect</h2>
            <p>Depending on your role, this may include:</p>
            <ul>
                <li><strong>Landlords, property owners and managers:</strong> full name, email address, phone number, national ID number, business name, property location, and account credentials.</li>
                <li><strong>Tenants:</strong> full name, business name (where applicable), phone number, email address, and ID number, provided by the landlord or manager who manages the tenancy, or by the tenant directly where the platform collects it from them.</li>
                <li><strong>All users:</strong> login activity and an audit trail of actions taken in the platform (who did what, and when), used for accountability and security.</li>
            </ul>

            <h2>4. Documents and Files You Upload</h2>
            <p>The platform allows uploading documents such as identification scans, signed lease/tenancy agreements, and payment or payout evidence, in connection with managing properties and tenancies. These are stored on the platform's file storage and are never served from a public, permanently-valid link — every download is authenticated and checked against who is actually entitled to see that specific document.</p>

            <h2>5. How We Use Personal Information</h2>
            <p>Personal information is used to: create and manage accounts; operate property, tenancy and rent-management features; record and reconcile payments; send account, tenancy and payment-related notifications; investigate reported misuse or security concerns; and comply with applicable legal obligations.</p>
            <p>{{platform_name}} does not sell personal information, and does not use it for third-party advertising.</p>

            <h2>6. Payments</h2>
            <p>Where a landlord enables M-Pesa payment collection, rent and other payments are processed through Safaricom's M-Pesa Daraja API, using the payment gateway configuration an administrator or landlord sets up. {{platform_name}} does not collect or hold tenant rental income itself — see the {{platform_name}} Terms and Conditions, Section 7. Payment processing with Safaricom involves sharing the transaction details necessary for Safaricom to process that specific payment (such as phone number and amount).</p>

            <h2>7. SMS and Email Communications</h2>
            <p>The platform can send SMS notifications (for example, payment or rent reminders) through Africa's Talking, a third-party SMS gateway, which receives the recipient's phone number and message content necessary to deliver that SMS. Email notifications are sent through the platform's configured email service provider. [CONFIRM: the production email provider, and whether Africa's Talking or any email provider stores message content beyond what is needed for delivery, should be confirmed before publication.]</p>

            <h2>8. Account Security</h2>
            <p>Passwords are never stored in plain text — they are stored using one-way cryptographic hashing. Access to the platform's administrative functions is restricted by role and permission. An audit trail records significant account and data changes for security and accountability purposes.</p>

            <h2>9. Where Your Data Is Hosted</h2>
            <p>{{platform_name}}'s servers and database are hosted in Germany. This means personal information collected from users and data subjects in Kenya is transferred to, and processed in, a country outside Kenya. [CONFIRM: the specific safeguard relied on for this cross-border transfer under the Data Protection Act, 2019 (for example, an adequacy finding, standard contractual clauses with the hosting provider, or another recognised basis) should be identified and confirmed with a qualified Kenyan data-protection lawyer before publication — this draft does not assert that any particular safeguard is already in place.]</p>

            <h2>10. How Long We Keep Personal Information</h2>
            <p>[CONFIRM: no retention or deletion schedule for any category of personal information (account data, tenancy records, documents, payment records) has yet been confirmed by the business. A specific retention period for each category — and the process for deleting or anonymising data after that period, including when a landlord or tenant account is closed — must be decided and confirmed before this section can be published. Nothing in this draft should be read as promising any particular retention or deletion timeframe.]</p>

            <h2>11. Your Rights</h2>
            <p>Kenya's Data Protection Act, 2019 gives data subjects rights that generally include being informed of how their data is used, access to their own personal data, correction of inaccurate data, deletion of personal data in certain circumstances, objection to certain processing, and data portability in certain circumstances. [CONFIRM: the exact process, response timeframe, and any identity-verification step for handling such a request has not yet been built or confirmed, and {{business_name}}'s registration status (if any) with the Office of the Data Protection Commissioner (ODPC) has not been confirmed. Both must be confirmed, and a request-handling process put in place, before this section can be published as a commitment users can rely on.]</p>

            <h2>12. Sharing of Personal Information</h2>
            <p>Personal information may be shared with: Safaricom, for M-Pesa payment processing; Africa's Talking, for SMS delivery; {{platform_name}}'s hosting provider, for storing and running the platform; and {{platform_name}}'s email service provider, for sending notifications — each only to the extent necessary for that specific service. Personal information is not otherwise sold or shared with third parties for their own independent use. [CONFIRM: a complete, named sub-processor list — including the specific hosting provider and email provider — should be compiled and confirmed before publication.]</p>

            <h2>13. Children's Privacy</h2>
            <p>{{platform_name}} is intended for use by landlords, property managers, tenants and administrators acting in that capacity, and is not directed at children. [CONFIRM: whether any additional children's-privacy statement is needed should be confirmed with a qualified Kenyan data-protection lawyer.]</p>

            <h2>14. Changes to This Policy</h2>
            <p>Where a material change is made to this Policy, the updated version is published with a new version number and effective date, in the same way as the {{platform_name}} Terms and Conditions.</p>

            <h2>15. Contact and Complaints</h2>
            <p>Business address: {{business_address}}<br>Postal address: {{postal_address}}<br>Website: {{website}}</p>
            <p>[CONFIRM: a dedicated privacy/data-protection contact (email or named Data Protection Officer, if one is required or appointed) has not yet been confirmed, and should be added here before publication. Users should also be told how to lodge a complaint with the Office of the Data Protection Commissioner, once {{business_name}}'s own registration/contact details with that office are confirmed.]</p>
            HTML;
    }
}
