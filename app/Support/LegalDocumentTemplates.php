<?php

namespace App\Support;

use App\Models\LegalDocument;

/**
 * Reusable starting-point HTML templates for the admin Legal & Compliance
 * draft editor's "Start from a predefined template" option (Section 3 of
 * the admin-experience task).
 *
 * Deliberately never stored as a LegalDocument row, never returned by
 * LegalDocument::current(), and never reachable from any public route —
 * picking a template only ever prepopulates a brand-new draft's in-memory
 * content before the first save, exactly like "Start blank" does with an
 * empty string. From the moment that draft is actually saved, it is an
 * ordinary draft like any other; nothing downstream can tell it started
 * from a template.
 *
 * The Terms template is a genericised version of the real, deployed
 * Terms v1.2 structure (see LegalDocumentSeeder) — same section skeleton,
 * generic wording where v1.2's wording is specific to decisions already
 * made (e.g. the three-month subscription notice commitment), so amending
 * it is actual editing, not fighting placeholder text that "disappears"
 * once typed over. The Privacy Policy template mirrors the prepared
 * Privacy Policy draft (PrivacyPolicyDraftSeeder) and keeps its
 * [CONFIRM: ...] markers, since those still mark genuinely open questions
 * for whoever starts from this template, including a different draft.
 */
class LegalDocumentTemplates
{
    /** @return array<string, string> type => human label */
    public static function labels(): array
    {
        return [
            LegalDocument::TYPE_TERMS => 'Terms and Conditions template',
            LegalDocument::TYPE_PRIVACY_POLICY => 'Privacy Policy template',
        ];
    }

    public static function available(string $type): bool
    {
        return array_key_exists($type, self::labels());
    }

    public static function contentFor(string $type): string
    {
        return match ($type) {
            LegalDocument::TYPE_TERMS => self::termsTemplate(),
            LegalDocument::TYPE_PRIVACY_POLICY => self::privacyPolicyTemplate(),
            default => '',
        };
    }

    private static function termsTemplate(): string
    {
        return <<<'HTML'
            <h2>1. Introduction and Acceptance</h2>
            <p>Welcome to {{platform_name}}. These Terms and Conditions govern your access to and use of {{platform_name}}'s services.</p>
            <p>By creating an account or using the relevant services, you acknowledge that you have read and understood these Terms and agree to be bound by them.</p>

            <h2>2. [Section title — e.g. User Responsibilities]</h2>
            <p>Describe what is expected of the user in this role.</p>
            <ul>
                <li>[Responsibility one]</li>
                <li>[Responsibility two]</li>
            </ul>

            <h2>3. [Section title — e.g. Accuracy of Information]</h2>
            <p>[Describe the accuracy/update obligations that apply.]</p>

            <h2>4. [Section title — e.g. Fees and Payments]</h2>
            <p>[Describe how fees, if any, work, and how/when they can change.]</p>

            <h2>5. Personal Information and Privacy</h2>
            <p>{{platform_name}} processes personal information in accordance with the applicable privacy requirements and the {{platform_name}} Privacy Policy. These Terms do not replace the Privacy Policy or constitute blanket consent for every form of personal-data processing.</p>

            <h2>6. Suspension and Restriction of Access</h2>
            <p>{{platform_name}} may restrict, suspend or terminate access to an account or particular functionality where reasonably necessary, including where these Terms have been materially breached or there is suspected fraud or unauthorised activity.</p>

            <h2>7. Limitation of Responsibility</h2>
            <p>[Describe the limits of {{platform_name}}'s responsibility, consistent with applicable law.]</p>

            <h2>8. Changes to These Terms</h2>
            <p>Where a material change is made, the updated version is published with a new version number and effective date. The version accepted by a user remains identifiable in the platform's records.</p>

            <h2>9. Governing Law and Dispute Resolution</h2>
            <p>These Terms are governed by the laws of {{jurisdiction}}. Where a dispute arises concerning these Terms, the parties should first attempt to resolve it through good-faith communication before referring it to the appropriate legal or judicial process.</p>

            <h2>10. Contracting Entity and Contact Information</h2>
            <p>{{platform_name}} is operated by {{business_name}} ({{legal_structure}}), registered under Business Registration No. {{registration_number}} on {{registration_date}}, proprietor {{proprietor}}.</p>
            <p>
                Business address: {{business_address}}<br>
                Postal address: {{postal_address}}<br>
                Website: {{website}}
            </p>
            HTML;
    }

    private static function privacyPolicyTemplate(): string
    {
        return <<<'HTML'
            <p><strong>DRAFT — not reviewed, not approved, not published.</strong></p>

            <h2>1. Introduction and Scope</h2>
            <p>This Privacy Policy explains how {{platform_name}}, operated by {{business_name}} ({{legal_structure}}), collects, uses, stores and shares personal information.</p>

            <h2>2. Who Is Responsible for Your Data</h2>
            <p>{{platform_name}} is operated by {{business_name}}, registered under Business Registration No. {{registration_number}} on {{registration_date}}, proprietor {{proprietor}}.</p>
            <p>[CONFIRM: controller/processor characterisation for each category of user should be confirmed with a qualified data-protection lawyer before publication.]</p>

            <h2>3. Personal Information We Collect</h2>
            <ul>
                <li>[Category of user — e.g. landlords/property managers]: [fields collected]</li>
                <li>[Category of user — e.g. tenants]: [fields collected]</li>
            </ul>

            <h2>4. Documents and Files You Upload</h2>
            <p>[Describe what document categories are stored and how they are served/secured.]</p>

            <h2>5. How We Use Personal Information</h2>
            <p>[Describe the purposes personal information is actually used for.]</p>

            <h2>6. Payments</h2>
            <p>[Describe payment-processing integrations actually in use and what data they receive.]</p>

            <h2>7. SMS and Email Communications</h2>
            <p>[Name the actual SMS/email providers in use, and what each receives to deliver a message.]</p>

            <h2>8. Account Security</h2>
            <p>[Describe password storage and access-control measures actually in place.]</p>

            <h2>9. Where Your Data Is Hosted</h2>
            <p>[State the actual hosting location.] [CONFIRM: the cross-border transfer safeguard relied on, if the hosting location is outside the jurisdiction of the users/data subjects, should be confirmed with a qualified data-protection lawyer.]</p>

            <h2>10. How Long We Keep Personal Information</h2>
            <p>[CONFIRM: a retention/deletion schedule for each category of personal information has not yet been confirmed.]</p>

            <h2>11. Your Rights</h2>
            <p>[Describe the data-subject rights that apply under the relevant data-protection law, and how a request is actually handled.] [CONFIRM: the request-handling process and any applicable regulator registration should be confirmed.]</p>

            <h2>12. Sharing of Personal Information</h2>
            <p>[List the actual third parties personal information is shared with, and why.]</p>

            <h2>13. Children's Privacy</h2>
            <p>[State whether the platform is directed at children and what, if anything, that changes.]</p>

            <h2>14. Changes to This Policy</h2>
            <p>Where a material change is made to this Policy, the updated version is published with a new version number and effective date.</p>

            <h2>15. Contact and Complaints</h2>
            <p>Business address: {{business_address}}<br>Postal address: {{postal_address}}<br>Website: {{website}}</p>
            <p>[CONFIRM: a dedicated privacy contact and regulator complaint process should be added before publication.]</p>
            HTML;
    }
}
