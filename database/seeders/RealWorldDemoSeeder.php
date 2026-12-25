<?php

namespace Database\Seeders;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Inventory\Models\StockTransaction;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\SubscriptionPlan;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\TenantSubscription;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RealWorldDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $password = Hash::make('password123');

            // 1. City (global)
            $city = City::firstOrCreate(
                ['name' => 'Addis Ababa'],
                ['region' => 'Addis Ababa', 'country' => 'Ethiopia'],
            );

            // 2. Subscription Plan (global)
            $plan = SubscriptionPlan::firstOrCreate(
                ['name' => 'Enterprise Demo'],
                [
                    'description' => 'Full access plan for real-world verification.',
                    'max_plants' => 10,
                    'max_staff_per_plant' => 100,
                    'max_roles_per_plant' => 20,
                    'max_assets_per_plant' => 200,
                    'max_spare_parts_per_plant' => 500,
                    'is_active' => true,
                ],
            );

            // 3. New Tenant (Company)
            $tenant = Tenant::firstOrCreate(
                ['company_name' => 'Abay Bottling PLC'],
                [
                    'city_id' => $city->id,
                    'industry_type' => 'Beverage Manufacturing',
                    'is_active' => true,
                ],
            );

            TenantSubscription::updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'subscription_plan_id' => $plan->id,
                    'plan_name' => $plan->name,
                    'status' => TenantSubscription::STATUS_ACTIVE,
                    'max_plants' => 10,
                    'max_staff_per_plant' => 100,
                    'max_roles_per_plant' => 20,
                    'max_assets_per_plant' => 200,
                    'max_spare_parts_per_plant' => 500,
                    'starts_at' => now()->subMonth()->toDateString(),
                    'ends_at' => now()->addYear()->toDateString(),
                ],
            );

            // 4. Plant
            $plant = Plant::withoutGlobalScopes()->firstOrCreate(
                ['code' => 'ABY-01'],
                [
                    'tenant_id' => $tenant->id,
                    'city_id' => $city->id,
                    'plant_name' => 'Abay Main Plant',
                    'is_active' => true,
                ],
            );

            // 5. Departments
            $deptBottling = Department::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'department_name' => 'Bottling Line'],
            );
            $deptPackaging = Department::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'department_name' => 'Packaging'],
            );
            $deptUtilities = Department::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'department_name' => 'Utilities'],
            );

            // 6. Shift Templates & Groups
            $morning = ShiftTemplate::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'shift_name' => 'Morning Shift'],
                ['tenant_id' => $tenant->id, 'start_time' => '06:00:00', 'end_time' => '14:00:00', 'is_active' => true],
            );
            $evening = ShiftTemplate::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'shift_name' => 'Evening Shift'],
                ['tenant_id' => $tenant->id, 'start_time' => '14:00:00', 'end_time' => '22:00:00', 'is_active' => true],
            );
            $night = ShiftTemplate::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'shift_name' => 'Night Shift'],
                ['tenant_id' => $tenant->id, 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'is_active' => true],
            );

            $crewA = ShiftGroup::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'name' => 'Crew A'],
                ['tenant_id' => $tenant->id, 'code' => 'ABY-A', 'color' => '#2563eb', 'is_active' => true],
            );
            $crewB = ShiftGroup::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'name' => 'Crew B'],
                ['tenant_id' => $tenant->id, 'code' => 'ABY-B', 'color' => '#059669', 'is_active' => true],
            );

            // 7. Users for ALL Roles (password: password123)
            $makeUser = function (
                string $name,
                string $email,
                string $phone,
                string $role,
                ?int $plantId,
                ?int $deptId,
                ?int $shiftId = null,
                ?int $groupId = null,
            ) use ($tenant, $password): User {
                $user = User::withoutGlobalScopes()->updateOrCreate(
                    ['email' => $email],
                    [
                        'tenant_id' => $tenant->id,
                        'plant_id' => $plantId,
                        'department_id' => $deptId,
                        'default_shift_template_id' => $shiftId,
                        'shift_group_id' => $groupId,
                        'name' => $name,
                        'phone_number' => $phone,
                        'password' => $password,
                        'is_active' => true,
                        'deleted_at' => null,
                    ],
                );
                $user->syncRoles([$role]);
                return $user;
            };

            $cm = $makeUser('Abay Company Manager', 'cm@abay.demo', '+251911000001', 'Company Manager', null, null);
            $pm = $makeUser('Abay Plant Manager', 'pm@abay.demo', '+251911000002', 'Plant Manager', $plant->id, null);
            $tm = $makeUser('Abay Technical Manager', 'tm@abay.demo', '+251911000003', 'Technical Manager', $plant->id, $deptBottling->id);
            $sl = $makeUser('Abay Shift Leader', 'sl@abay.demo', '+251911000004', 'Shift Leader', $plant->id, $deptBottling->id, $morning->id, $crewA->id);
            $store = $makeUser('Abay Store Officer', 'store@abay.demo', '+251911000005', 'Store Officer', $plant->id, $deptUtilities->id);
            $tech1 = $makeUser('Abay Technician One', 'tech1@abay.demo', '+251911000006', 'Technician', $plant->id, $deptBottling->id, $morning->id, $crewA->id);
            $tech2 = $makeUser('Abay Technician Two', 'tech2@abay.demo', '+251911000007', 'Technician', $plant->id, $deptPackaging->id, $evening->id, $crewB->id);
            $op = $makeUser('Abay Production Operator', 'op@abay.demo', '+251911000008', 'Production Operator', $plant->id, $deptBottling->id, $morning->id, $crewA->id);

            // Schedule last 3 days for tech1, tech2, op
            foreach ([2, 1, 0] as $daysAgo) {
                $d = now()->subDays($daysAgo)->toDateString();
                UserShiftSchedule::withoutGlobalScopes()->firstOrCreate(
                    ['user_id' => $tech1->id, 'work_date' => $d],
                    ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_template_id' => $morning->id],
                );
                UserShiftSchedule::withoutGlobalScopes()->firstOrCreate(
                    ['user_id' => $tech2->id, 'work_date' => $d],
                    ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_template_id' => $evening->id],
                );
                UserShiftSchedule::withoutGlobalScopes()->firstOrCreate(
                    ['user_id' => $op->id, 'work_date' => $d],
                    ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_template_id' => $morning->id],
                );
            }

            // 8. Asset Categories & 3 Simple Assets
            $catProd = AssetCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Production Machines'],
                ['description' => 'Core bottling & packaging machinery', 'is_active' => true],
            );
            $catUtil = AssetCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Utility Systems'],
                ['description' => 'Air compressors and power utilities', 'is_active' => true],
            );

            $filler = AssetItem::withoutGlobalScopes()->firstOrCreate(
                ['serial_number' => 'SN-ABY-101'],
                [
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'department_id' => $deptBottling->id,
                    'asset_category_id' => $catProd->id,
                    'name' => 'PET Filler Machine',
                    'manufacturer' => 'Krones',
                    'model_number' => 'KR-500',
                    'qr_code_uid' => (string) Str::uuid(),
                    'status' => 'Operating',
                    'criticality_level' => 'High',
                    'installation_date' => now()->subYear()->toDateString(),
                    'purchase_cost' => 1200000.00,
                ],
            );

            $capper = AssetItem::withoutGlobalScopes()->firstOrCreate(
                ['serial_number' => 'SN-ABY-102'],
                [
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'department_id' => $deptPackaging->id,
                    'asset_category_id' => $catProd->id,
                    'name' => 'Bottle Capper Unit',
                    'manufacturer' => 'Sidel',
                    'model_number' => 'SD-200',
                    'qr_code_uid' => (string) Str::uuid(),
                    'status' => 'Operating',
                    'criticality_level' => 'Medium',
                    'installation_date' => now()->subMonths(10)->toDateString(),
                    'purchase_cost' => 450000.00,
                ],
            );

            $compressor = AssetItem::withoutGlobalScopes()->firstOrCreate(
                ['serial_number' => 'SN-ABY-103'],
                [
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'department_id' => $deptUtilities->id,
                    'asset_category_id' => $catUtil->id,
                    'name' => 'Air Compressor 50HP',
                    'manufacturer' => 'Atlas Copco',
                    'model_number' => 'GA-37',
                    'qr_code_uid' => (string) Str::uuid(),
                    'status' => 'Operating',
                    'criticality_level' => 'High',
                    'installation_date' => now()->subMonths(8)->toDateString(),
                    'purchase_cost' => 600000.00,
                ],
            );

            // 9. Fault Categories
            $faultMech = FaultCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Mechanical Failure'],
                ['description' => 'Seals, belts, bearings', 'is_active' => true],
            );
            $faultElec = FaultCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Electrical Fault'],
                ['description' => 'Servo drives, sensors, wiring', 'is_active' => true],
            );
            $faultPneu = FaultCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Pneumatic Leak'],
                ['description' => 'Valves, air lines, pressure drops', 'is_active' => true],
            );

            // 10. PM Schedules
            PreventiveSchedule::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'asset_item_id' => $filler->id, 'title' => 'Monthly Filler Seal Check'],
                [
                    'tenant_id' => $tenant->id,
                    'assigned_tech_id' => $tech1->id,
                    'frequency_type' => 'Calendar_Days',
                    'frequency_interval' => 30,
                    'last_performed_at' => now()->subDays(15)->toDateString(),
                    'next_due_date' => now()->addDays(15)->toDateString(),
                    'is_active' => true,
                ],
            );
            PreventiveSchedule::withoutGlobalScopes()->firstOrCreate(
                ['plant_id' => $plant->id, 'asset_item_id' => $compressor->id, 'title' => 'Quarterly Compressor Filter Service'],
                [
                    'tenant_id' => $tenant->id,
                    'assigned_tech_id' => $tech2->id,
                    'frequency_type' => 'Calendar_Days',
                    'frequency_interval' => 90,
                    'last_performed_at' => now()->subDays(60)->toDateString(),
                    'next_due_date' => now()->addDays(30)->toDateString(),
                    'is_active' => true,
                ],
            );

            // 11. Spare Parts & Categories (simple round unit costs)
            $pcatMech = SparePartCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Mechanical Seals & Belts'],
                ['is_active' => true],
            );
            $pcatPneu = SparePartCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Pneumatic & Filters'],
                ['is_active' => true],
            );

            $seal = SparePart::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'part_name' => 'Pressure Seal Ring'],
                [
                    'spare_part_category_id' => $pcatMech->id,
                    'stock_quantity' => 20,
                    'minimum_stock_level' => 5,
                    'unit_cost' => 500.00,
                    'is_imported' => false,
                    'lead_time_months' => 1,
                ],
            );
            $belt = SparePart::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'part_name' => 'Servo Drive Belt'],
                [
                    'spare_part_category_id' => $pcatMech->id,
                    'stock_quantity' => 4,
                    'minimum_stock_level' => 6,
                    'unit_cost' => 2000.00,
                    'is_imported' => true,
                    'lead_time_months' => 6,
                ],
            );
            $valve = SparePart::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'part_name' => 'Pneumatic Valve Kit'],
                [
                    'spare_part_category_id' => $pcatPneu->id,
                    'stock_quantity' => 10,
                    'minimum_stock_level' => 4,
                    'unit_cost' => 1500.00,
                    'is_imported' => true,
                    'lead_time_months' => 4,
                ],
            );
            $filter = SparePart::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'part_name' => 'Compressor Air Filter'],
                [
                    'spare_part_category_id' => $pcatPneu->id,
                    'stock_quantity' => 12,
                    'minimum_stock_level' => 4,
                    'unit_cost' => 1000.00,
                    'is_imported' => false,
                    'lead_time_months' => 1,
                ],
            );

            PurchaseRequest::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'spare_part_id' => $belt->id, 'status' => 'Pending'],
                [
                    'requested_by_user_id' => $store->id,
                    'requested_quantity' => 10,
                ],
            );

            // 12. 10 Simple, Hand-Verifiable COMPLETED Work Orders across 3 days
            // Every WO has clean round-number intervals:
            //   Assigning (5m), Accept (3m), Start (2m), Repair (20/30/40m), Operator Verify (5m)
            //   => Total Response Delay = 15m on every WO
            //   => Total Downtime = Repair Time + 15m
            $specs = [
                // Day -2 (4 WOs)
                ['num' => 'ABY-WO-001', 'days_ago' => 2, 'hour' => 8,  'asset' => $filler,     'dept' => $deptBottling,  'fault' => $faultMech, 'tech' => $tech1, 'repair' => 20, 'part' => $seal,   'qty' => 2, 'desc' => 'Filler nozzle seal leak'],
                ['num' => 'ABY-WO-002', 'days_ago' => 2, 'hour' => 10, 'asset' => $capper,     'dept' => $deptPackaging, 'fault' => $faultElec, 'tech' => $tech2, 'repair' => 30, 'part' => $belt,   'qty' => 1, 'desc' => 'Capper servo belt slip'],
                ['num' => 'ABY-WO-003', 'days_ago' => 2, 'hour' => 13, 'asset' => $compressor, 'dept' => $deptUtilities, 'fault' => $faultPneu, 'tech' => $tech1, 'repair' => 40, 'part' => $filter, 'qty' => 1, 'desc' => 'Compressor intake filter clogged'],
                ['num' => 'ABY-WO-004', 'days_ago' => 2, 'hour' => 16, 'asset' => $filler,     'dept' => $deptBottling,  'fault' => $faultPneu, 'tech' => $tech2, 'repair' => 30, 'part' => $valve,  'qty' => 1, 'desc' => 'Rinser pneumatic valve drop'],
                // Day -1 (3 WOs)
                ['num' => 'ABY-WO-005', 'days_ago' => 1, 'hour' => 7,  'asset' => $filler,     'dept' => $deptBottling,  'fault' => $faultMech, 'tech' => $tech1, 'repair' => 40, 'part' => $seal,   'qty' => 4, 'desc' => 'Main filler manifold seal wear'],
                ['num' => 'ABY-WO-006', 'days_ago' => 1, 'hour' => 11, 'asset' => $capper,     'dept' => $deptPackaging, 'fault' => $faultMech, 'tech' => $tech2, 'repair' => 20, 'part' => $seal,   'qty' => 1, 'desc' => 'Capper head gasket worn'],
                ['num' => 'ABY-WO-007', 'days_ago' => 1, 'hour' => 15, 'asset' => $compressor, 'dept' => $deptUtilities, 'fault' => $faultElec, 'tech' => $tech1, 'repair' => 30, 'part' => $valve,  'qty' => 1, 'desc' => 'Pressure switch relay fault'],
                // Today (3 WOs — kept earlier in day so timestamps stay in the past)
                ['num' => 'ABY-WO-008', 'days_ago' => 0, 'hour' => 1,  'asset' => $filler,     'dept' => $deptBottling,  'fault' => $faultElec, 'tech' => $tech1, 'repair' => 30, 'part' => $belt,   'qty' => 1, 'desc' => 'Filler drive belt tension issue'],
                ['num' => 'ABY-WO-009', 'days_ago' => 0, 'hour' => 2,  'asset' => $capper,     'dept' => $deptPackaging, 'fault' => $faultPneu, 'tech' => $tech2, 'repair' => 40, 'part' => $valve,  'qty' => 1, 'desc' => 'Air cylinder slow response'],
                ['num' => 'ABY-WO-010', 'days_ago' => 0, 'hour' => 3,  'asset' => $compressor, 'dept' => $deptUtilities, 'fault' => $faultMech, 'tech' => $tech1, 'repair' => 20, 'part' => $filter, 'qty' => 2, 'desc' => 'Scheduled filter replacement'],
            ];

            foreach ($specs as $s) {
                $existing = WorkOrder::withoutGlobalScopes()
                    ->where('work_order_number', $s['num'])
                    ->first();
                if ($existing) {
                    continue;
                }

                $reportedAt = Carbon::now()->subDays($s['days_ago'])->setTime($s['hour'], 0, 0);
                $assignedAt = $reportedAt->copy()->addMinutes(5);   // Assigning: 5m
                $acceptedAt = $assignedAt->copy()->addMinutes(3);   // Accept: 3m
                $startedAt  = $acceptedAt->copy()->addMinutes(2);   // Start: 2m
                $readyAt    = $startedAt->copy()->addMinutes($s['repair']); // Repair Time
                $verifiedAt = $readyAt->copy()->addMinutes(5);      // Operator Verify: 5m
                $closedAt   = $verifiedAt->copy()->addMinutes(1);   // Gate 2 TM approve
                $totalDt    = (int) $reportedAt->diffInMinutes($verifiedAt); // Repair + 15m

                $wo = WorkOrder::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'department_id' => $s['dept']->id,
                    'asset_item_id' => $s['asset']->id,
                    'fault_category_id' => $s['fault']->id,
                    'reported_by_user_id' => $op->id,
                    'assigned_tech_id' => $s['tech']->id,
                    'assigned_by' => $tm->id,
                    'work_order_number' => $s['num'],
                    'type' => 'Corrective_Breakdown',
                    'priority' => 'High',
                    'status' => WorkOrder::STATUS_COMPLETED,
                    'source' => WorkOrder::SOURCE_OPERATOR,
                    'requires_downtime' => true,
                    'issue_description' => $s['desc'],
                    'downtime_start_at' => $reportedAt,
                    'downtime_end_at' => $verifiedAt,
                    'assigned_at' => $assignedAt,
                    'accepted_at' => $acceptedAt,
                    'started_at' => $startedAt,
                    'ready_for_verification_at' => $readyAt,
                    'production_verification_status' => WorkOrder::PRODUCTION_APPROVED,
                    'production_verified_at' => $verifiedAt,
                    'production_verified_by' => $op->id,
                    'soft_closed_at' => $closedAt,
                    'mttr_minutes' => $totalDt,
                    'closed_at' => $closedAt,
                    'closed_by' => $tm->id,
                ]);
                $wo->timestamps = false;
                $wo->created_at = $reportedAt;
                $wo->updated_at = $closedAt;
                $wo->save();

                $log = RepairLog::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'work_order_id' => $wo->id,
                    'revision_number' => 1,
                    'technician_user_id' => $s['tech']->id,
                    'repair_action_summary' => "Fixed: {$s['desc']}",
                    'repair_secret_notes' => 'Replaced defective component and tested under load.',
                    'labor_hours' => round($s['repair'] / 60, 2),
                    'technical_manager_approved' => true,
                    'operator_verified' => true,
                    'technical_review_status' => RepairLog::REVIEW_APPROVED,
                    'technical_reviewed_by' => $tm->id,
                    'technical_reviewed_at' => $closedAt,
                    'submitted_at' => $readyAt,
                ]);

                $wo->update(['selected_repair_log_id' => $log->id]);

                DowntimeRecord::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'asset_item_id' => $s['asset']->id,
                    'work_order_id' => $wo->id,
                    'reported_by_user_id' => $op->id,
                    'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
                    'is_unplanned_failure' => true,
                    'started_at' => $reportedAt,
                    'ended_at' => $verifiedAt,
                    'total_downtime_minutes' => $totalDt,
                    'root_cause_notes' => $s['desc'],
                ]);

                $unitCost = (float) $s['part']->unit_cost;
                $totalCost = $unitCost * $s['qty'];

                WorkOrderSparePart::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'work_order_id' => $wo->id,
                    'repair_log_id' => $log->id,
                    'spare_part_id' => $s['part']->id,
                    'quantity_used' => $s['qty'],
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                ]);

                StockTransaction::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'spare_part_id' => $s['part']->id,
                    'user_id' => $s['tech']->id,
                    'transaction_type' => 'Stock-Out',
                    'quantity' => $s['qty'],
                    'reference_note' => "Used on {$s['num']}",
                ]);
            }
        });
    }
}
