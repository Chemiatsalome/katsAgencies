<?php

namespace Database\Seeders;

use App\Models\LegalDocument;
use Illuminate\Database\Seeder;

/**
 * Publishes the initial Terms and Conditions version so the registration
 * and property-listing acceptance flows have something to point at.
 *
 * IMPORTANT (internal note — never surfaced to end users; see Section 10's
 * "treat the supplied Terms as a legal draft pending final approval"):
 * this is placeholder content, not the revised 31-section document a
 * separate task asked to replace it with — that document was not actually
 * supplied with this task, so nothing here invents or summarises it. This
 * version has NOT been reviewed by a qualified Kenyan legal professional.
 * That review/approval status is tracked here, in source control, and via
 * this row's own `status` column — deliberately never as a visible banner
 * on the customer-facing page, which must read as a finished, formal
 * document. When the real, reviewed text is available, publish a new
 * LegalDocument::publish(...) version — never edit this seeder's row in
 * place once it exists, and never re-run this seeder expecting it to
 * update an already-published row (it deliberately no-ops if that version
 * already exists).
 *
 * Bumped 1.0 -> 1.1 when the on-page "draft for review" disclaimer was
 * removed from the customer-facing Terms page: 1.0's stored content still
 * has that disclaimer baked in (immutable, per this file's own rule above),
 * so superseding it with a new version was the only way to fix what a
 * visitor actually sees without editing a published row in place. 1.0
 * remains in the database untouched, as a superseded historical version.
 *
 * Bumped 1.1 -> 1.2 for Phase 2 (Subscription Management): added new
 * Section 7 ("Software Service and Subscription Fees") stating Kats never
 * collects/holds tenant rental income, landlords retain control of rent
 * collected, and any future subscription requirement for existing
 * landlords gets at least three calendar months' notice — matching
 * SubscriptionService's own enforced floor. No refund policy, guarantee or
 * other commitment is stated beyond what's specified here; nothing is
 * invented. 1.0 and 1.1 remain in the database untouched.
 */
class LegalDocumentSeeder extends Seeder
{
    private const CURRENT_VERSION = '1.2';

    public function run(): void
    {
        if (LegalDocument::ofType(LegalDocument::TYPE_TERMS)->where('version', self::CURRENT_VERSION)->exists()) {
            return;
        }

        LegalDocument::publish(
            type: LegalDocument::TYPE_TERMS,
            version: self::CURRENT_VERSION,
            content: $this->placeholderTermsContent(),
            effectiveDate: now()->toDateString(),
        );
    }

    private function placeholderTermsContent(): string
    {
        return <<<'HTML'
            <h2>1. Introduction and Acceptance</h2>
            <p>Welcome to {{platform_name}}, a property-management platform that helps property owners and authorised property managers manage properties, rentable spaces, tenants, tenancies, rent payments and related property-management activities.</p>
            <p>These Terms and Conditions govern your access to and use of {{platform_name}} when registering an account, listing a property or using the platform's services.</p>
            <p>By creating an account, listing a property or using the relevant platform services, you acknowledge that you have read and understood these Terms and agree to be bound by them.</p>
            <p>If you do not agree to these Terms, you should not proceed with the relevant activity.</p>

            <h2>2. Landlord and Property Owner Responsibilities</h2>
            <p>When listing or managing a property through {{platform_name}}, you confirm that:</p>
            <ul>
                <li>You are the legal owner of the property or have appropriate legal authority to list and manage it.</li>
                <li>You have permission to act on behalf of the property owner where you are an authorised representative.</li>
                <li>The property information you submit is accurate and not misleading.</li>
                <li>You will update information when material property details change.</li>
                <li>You will not knowingly list a property that you have no authority to manage.</li>
                <li>You will comply with applicable Kenyan laws and regulations governing property ownership, leasing and rental management.</li>
            </ul>
            <p>{{platform_name}} may request additional information or documentation where reasonably necessary to verify a property listing or investigate a reported concern.</p>

            <h2>3. Accuracy of Property Listings</h2>
            <p>You are responsible for ensuring that the information supplied when listing a property is accurate and up to date.</p>
            <p>This may include property name and location, category and type, description, blocks/floors/sections and rentable spaces, unit or space identifiers, rental amounts and payment terms, deposit requirements, utility arrangements, and photographs and supporting documents.</p>
            <p>You must not submit misleading descriptions, false ownership information, inaccurate rental terms or photographs that misrepresent the property.</p>
            <p>{{platform_name}} reserves the right to request corrections or restrict a listing where information appears inaccurate, misleading or inconsistent with these Terms.</p>

            <h2>4. Property Photographs and Documents</h2>
            <p>You must have the necessary rights or permission to upload photographs, documents and other materials relating to a property. By uploading such materials, you confirm that you are authorised to provide them, their use does not knowingly infringe another person's rights, and they do not contain unlawful or deceptive material.</p>
            <p>You retain ownership of materials you upload. You grant {{platform_name}} permission to store, display and process those materials as reasonably necessary to provide the platform services.</p>

            <h2>5. Landlord and Tenant Relationships</h2>
            <p>{{platform_name}} provides tools to facilitate property and tenancy management. The platform does not automatically become a party to a tenancy agreement between a landlord and a tenant.</p>
            <p>Landlords remain responsible for establishing lawful tenancy arrangements, providing accurate tenancy terms, ensuring rental amounts and deposits are properly communicated, managing notices and terminations in accordance with applicable law, and resolving disputes with tenants through appropriate channels.</p>

            <h2>6. Rent, Deposits and Other Payments</h2>
            <p>{{platform_name}} may provide tools for recording, tracking and managing rent, deposits and other property-related payments. Security deposits must be managed in accordance with the applicable agreement and relevant law, and must be distinguished from rental income and ordinary rent payments.</p>
            <p>Manual payment records must not be misrepresented as automatically verified transactions. {{platform_name}} does not guarantee that a payment has been received merely because a user enters or reports a payment in the platform.</p>

            <h2>7. Software Service and Subscription Fees</h2>
            <p>{{platform_name}} provides property-management software and tools to landlords. {{platform_name}} does not collect or hold tenant rental income on behalf of any landlord; rent collected via a landlord's own direct M-Pesa integration, or recorded manually, belongs to and remains under the control of that landlord at all times.</p>
            <p>{{platform_name}} may charge landlords a subscription fee for continued use of the platform or particular platform features. Where {{platform_name}} introduces a subscription requirement for landlords already using the platform without one, {{platform_name}} will give no less than three calendar months' advance notice before that requirement takes effect, communicated through the platform's own announcement and notification channels.</p>

            <h2>8. Property Management and Authorised Users</h2>
            <p>Landlords may invite managers or other authorised users to assist with property-management activities. The landlord is responsible for granting access only to appropriately authorised individuals, assigning appropriate permissions, and removing access when it is no longer needed.</p>

            <h2>9. Account Security and User Responsibilities</h2>
            <p>You are responsible for maintaining the confidentiality of your account credentials and for activities carried out through your account. {{platform_name}} may suspend access where there is a reasonable security, fraud or misuse concern.</p>

            <h2>10. Platform Availability and Third-Party Services</h2>
            <p>{{platform_name}} aims to provide reliable access to its services but does not guarantee uninterrupted availability. Some services may depend on third-party providers, including payment processors, mobile network operators, email and messaging platforms.</p>

            <h2>11. Prohibited Activities</h2>
            <p>You must not use {{platform_name}} to list properties without appropriate authority, submit false or misleading information, defraud or impersonate another user, access another user's account without permission, circumvent platform security, or use the platform for unlawful activities.</p>

            <h2>12. Personal Information and Privacy</h2>
            <p>{{platform_name}} processes personal information to provide and maintain its property-management services, in accordance with the applicable privacy requirements and the {{platform_name}} Privacy Policy. These Terms do not replace the Privacy Policy or constitute blanket consent for every form of personal-data processing.</p>

            <h2>13. Suspension and Restriction of Access</h2>
            <p>{{platform_name}} may restrict, suspend or terminate access to an account or particular platform functionality where reasonably necessary, including where these Terms have been materially breached or there is suspected fraud or unauthorised activity.</p>

            <h2>14. Limitation of Responsibility</h2>
            <p>{{platform_name}} provides software tools to support property and tenancy management. To the extent permitted by applicable law, {{platform_name}} is not responsible for disputes between landlords and tenants, incorrect information submitted by users, or payment delays caused by third-party providers. Nothing in these Terms excludes or limits liability where such exclusion is prohibited by applicable law.</p>

            <h2>15. Changes to the Platform and These Terms</h2>
            <p>{{platform_name}} may update its services and these Terms from time to time. Where a material change is made, the updated version is published with a new version number and effective date. The version accepted by a user remains identifiable in the platform's records.</p>

            <h2>16. Governing Law and Dispute Resolution</h2>
            <p>These Terms are governed by the laws of {{jurisdiction}}. Where a dispute arises concerning these Terms or the use of {{platform_name}}, the parties should first attempt to resolve it through good-faith communication before referring it to the appropriate legal or judicial process.</p>

            <h2>17. Contracting Entity and Contact Information</h2>
            <p>{{platform_name}} is operated by {{business_name}} ({{legal_structure}}), registered under Business Registration No. {{registration_number}} on {{registration_date}}, proprietor {{proprietor}}.</p>
            <p>
                Business address: {{business_address}}<br>
                Postal address: {{postal_address}}<br>
                Website: {{website}}
            </p>
            HTML;
    }
}
