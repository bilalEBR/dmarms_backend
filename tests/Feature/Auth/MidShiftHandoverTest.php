<?php

namespace Tests\Feature\Auth;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\ShiftResolutionService;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidShiftHandoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_mid_shift_removal_and_replacement_preserves_history_and_updates_on_duty_and_allows_return(): void
    {
        Permission::findOrCreate('shifts.assign', 'web');
        Permission::findOrCreate('shifts.view', 'web');

        $role = Role::findOrCreate('Shift Leader', 'web');
        $role->givePermissionTo(['shifts.assign', 'shifts.view']);

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Handover Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant 1',
            'code' => 'P1',
            'is_active' => true,
        ]);

        $leader = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Shift Leader',
            'email' => 'leader@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $leader->assignRole($role);

        $groupA = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group A', 'code' => 'A', 'color' => '#2563eb', 'is_active' => true]);
        $groupB = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group B', 'code' => 'B', 'color' => '#16a34a', 'is_active' => true]);

        $techA = User::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_group_id' => $groupA->id, 'name' => 'Tech A', 'email' => 'techa@example.com', 'password' => bcrypt('password'), 'is_active' => true]);
        $techB = User::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_group_id' => $groupB->id, 'name' => 'Tech B', 'email' => 'techb@example.com', 'password' => bcrypt('password'), 'is_active' => true]);

        $shift = ShiftTemplate::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_name' => 'Morning',
            'start_time' => '06:00:00',
            'end_time' => '14:00:00',
            'is_active' => true,
        ]);

        $today = '2026-12-05';
        Carbon::setTestNow(Carbon::parse("{$today} 07:00:00"));

        // 1. Assign Group A at 07:00 (active shift)
        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/bulk', [
                'group_ids' => [$groupA->id],
                'dates' => [$today],
                'shift_template_id' => $shift->id,
            ])
            ->assertOk();

        // 2. At 09:00, remove Group A without assigning anyone else -> closes Group A's window at 09:00
        Carbon::setTestNow(Carbon::parse("{$today} 09:00:00"));
        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/bulk', [
                'group_ids' => [$groupA->id],
                'dates' => [$today],
                'clear' => true,
            ])
            ->assertOk();

        // Index returns 0 active rows; history preserves Group A's 07:00-09:00 slot
        $this->actingAs($leader, 'sanctum')
            ->getJson("/api/v1/auth/group-shift-schedules?schedule_date={$today}")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertSame(1, GroupShiftSchedule::withoutGlobalScopes()->where('shift_group_id', $groupA->id)->whereNotNull('effective_to')->count());

        // 3. At 09:30, assign Group B; then at 11:30 replace Group B with Group A again (A -> B -> A)
        Carbon::setTestNow(Carbon::parse("{$today} 09:30:00"));
        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/bulk', [
                'group_ids' => [$groupB->id],
                'dates' => [$today],
                'shift_template_id' => $shift->id,
            ])
            ->assertOk();

        Carbon::setTestNow(Carbon::parse("{$today} 11:30:00"));
        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/bulk', [
                'group_ids' => [$groupB->id],
                'dates' => [$today],
                'clear' => true,
            ])
            ->assertOk();

        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/bulk', [
                'group_ids' => [$groupA->id],
                'dates' => [$today],
                'shift_template_id' => $shift->id,
            ])
            ->assertOk();

        // Verify ShiftResolutionService at each timestamp
        $resolver = app(ShiftResolutionService::class);
        $this->assertEquals([$techA->id], $resolver->onDutyUserIdsAt(Carbon::parse("{$today} 08:00:00"), $plant->id)->all());
        $this->assertEquals([], $resolver->onDutyUserIdsAt(Carbon::parse("{$today} 09:15:00"), $plant->id)->all());
        $this->assertEquals([$techB->id], $resolver->onDutyUserIdsAt(Carbon::parse("{$today} 10:30:00"), $plant->id)->all());
        $this->assertEquals([$techA->id], $resolver->onDutyUserIdsAt(Carbon::parse("{$today} 12:30:00"), $plant->id)->all());

        Carbon::setTestNow();
    }
}

