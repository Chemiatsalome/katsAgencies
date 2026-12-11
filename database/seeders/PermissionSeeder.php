<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionSeeder extends Seeder
{
    /**
     * All permissions in the system, grouped for display on the Permissions matrix page.
     *
     * @return array<string, array<int, string>>
     */
    public static function groups(): array
    {
        return [
            'Property Management' => [
                'landlords.manage', 'properties.manage', 'units.manage',
                'tenants.manage', 'tenancies.manage', 'applications.manage',
            ],
            'Finance' => [
                'rent.manage', 'arrears.manage', 'deposits.manage', 'expenses.manage', 'finance.view',
            ],
            'Operations' => [
                'complaints.manage', 'documents.manage', 'notifications.manage',
            ],
            'Reporting' => [
                'reports.view', 'audit.view',
            ],
            'System' => [
                'users.manage', 'permissions.manage', 'settings.manage',
                'announcements.manage', 'subscriptions.manage', 'legal.manage',
                'communications.manage',
            ],
            // Granted per-manager (directly to that manager's User record, not
            // via the role) by the landlord when delegating access — see
            // Manager\Form and User::hasManagerPermission(). Landlords never
            // need these granted to their own role; they're never
            // permission-restricted, only ever scoped to their own data.
            'Manager Delegation' => self::managerPermissions(),
        ];
    }

    /** @return string[] */
    public static function managerPermissions(): array
    {
        return collect(static::managerPermissionGroups())->flatten()->all();
    }

    /**
     * The same permission set as managerPermissions(), grouped for display on
     * the manager invitation/edit checkbox UI (Managers\Form).
     *
     * @return array<string, array<int, string>>
     */
    public static function managerPermissionGroups(): array
    {
        return [
            'Tenants' => ['tenants.view', 'tenants.create', 'tenants.edit'],
            // 'manage_contracts' is deliberately separate from 'terminate' —
            // they used to be the same checkbox (ContractPolicy gated
            // create/update on tenancies.terminate, since no dedicated
            // permission existed), which meant granting termination rights
            // silently also granted contract management. Decoupled here;
            // see the migration that retroactively grants this to any
            // manager who already had 'terminate', so nobody's real-world
            // access regresses from this split.
            'Tenancies' => ['tenancies.view', 'tenancies.create', 'tenancies.terminate', 'tenancies.manage_contracts'],
            // Phase 7A follow-up: 'resolve' used to also gate cost recording
            // and liability/deposit-deduction decisions — a manager granted
            // only operational resolve authority could still record expenses
            // or trigger a deposit deduction. Split into two further,
            // independently-grantable permissions; 'resolve' itself now
            // covers operational progress and completion only. Not granted
            // to any existing manager automatically — see Managers\Form,
            // which only ever writes what a landlord explicitly checks.
            'Maintenance' => ['maintenance.view', 'maintenance.create', 'maintenance.schedule', 'maintenance.assign', 'maintenance.resolve', 'maintenance.manage_costs', 'maintenance.manage_liability'],
            // 'resolve' is deliberately not a separate permission here —
            // resolving a complaint IS completing its linked maintenance
            // task (Maintenance\Index::complete()), which is already gated
            // by maintenance.resolve. A standalone complaints.resolve used
            // to exist but was checked nowhere in the app; keeping it would
            // have landlords toggling a checkbox that did nothing.
            'Complaints' => ['complaints.view', 'complaints.respond'],
            'Applications' => ['applications.view', 'applications.review', 'applications.approve'],
            'Properties' => ['properties.create', 'properties.edit'],
            // Deliberately the only finance permission on offer — Expenses,
            // Income, Finance Overview, Reports, Deposits, Vendors, and
            // Analytics stay landlord-only and are never delegable, matching
            // the module's "financial access restricted by default" design.
            // This is the sole named carve-out.
            'Finance' => ['finance.view_rent_status'],
            // Utilities Phase 1: mirrors Maintenance's view/operational/
            // financially-consequential split. Account supersession and
            // shared-space membership changes are never delegable at all —
            // see UtilityAccountPolicy::supersede()/manageSpaces(), which
            // check hasRole('landlord') directly and never consult any of
            // these permissions.
            'Utilities' => [
                'utilities.view', 'utilities.manage_accounts', 'utilities.review_submissions',
                'utilities.record_bills', 'utilities.manage_allocations', 'utilities.record_settlements',
            ],
        ];
    }

    /** Human-readable labels for the checkbox UI — falls back to the raw permission string if not listed. */
    public static function permissionLabels(): array
    {
        return [
            'tenants.view' => 'View tenants',
            'tenants.create' => 'Add tenants',
            'tenants.edit' => 'Edit tenant details',
            'tenancies.view' => 'View tenancies',
            'tenancies.create' => 'Create tenancies',
            'tenancies.terminate' => 'Terminate / end tenancies',
            'tenancies.manage_contracts' => 'Generate, send, and upload tenancy contracts',
            'maintenance.view' => 'View maintenance tasks',
            'maintenance.create' => 'Log maintenance requests',
            'maintenance.schedule' => 'Schedule maintenance',
            'maintenance.assign' => 'Assign vendors',
            'maintenance.resolve' => 'Mark maintenance resolved (operational progress and completion)',
            'maintenance.manage_costs' => 'Record maintenance costs and expenses',
            'maintenance.manage_liability' => 'Decide tenant/landlord liability and initiate deposit deductions',
            'complaints.view' => 'View complaints',
            'complaints.respond' => 'Respond to complaints',
            'applications.view' => 'View applications',
            'applications.review' => 'Review applications',
            'applications.approve' => 'Approve / reject applications',
            'properties.create' => 'Add properties',
            'properties.edit' => 'Edit property/unit details',
            'finance.view_rent_status' => 'View rent status (who has paid / is owing)',
            'utilities.view' => 'View utility accounts and records',
            'utilities.manage_accounts' => 'Manage utility account and meter information',
            'utilities.review_submissions' => 'Review tenant-submitted balances and meter readings',
            'utilities.record_bills' => 'Record water bills and meter readings',
            'utilities.manage_allocations' => 'Manage water allocations',
            'utilities.record_settlements' => 'Record water allocation payments',
        ];
    }

    /** Permissions granted to the landlord role by default. */
    public static function landlordDefaults(): array
    {
        return [
            'properties.manage', 'units.manage', 'tenants.manage', 'tenancies.manage',
            'applications.manage', 'rent.manage', 'arrears.manage', 'deposits.manage', 'finance.view',
        ];
    }

    /**
     * The 'landlord' role's permissions are user-customizable (an
     * administrator can edit them, including down to zero, via
     * /admin/permissions — see App\Livewire\Admin\Permissions\Index).
     * "Zero permissions currently assigned" is therefore ambiguous: it
     * could mean this role has never been seeded, or it could mean an
     * administrator deliberately emptied it. A persistent marker (not the
     * live permission count) is the only reliable way to tell those apart,
     * so this seeder can seed real defaults exactly once and never touch
     * the role again afterward, including a seed rerun that finds it
     * genuinely empty by deliberate choice.
     */
    private const LANDLORD_PERMISSIONS_INITIALIZED_SETTING = 'permissions.landlord_role_initialized';

    public function run(): void
    {
        $all = collect(static::groups())->flatten();

        $all->each(fn (string $permission) => Permission::firstOrCreate(['name' => $permission]));

        // The 'admin' role itself is never editable via /admin/permissions
        // (Permissions\Index::toggle() refuses to touch it) and nothing
        // else in the app grants/revokes its permissions — so there is no
        // administrative customization to protect here. Keeping it in
        // sync with the full permission catalogue on every run is safe,
        // and is exactly how a newly introduced system permission reaches
        // the admin role automatically.
        $admin = Role::where('name', 'admin')->first();
        $admin?->syncPermissions($all->all());

        // The 'landlord' role IS user-customizable, so it is seeded with
        // defaults only the first time this seeder ever runs for it — a
        // newly introduced permission is deliberately NOT auto-granted to
        // an already-initialized landlord role, even though it is granted
        // to every brand-new one; an administrator must consciously add it
        // via /admin/permissions, the same way they would for any other
        // role customization. This never regresses silently on reseed.
        $landlord = Role::where('name', 'landlord')->first();
        if ($landlord && ! Setting::get(self::LANDLORD_PERMISSIONS_INITIALIZED_SETTING, false)) {
            $landlord->syncPermissions(static::landlordDefaults());
            Setting::set(self::LANDLORD_PERMISSIONS_INITIALIZED_SETTING, true);
        }
    }
}
