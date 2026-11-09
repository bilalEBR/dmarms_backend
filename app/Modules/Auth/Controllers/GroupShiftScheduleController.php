<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GroupShiftScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = GroupShiftSchedule::with(['group', 'shiftTemplate']);

        $plantId = $request->query('plant_id');
        if ($plantId) {
            $query->where('plant_id', $plantId);
        }

        $groupId = $request->query('shift_group_id');
        if ($groupId) {
            $query->where('shift_group_id', $groupId);
        }

        $date = $request->query('schedule_date');
        if ($date) {
            $query->where('schedule_date', $date);
        }

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        if ($startDate && $endDate) {
            $query->whereBetween('schedule_date', [$startDate, $endDate]);
        } elseif ($startDate) {
            $query->where('schedule_date', '>=', $startDate);
        } elseif ($endDate) {
            $query->where('schedule_date', '<=', $endDate);
        }

        $schedules = $query->orderBy('schedule_date')->get();

        return response()->json([
            'status' => 'success',
            'data' => $schedules,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shift_group_id' => 'required|exists:auth_shift_groups,id',
            'shift_template_id' => 'nullable|exists:auth_shift_templates,id',
            'schedule_date' => 'required|date_format:Y-m-d',
            'is_rest_day' => 'sometimes|boolean',
        ]);

        $group = ShiftGroup::findOrFail($validated['shift_group_id']);

        $isRestDay = $validated['is_rest_day'] ?? false;
        $shiftTemplateId = $isRestDay ? null : ($validated['shift_template_id'] ?? null);

        $schedule = GroupShiftSchedule::updateOrCreate(
            [
                'shift_group_id' => $group->id,
                'schedule_date' => $validated['schedule_date'],
            ],
            [
                'tenant_id' => $group->tenant_id,
                'plant_id' => $group->plant_id,
                'shift_template_id' => $shiftTemplateId,
                'is_rest_day' => $isRestDay,
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => $schedule->load(['group', 'shiftTemplate']),
        ]);
    }

    public function destroy(GroupShiftSchedule $schedule): JsonResponse
    {
        $schedule->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Group shift schedule removed.',
        ]);
    }

    /**
     * Bulk assign or clear group shift schedules across multiple groups and dates
     */
    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_ids' => 'required|array|min:1',
            'group_ids.*' => 'integer|exists:auth_shift_groups,id',
            'dates' => 'required|array|min:1',
            'dates.*' => 'date_format:Y-m-d',
            'shift_template_id' => 'nullable|integer|exists:auth_shift_templates,id',
            'is_rest_day' => 'sometimes|boolean',
            'clear' => 'sometimes|boolean',
        ]);

        $groupIds = $validated['group_ids'];
        $dates = $validated['dates'];
        $clear = $validated['clear'] ?? false;
        $isRestDay = $validated['is_rest_day'] ?? false;
        $shiftTemplateId = $isRestDay ? null : ($validated['shift_template_id'] ?? null);

        $groups = ShiftGroup::whereIn('id', $groupIds)->get()->keyBy('id');

        $affectedCount = 0;

        DB::transaction(function () use ($groupIds, $dates, $clear, $isRestDay, $shiftTemplateId, $groups, &$affectedCount) {
            if ($clear) {
                $affectedCount = GroupShiftSchedule::whereIn('shift_group_id', $groupIds)
                    ->whereIn('schedule_date', $dates)
                    ->delete();
                return;
            }

            foreach ($groupIds as $groupId) {
                $group = $groups->get($groupId);
                if (!$group) continue;

                foreach ($dates as $date) {
                    GroupShiftSchedule::updateOrCreate(
                        [
                            'shift_group_id' => $groupId,
                            'schedule_date' => $date,
                        ],
                        [
                            'tenant_id' => $group->tenant_id,
                            'plant_id' => $group->plant_id,
                            'shift_template_id' => $shiftTemplateId,
                            'is_rest_day' => $isRestDay,
                        ]
                    );
                    $affectedCount++;
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $clear
                ? "Cleared group schedules."
                : ($isRestDay ? "Scheduled Rest Day for groups." : "Assigned shift to groups."),
            'affected_cells' => $affectedCount,
        ]);
    }
}
