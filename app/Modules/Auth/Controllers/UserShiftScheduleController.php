<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use App\Modules\Auth\Services\ShiftResolutionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UserShiftScheduleController extends Controller
{
    /**
     * The authenticated user's effective shift schedule for a day or date range.
     * Intentionally permission-free beyond auth:sanctum so operational roles
     * can see their own schedule without exposing the full plant roster.
     */
    public function me(Request $request, ShiftResolutionService $resolver): JsonResponse
    {
        $validated = $request->validate([
            'work_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        if (! empty($validated['start_date']) || ! empty($validated['end_date'])) {
            $from = Carbon::parse($validated['start_date'] ?? $validated['end_date'])->startOfDay();
            $to = Carbon::parse($validated['end_date'] ?? $validated['start_date'])->startOfDay();
            if ($from->diffInDays($to) > 45) {
                $to = $from->copy()->addDays(45);
            }
        } elseif (! empty($validated['work_date'])) {
            $from = Carbon::parse($validated['work_date'])->startOfDay();
            $to = $from->copy();
        } else {
            $from = Carbon::today();
            $to = $from->copy()->addDays(6);
        }

        return response()->json([
            'status' => 'success',
            'data' => $resolver->resolveScheduleRange($request->user(), $from, $to),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = UserShiftSchedule::with(['user', 'shiftTemplate']);

        // Single day (work_date) or a week/date range (start_date/end_date).
        $workDate = $request->query('work_date');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        if (is_string($workDate) && $workDate !== '') {
            $query->where('work_date', $workDate);
        } else {
            if (is_string($startDate) && $startDate !== '') {
                $query->where('work_date', '>=', $startDate);
            }
            if (is_string($endDate) && $endDate !== '') {
                $query->where('work_date', '<=', $endDate);
            }
        }

        $assignments = $query->orderBy('work_date')->orderBy('id')->get();

        return response()->json(['status' => 'success', 'data' => $assignments]);
    }

    /**
     * Who is on duty at a given instant (default: now), plant-scoped by
     * the caller's data scope. Feeds future work-order auto-assignment.
     */
    public function onDuty(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'at' => ['nullable', 'date'],
            'plant_id' => ['nullable', 'integer', 'exists:org_plants,id'],
        ]);

        $scope = $this->scope();
        $plantId = $scope->plantId ?: ($validated['plant_id'] ?? null);
        $at = isset($validated['at']) ? Carbon::parse($validated['at']) : Carbon::now();

        $service = app(ShiftResolutionService::class);
        $userIds = $service->onDutyUserIdsAt($at, $plantId, false);

        $users = User::with('roles')
            ->whereIn('id', $userIds)
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'roles' => $user->roles->map(fn ($role) => $role->name)->values(),
            ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'at' => $at->toDateTimeString(),
                'plant_id' => $plantId,
                'users' => $users,
            ],
        ]);
    }

    /**
     * Replace the target week's roster with the source week's, shifted
     * by exactly +7 days. One transaction so the target week is never
     * left half-copied.
     */
    public function copyWeek(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_week_start' => ['required', 'date'],
            'to_week_start' => ['required', 'date'],
            'plant_id' => ['nullable', 'integer', 'exists:org_plants,id'],
        ]);

        $scope = $this->scope();
        $plantId = $scope->plantId ?: ($validated['plant_id'] ?? null);

        $from = Carbon::parse($validated['from_week_start'])->startOfWeek(Carbon::MONDAY);
        $to = Carbon::parse($validated['to_week_start'])->startOfWeek(Carbon::MONDAY);
        $fromEnd = $from->copy()->addDays(6);
        $toEnd = $to->copy()->addDays(6);

        [$copied, $replaced] = DB::transaction(function () use ($from, $fromEnd, $to, $toEnd, $plantId) {
            $inPlant = fn () => UserShiftSchedule::query()
                ->when($plantId, fn ($query) => $query->where('plant_id', $plantId));

            $source = $inPlant()->whereBetween('work_date', [$from->toDateString(), $fromEnd->toDateString()])->get();
            $replaced = $inPlant()->whereBetween('work_date', [$to->toDateString(), $toEnd->toDateString()])->delete();

            foreach ($source as $row) {
                UserShiftSchedule::create([
                    'tenant_id' => $row->tenant_id,
                    'plant_id' => $row->plant_id,
                    'user_id' => $row->user_id,
                    'shift_template_id' => $row->shift_template_id,
                    'work_date' => Carbon::parse($row->work_date)->addDays(7)->toDateString(),
                ]);
            }

            return [$source->count(), $replaced];
        });

        return response()->json([
            'status' => 'success',
            'message' => "Week copied: {$copied} assignments in, {$replaced} replaced.",
            'data' => [
                'from_week_start' => $from->toDateString(),
                'to_week_start' => $to->toDateString(),
                'copied' => $copied,
                'replaced' => $replaced,
            ],
        ]);
    }

    /**
     * Flexible multi-week/multi-date schedule replication.
     * Replicates a source schedule window (e.g. 7 days or custom range)
     * across a target window (e.g. 1 week, 2 weeks, full month, etc.),
     * cycling through the source pattern day-by-day.
     */
    public function replicate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_start' => ['required', 'date'],
            'source_end' => ['required', 'date', 'after_or_equal:source_start'],
            'target_start' => ['required', 'date'],
            'target_end' => ['required', 'date', 'after_or_equal:target_start'],
            'copy_crew_schedules' => ['nullable', 'boolean'],
            'copy_staff_overrides' => ['nullable', 'boolean'],
            'plant_id' => ['nullable', 'integer', 'exists:org_plants,id'],
        ]);

        $scope = $this->scope();
        $plantId = $scope->plantId ?: ($validated['plant_id'] ?? null);

        $sourceStart = Carbon::parse($validated['source_start'])->startOfDay();
        $sourceEnd = Carbon::parse($validated['source_end'])->startOfDay();
        $targetStart = Carbon::parse($validated['target_start'])->startOfDay();
        $targetEnd = Carbon::parse($validated['target_end'])->startOfDay();

        $copyCrew = $validated['copy_crew_schedules'] ?? true;
        $copyStaff = $validated['copy_staff_overrides'] ?? true;

        $sourceDaysCount = $sourceStart->diffInDays($sourceEnd) + 1;

        [$crewCount, $staffCount] = DB::transaction(function () use (
            $sourceStart,
            $sourceEnd,
            $targetStart,
            $targetEnd,
            $sourceDaysCount,
            $copyCrew,
            $copyStaff,
            $plantId
        ) {
            $crewReplicated = 0;
            $staffReplicated = 0;

            // 1. Crew Matrix Schedules
            if ($copyCrew) {
                $crewSourceQuery = GroupShiftSchedule::query()
                    ->when($plantId, fn ($q) => $q->where('plant_id', $plantId))
                    ->whereBetween('schedule_date', [$sourceStart->toDateString(), $sourceEnd->toDateString()]);

                $sourceCrewRows = $crewSourceQuery->get();

                // Delete existing in target range
                GroupShiftSchedule::query()
                    ->when($plantId, fn ($q) => $q->where('plant_id', $plantId))
                    ->whereBetween('schedule_date', [$targetStart->toDateString(), $targetEnd->toDateString()])
                    ->delete();

                // Group source rows by relative day offset from $sourceStart (0 to $sourceDaysCount - 1)
                $crewByOffset = [];
                foreach ($sourceCrewRows as $row) {
                    $rowDate = Carbon::parse($row->schedule_date)->startOfDay();
                    $offset = $sourceStart->diffInDays($rowDate);
                    $crewByOffset[$offset][] = $row;
                }

                // Iterate through target dates
                $curr = $targetStart->copy();
                $targetIndex = 0;
                while ($curr->lte($targetEnd)) {
                    $sourceOffset = $targetIndex % $sourceDaysCount;
                    if (isset($crewByOffset[$sourceOffset])) {
                        foreach ($crewByOffset[$sourceOffset] as $src) {
                            GroupShiftSchedule::create([
                                'tenant_id' => $src->tenant_id,
                                'plant_id' => $src->plant_id,
                                'shift_group_id' => $src->shift_group_id,
                                'shift_template_id' => $src->shift_template_id,
                                'is_rest_day' => $src->is_rest_day,
                                'schedule_date' => $curr->toDateString(),
                            ]);
                            $crewReplicated++;
                        }
                    }
                    $curr->addDay();
                    $targetIndex++;
                }
            }

            // 2. Individual Staff Overrides
            if ($copyStaff) {
                $staffSourceQuery = UserShiftSchedule::query()
                    ->when($plantId, fn ($q) => $q->where('plant_id', $plantId))
                    ->whereBetween('work_date', [$sourceStart->toDateString(), $sourceEnd->toDateString()]);

                $sourceStaffRows = $staffSourceQuery->get();

                // Delete existing in target range
                UserShiftSchedule::query()
                    ->when($plantId, fn ($q) => $q->where('plant_id', $plantId))
                    ->whereBetween('work_date', [$targetStart->toDateString(), $targetEnd->toDateString()])
                    ->delete();

                // Group source rows by relative day offset
                $staffByOffset = [];
                foreach ($sourceStaffRows as $row) {
                    $rowDate = Carbon::parse($row->work_date)->startOfDay();
                    $offset = $sourceStart->diffInDays($rowDate);
                    $staffByOffset[$offset][] = $row;
                }

                $curr = $targetStart->copy();
                $targetIndex = 0;
                while ($curr->lte($targetEnd)) {
                    $sourceOffset = $targetIndex % $sourceDaysCount;
                    if (isset($staffByOffset[$sourceOffset])) {
                        foreach ($staffByOffset[$sourceOffset] as $src) {
                            UserShiftSchedule::create([
                                'tenant_id' => $src->tenant_id,
                                'plant_id' => $src->plant_id,
                                'user_id' => $src->user_id,
                                'shift_template_id' => $src->shift_template_id,
                                'is_rest_day' => $src->is_rest_day,
                                'work_date' => $curr->toDateString(),
                            ]);
                            $staffReplicated++;
                        }
                    }
                    $curr->addDay();
                    $targetIndex++;
                }
            }

            return [$crewReplicated, $staffReplicated];
        });

        return response()->json([
            'status' => 'success',
            'message' => "Schedule successfully replicated ({$crewCount} crew assignments, {$staffCount} staff assignments).",
            'data' => [
                'source_start' => $sourceStart->toDateString(),
                'source_end' => $sourceEnd->toDateString(),
                'target_start' => $targetStart->toDateString(),
                'target_end' => $targetEnd->toDateString(),
                'crew_schedules_replicated' => $crewCount,
                'staff_overrides_replicated' => $staffCount,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->scope();

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:auth_users,id'],
            'shift_template_id' => ['nullable', 'integer', 'exists:auth_shift_templates,id'],
            'is_rest_day' => ['nullable', 'boolean'],
            'work_date' => ['required', 'date'],
        ]);

        $isRestDay = (bool) ($validated['is_rest_day'] ?? false);

        if (! $isRestDay && empty($validated['shift_template_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'A shift template is required unless marked as a rest day.',
            ], 422);
        }

        if (! $scope->isGlobal()) {
            $validated['tenant_id'] = $scope->tenantId;
            if ($scope->plantId) {
                $validated['plant_id'] = $scope->plantId;
            }
        }

        if (! $scope->isGlobal() && $scope->plantId) {
            User::whereKey($validated['user_id'])->where('plant_id', $scope->plantId)->firstOrFail();
            if (! empty($validated['shift_template_id'])) {
                ShiftTemplate::whereKey($validated['shift_template_id'])
                    ->where('plant_id', $scope->plantId)
                    ->firstOrFail();
            }
        }

        $assignment = UserShiftSchedule::updateOrCreate(
            [
                'user_id' => $validated['user_id'],
                'work_date' => $validated['work_date'],
            ],
            [
                'tenant_id' => $validated['tenant_id'] ?? null,
                'plant_id' => $validated['plant_id'] ?? null,
                'shift_template_id' => $isRestDay ? null : ($validated['shift_template_id'] ?? null),
                'is_rest_day' => $isRestDay,
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => $assignment->fresh(['user', 'shiftTemplate']),
        ], 201);
    }

    /**
     * Bulk assign multiple workers to a shift template or Rest Day across multiple dates.
     */
    public function bulk(Request $request): JsonResponse
    {
        $scope = $this->scope();

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:auth_users,id'],
            'dates' => ['required', 'array', 'min:1'],
            'dates.*' => ['date'],
            'shift_template_id' => ['nullable', 'integer', 'exists:auth_shift_templates,id'],
            'is_rest_day' => ['nullable', 'boolean'],
            'clear' => ['nullable', 'boolean'],
        ]);

        $isRestDay = (bool) ($validated['is_rest_day'] ?? false);
        $clear = (bool) ($validated['clear'] ?? false);

        if (! $clear && ! $isRestDay && empty($validated['shift_template_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Provide a shift template, mark as rest day, or select clear.',
            ], 422);
        }

        $plantId = $scope->plantId;
        $tenantId = $scope->tenantId;

        $count = DB::transaction(function () use ($validated, $isRestDay, $clear, $plantId, $tenantId) {
            $updated = 0;
            foreach ($validated['user_ids'] as $userId) {
                foreach ($validated['dates'] as $workDate) {
                    if ($clear) {
                        UserShiftSchedule::where('user_id', $userId)
                            ->where('work_date', $workDate)
                            ->delete();
                        $updated++;
                    } else {
                        UserShiftSchedule::updateOrCreate(
                            [
                                'user_id' => $userId,
                                'work_date' => $workDate,
                            ],
                            [
                                'tenant_id' => $tenantId,
                                'plant_id' => $plantId,
                                'shift_template_id' => $isRestDay ? null : $validated['shift_template_id'],
                                'is_rest_day' => $isRestDay,
                            ]
                        );
                        $updated++;
                    }
                }
            }
            return $updated;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Successfully processed {$count} schedule assignments.",
            'data' => ['processed_count' => $count],
        ]);
    }

    public function destroy(UserShiftSchedule $assignment): JsonResponse
    {
        $assignment->delete();

        return response()->json(['status' => 'success', 'message' => 'Assignment removed.']);
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
