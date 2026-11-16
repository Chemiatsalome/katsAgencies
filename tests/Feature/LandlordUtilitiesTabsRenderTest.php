<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandlordUtilitiesTabsRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_three_tabs_render(): void
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        foreach (['accounts', 'electricity', 'water'] as $tab) {
            $this->actingAs($landlord)->get(route('manage.utilities.index', ['tab' => $tab]))
                ->assertOk();
        }
    }
}
