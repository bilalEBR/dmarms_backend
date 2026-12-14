<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Services\GroupShiftPlanService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GroupShiftScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = GroupShiftSchedule::with(['group', 'shiftTemplate']);

        if (! $request->boolean('include_history')) {
            $now = Carbon::now();
            $query->where(function ($q) use ($now): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $now);
            });
        }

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
        $now = Carbon::now();
        $date = $validated['schedule_date'];
        $isRestDay = $validated['is_rest_day'] ?? false;
        $shiftTemplateId = $isRestDay ? null : ($validated['shift_template_id'] ?? null);
        $shiftTemplate = $shiftTemplateId ? ShiftTemplate::find($shiftTemplateId) : null;

        $schedule = DB::transaction(function () use ($group, $date, $isRestDay, $shiftTemplateId, $shiftTemplate, $now): GroupShiftSchedule {
            $this->closeOrDeleteOpenRows([$group->id], [$date], $now);

            $effectiveFrom = ($shiftTemplate && $this->isShiftActiveAt($shiftTemplate, $date, $now))
                ? $now
                : null;

            return GroupShiftSchedule::create([
                'tenant_id' => $group->tenant_id,
                'plant_id' => $group->plant_id,
                'shift_group_id' => $group->id,
                'shift_template_id' => $shiftTemplateId,
                'schedule_date' => $date,
                'is_rest_day' => $isRestDay,
                'effective_from' => $effectiveFrom,
                'effective_to' => null,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'data' => $schedule->load(['group', 'shiftTemplate']),
        ]);
    }

    public function destroy(GroupShiftSchedule $schedule): JsonResponse
    {
        $schedule->loadMissing('shiftTemplate');
        $now = Carbon::now();
        $date = is_string($schedule->schedule_date)
            ? $schedule->schedule_date
            : $schedule->schedule_date->format('Y-m-d');

        if (
            $schedule->effective_to === null
            && $schedule->shiftTemplate
            && $this->isShiftActiveAt($schedule->shiftTemplate, $date, $now)
        ) {
            $schedule->update(['effective_to' => $now]);
        } else {
            $schedule->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Group shift schedule removed.',
        ]);
    }

    /**
     * Bulk assign or clear group shift schedules across multiple groups and dates.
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
        $shiftTemplate = $shiftTemplateId ? ShiftTemplate::find($shiftTemplateId) : null;

        $groups = ShiftGroup::whereIn('id', $groupIds)->get()->keyBy('id');
        $now = Carbon::now();
        $affectedCount = 0;

        DB::transaction(function () use ($groupIds, $dates, $clear, $isRestDay, $shiftTemplateId, $shiftTemplate, $groups, $now, &$affectedCount): void {
            if ($clear) {
                $affectedCount = $this->closeOrDeleteOpenRows($groupIds, $dates, $now);

                return;
            }

            foreach ($groupIds as $groupId) {
                $group = $groups->get($groupId);
                if (! $group) {
                    continue;
                }

                foreach ($dates as $date) {
                    $this->closeOrDeleteOpenRows([$groupId], [$date], $now);

                    $effectiveFrom = ($shiftTemplate && $this->isShiftActiveAt($shiftTemplate, $date, $now))
                        ? $now
                        : null;

                    GroupShiftSchedule::create([
                        'tenant_id' => $group->tenant_id,
                        'plant_id' => $group->plant_id,
                        'shift_group_id' => $groupId,
                        'shift_template_id' => $shiftTemplateId,
                        'schedule_date' => $date,
                        'is_rest_day' => $isRestDay,
                        'effective_from' => $effectiveFrom,
                        'effective_to' => null,
                    ]);
                    $affectedCount++;
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $clear
                ? 'Cleared group schedules.'
                : ($isRestDay ? 'Scheduled Rest Day for groups.' : 'Assigned shift to groups.'),
            'affected_cells' => $affectedCount,
        ]);
    }

    /**
     * Plan weekly or monthly group schedules with optional automatic weekly rotation.
     */
    public function plan(Request $request, GroupShiftPlanService $planService): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d', 'after:today'],
            'weeks' => ['required', 'integer', 'min:1', 'max:12'],
            'auto_rotate' => ['sometimes', 'boolean'],
            'preserve_existing' => ['sometimes', 'boolean'],
            'rotation_order' => ['nullable', 'array'],
            'rotation_order.*' => ['integer', 'exists:auth_shift_templates,id'],
            'rest_weekdays' => ['nullable', 'array'],
            'rest_weekdays.*' => ['integer', 'min:0', 'max:6'],
            'assignments' => ['required', 'array', 'min:1'],
            'assignments.*.shift_group_id' => ['required', 'integer', 'exists:auth_shift_groups,id'],
            'assignments.*.shift_template_id' => ['required', 'integer', 'exists:auth_shift_templates,id'],
            'week_overrides' => ['nullable', 'array'],
            'week_overrides.*.week' => ['required', 'integer', 'min:1', 'max:12'],
            'week_overrides.*.shift_group_id' => ['required', 'integer', 'exists:auth_shift_groups,id'],
            'week_overrides.*.shift_template_id' => ['nullable', 'integer', 'exists:auth_shift_templates,id'],
        ]);

        $summary = $planService->applyPlan(
            startDate: $validated['start_date'],
            weeks: (int) $validated['weeks'],
            rotationOrder: $validated['rotation_order'] ?? [],
            assignments: $validated['assignments'],
            autoRotate: (bool) ($validated['auto_rotate'] ?? false),
            restWeekdays: $validated['rest_weekdays'] ?? [],
            weekOverrides: $validated['week_overrides'] ?? [],
            preserveExisting: (bool) ($validated['preserve_existing'] ?? true),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Scheduled ' . $summary['weeks'] . ' week(s) of group shifts.',
            'data' => $summary,
        ]);
    }

    /**
     * Close open schedules that are currently active (preserving worked history)
     * and hard-delete future/unstarted schedules.
     *
     * @param  array<int>  $groupIds
     * @param  array<int, string>  $dates
     */
    private function closeOrDeleteOpenRows(array $groupIds, array $dates, Carbon $now): int
    {
        $openRows = GroupShiftSchedule::with('shiftTemplate')
            ->whereIn('shift_group_id', $groupIds)
            ->whereIn('schedule_date', $dates)
            ->whereNull('effective_to')
            ->get();

        $affected = 0;
        foreach ($openRows as $row) {
            $date = is_string($row->schedule_date)
                ? $row->schedule_date
                : $row->schedule_date->format('Y-m-d');

            if ($row->shiftTemplate && $this->isShiftActiveAt($row->shiftTemplate, $date, $now)) {
                $row->update(['effective_to' => $now]);
            } else {
                $row->delete();
            }
            $affected++;
        }

        return $affected;
    }

    /**
     * Is `$shift` scheduled for `$date` currently running at `$now`?
     */
    private function isShiftActiveAt(ShiftTemplate $shift, string $date, Carbon $now): bool
    {
        if (! $shift->is_active) {
            return false;
        }

        $start = Carbon::parse($date . ' ' . $shift->start_time);
        $end = Carbon::parse($date . ' ' . $shift->end_time);

        if ($shift->start_time === $shift->end_time) {
            $end = $start->copy()->addDay();
        } elseif ($shift->start_time > $shift->end_time) {
            $end = $end->addDay();
        }

        return $now->gte($start) && $now->lt($end);
    }
}
