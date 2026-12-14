<?php

namespace Tests\Feature\Auth;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use App\Modules\Auth\Services\ShiftResolutionService;
use Carbon\Carbon;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShiftPlanAndMyScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_shift_leader_can_plan_monthly_auto_rotation_and_worker_sees_effective_schedule(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00'));
        Permission::findOrCreate('shifts.assign', 'web');
        Permission::findOrCreate('shifts.view', 'web');

        $leaderRole = Role::findOrCreate('Shift Leader', 'web');
        $leaderRole->givePermissionTo(['shifts.assign', 'shifts.view']);
        $techRole = Role::findOrCreate('Technician', 'web');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Rotation Mfg',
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
        $leader->assignRole($leaderRole);

        $groupA = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group A', 'code' => 'A', 'color' => '#2563eb', 'is_active' => true]);
        $groupB = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group B', 'code' => 'B', 'color' => '#16a34a', 'is_active' => true]);
        $groupC = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group C', 'code' => 'C', 'color' => '#d97706', 'is_active' => true]);

        $tech = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $groupA->id,
            'name' => 'Tech A',
            'email' => 'techa@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $tech->assignRole($techRole);

        $morning = ShiftTemplate::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_name' => 'Morning', 'start_time' => '06:00:00', 'end_time' => '14:00:00', 'is_active' => true]);
        $afternoon = ShiftTemplate::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_name' => 'Afternoon', 'start_time' => '14:00:00', 'end_time' => '22:00:00', 'is_active' => true]);
        $night = ShiftTemplate::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'is_active' => true]);

        // Technician without shifts.assign cannot call /plan
        $this->actingAs($tech, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/plan', [
                'start_date' => '2026-12-14',
                'weeks' => 4,
                'auto_rotate' => true,
                'rotation_order' => [$morning->id, $afternoon->id, $night->id],
                'assignments' => [
                    ['shift_group_id' => $groupA->id, 'shift_template_id' => $morning->id],
                ],
            ])
            ->assertForbidden();

        // Shift Leader plans 4 weeks with auto_rotate and Sunday (0) rest day
        $response = $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/plan', [
                'start_date' => '2026-12-14', // Monday
                'weeks' => 4,
                'auto_rotate' => true,
                'rotation_order' => [$morning->id, $afternoon->id, $night->id],
                'rest_weekdays' => [0],
                'assignments' => [
                    ['shift_group_id' => $groupA->id, 'shift_template_id' => $morning->id],
                    ['shift_group_id' => $groupB->id, 'shift_template_id' => $afternoon->id],
                    ['shift_group_id' => $groupC->id, 'shift_template_id' => $night->id],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.weeks', 4)
            ->assertJsonPath('data.affected_cells', 84); // 3 groups * 28 days

        // Week 1 Monday (2026-12-14): Group A = Morning
        $this->assertSame(
            $morning->id,
            GroupShiftSchedule::where('shift_group_id', $groupA->id)->whereDate('schedule_date', '2026-12-14')->value('shift_template_id')
        );
        // Week 2 Monday (2026-12-21): Group A rotated to Afternoon
        $this->assertSame(
            $afternoon->id,
            GroupShiftSchedule::where('shift_group_id', $groupA->id)->whereDate('schedule_date', '2026-12-21')->value('shift_template_id')
        );
        // Week 3 Monday (2026-12-28): Group A rotated to Night
        $this->assertSame(
            $night->id,
            GroupShiftSchedule::where('shift_group_id', $groupA->id)->whereDate('schedule_date', '2026-12-28')->value('shift_template_id')
        );
        // Week 1 Sunday (2026-12-20): Rest day
        $this->assertTrue(
            (bool) GroupShiftSchedule::where('shift_group_id', $groupA->id)->whereDate('schedule_date', '2026-12-20')->value('is_rest_day')
        );

        // Add individual override on 2026-12-15 -> Night
        UserShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'user_id' => $tech->id,
            'shift_template_id' => $night->id,
            'work_date' => '2026-12-15',
            'is_rest_day' => false,
        ]);

        // Technician queries /auth/me/shift for 2026-12-14..2026-12-21
        $myShift = $this->actingAs($tech, 'sanctum')
            ->getJson('/api/v1/auth/me/shift?start_date=2026-12-14&end_date=2026-12-21')
            ->assertOk()
            ->json('data');

        $this->assertCount(8, $myShift);
        $this->assertSame('group', $myShift[0]['source']);
        $this->assertSame('Morning', $myShift[0]['shift_template']['shift_name']);
        $this->assertSame('override', $myShift[1]['source']);
        $this->assertSame('Night', $myShift[1]['shift_template']['shift_name']);
        $this->assertTrue($myShift[6]['is_rest_day']); // 2026-12-20 Sunday
        $this->assertSame('Afternoon', $myShift[7]['shift_template']['shift_name']); // 2026-12-21 Week 2

        // Daily Roster protection: existing Group B schedule on 2026-12-14 is preserved when preserve_existing=true
        $protected = GroupShiftSchedule::where('shift_group_id', $groupB->id)
            ->whereDate('schedule_date', '2026-12-14')
            ->firstOrFail();
        $protected->update(['shift_template_id' => $night->id]);

        $replan = $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/plan', [
                'start_date' => '2026-12-14',
                'weeks' => 2,
                'auto_rotate' => true,
                'preserve_existing' => true,
                'rotation_order' => [$morning->id, $afternoon->id, $night->id],
                'assignments' => [
                    ['shift_group_id' => $groupB->id, 'shift_template_id' => $morning->id],
                ],
                'week_overrides' => [
                    ['week' => 2, 'shift_group_id' => $groupB->id, 'shift_template_id' => $morning->id],
                ],
            ]);

        $replan->assertOk()->assertJsonPath('data.skipped_cells', 14);
        // Existing Daily Roster edit on 2026-12-14 remained Night
        $this->assertSame(
            $night->id,
            GroupShiftSchedule::where('shift_group_id', $groupB->id)->whereDate('schedule_date', '2026-12-14')->value('shift_template_id')
        );

        // Today or past start_date must be rejected to prevent conflict with live shifts
        $this->actingAs($leader, 'sanctum')
            ->postJson('/api/v1/auth/group-shift-schedules/plan', [
                'start_date' => '2026-12-13',
                'weeks' => 1,
                'assignments' => [
                    ['shift_group_id' => $groupA->id, 'shift_template_id' => $morning->id],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);

        Carbon::setTestNow();
    }

    public function test_on_duty_endpoint_excludes_unscheduled_default_shift_users_while_preserving_work_order_resolution(): void
    {
        Permission::findOrCreate('shifts.view', 'web');
        $leaderRole = Role::findOrCreate('Shift Leader', 'web');
        $leaderRole->givePermissionTo(['shifts.view']);

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Roster Strict Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant 2',
            'code' => 'P2',
            'is_active' => true,
        ]);

        $morning = ShiftTemplate::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_name' => 'Morning',
            'start_time' => '06:00:00',
            'end_time' => '14:00:00',
            'is_active' => true,
        ]);

        $groupA = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group A', 'code' => 'GA', 'is_active' => true]);

        $leader = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'SL User',
            'email' => 'sl2@test.com',
            'password' => 'secret123',
            'is_active' => true,
        ]);
        $leader->assignRole($leaderRole);

        $groupMember = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $groupA->id,
            'name' => 'Group Member',
            'email' => 'gm@test.com',
            'password' => 'secret123',
            'is_active' => true,
        ]);

        $overrideWorker = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Override Worker',
            'email' => 'ow@test.com',
            'password' => 'secret123',
            'is_active' => true,
        ]);

        $unscheduledDefaultUser = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'default_shift_template_id' => $morning->id,
            'name' => 'Default Only User',
            'email' => 'def@test.com',
            'password' => 'secret123',
            'is_active' => true,
        ]);

        $date = '2026-12-13';
        GroupShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $groupA->id,
            'shift_template_id' => $morning->id,
            'schedule_date' => $date,
            'is_rest_day' => false,
        ]);

        UserShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'user_id' => $overrideWorker->id,
            'shift_template_id' => $morning->id,
            'work_date' => $date,
            'is_rest_day' => false,
        ]);

        $res = $this->actingAs($leader, 'sanctum')
            ->getJson("/api/v1/auth/shift-assignments/on-duty?plant_id={$plant->id}&at={$date}T09:00:00")
            ->assertOk();

        $ids = collect($res->json('data.users'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$groupMember->id, $overrideWorker->id], $ids);
        $this->assertNotContains($unscheduledDefaultUser->id, $ids);

        // Work order technician check (isOnDutyAt) still preserves default_shift_template_id fallback
        $this->assertTrue(app(ShiftResolutionService::class)->isOnDutyAt($unscheduledDefaultUser, Carbon::parse("{$date} 09:00:00")));
    }
}

