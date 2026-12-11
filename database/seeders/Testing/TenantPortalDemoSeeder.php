<?php

namespace Database\Seeders\Testing;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Gives one already-seeded synthetic tenant a portal login, so the tenant
 * module has demo data to sign into immediately after seeding. Testing-only.
 */
class TenantPortalDemoSeeder extends Seeder
{
    public function run(): void
    {
        // Self-guarded, not just unreachable through the normal caller
        // chain — a direct `db:seed --class=...` against this class must
        // also be a no-op outside testing.
        if (! app()->environment('testing')) {
            return;
        }

        $tenant = Tenant::whereNull('user_id')
            ->whereHas('tenancies', fn ($q) => $q->active())
            ->orderBy('id')
            ->first();

        if (! $tenant) {
            return;
        }

        $user = User::firstOrCreate(
            ['email' => 'tenant@katsagencies.test'],
            [
                'name' => $tenant->name,
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );
        $user->syncRoles(['tenant']);

        $tenant->update(['user_id' => $user->id]);
    }
}
