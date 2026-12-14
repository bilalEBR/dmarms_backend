<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Resolves a worker's effective shift and whether they are on duty.
 *
 * Effective shift =
 * 1. Individual date roster override (auth_user_shift_schedules)
 * 2. Group date shift schedule (auth_group_shift_schedules) if user belongs to a shift group
 * 3. User's active default shift (auth_users.default_shift_template_id).
 */
class ShiftResolutionService
{
    /**
     * Effective shift for the date of `$at` (override beats group, group beats default).
     */
    public function effectiveShiftAt(User $user, CarbonInterface $at): ?ShiftTemplate
    {
        $dates = [$at->toDateString()];
        $overrides = $this->overrideMap([$user->id], $dates);
        $groupOverrides = $user->shift_group_id ? $this->groupOverrideMap([$user->shift_group_id], $dates) : [];

        return $this->shiftRow(
            $user,
            $at->toDateString(),
            $overrides,
            $groupOverrides,
            $at
        );
    }

    /**
     * Resolve a user's effective daily shift schedule across [$from, $to] inclusive.
     *
     * @return list<array<string, mixed>>
     */
    public function resolveScheduleRange(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        $user->loadMissing(['shiftGroup', 'defaultShiftTemplate']);

        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        $dates = [];

        while ($cursor->lte($end)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        if ($dates === []) {
            return [];
        }

        $overrides = $this->overrideMap([$user->id], $dates);
        $groupOverrides = $user->shift_group_id ? $this->groupOverrideMap([$user->shift_group_id], $dates) : [];
        $groupPayload = $user->shiftGroup ? [
            'id' => $user->shiftGroup->id,
            'name' => $user->shiftGroup->name,
            'code' => $user->shiftGroup->code,
            'color' => $user->shiftGroup->color,
        ] : null;

        $rows = [];
        foreach ($dates as $date) {
            $isRestDay = false;
            $source = 'unassigned';
            $shiftTemplate = null;

            $overrideKey = $user->id . '|' . $date;
            if (array_key_exists($overrideKey, $overrides)) {
                $override = $overrides[$overrideKey];
                $source = 'override';
                $isRestDay = (bool) $override->is_rest_day;
                $shiftTemplate = $isRestDay ? null : $override->shiftTemplate;
            } elseif ($user->shift_group_id && array_key_exists($user->shift_group_id . '|' . $date, $groupOverrides)) {
                $groupSchedule = $this->matchingGroupSchedule($groupOverrides[$user->shift_group_id . '|' . $date], null);
                if ($groupSchedule) {
                    $source = 'group';
                    $isRestDay = (bool) $groupSchedule->is_rest_day;
                    $shiftTemplate = $isRestDay ? null : $groupSchedule->shiftTemplate;
                }
            } elseif ($user->defaultShiftTemplate) {
                $source = 'default';
                $shiftTemplate = $user->defaultShiftTemplate;
            }

            $rows[] = [
                'date' => $date,
                'is_rest_day' => $isRestDay,
                'source' => $source,
                'shift_group' => $groupPayload,
                'shift_template' => $shiftTemplate ? [
                    'id' => $shiftTemplate->id,
                    'shift_name' => $shiftTemplate->shift_name,
                    'start_time' => $shiftTemplate->start_time,
                    'end_time' => $shiftTemplate->end_time,
                    'is_active' => (bool) $shiftTemplate->is_active,
                ] : null,
            ];
        }

        return $rows;
    }

    /**
     * Is the user on duty at this exact instant?
     * Handles overnight shifts crossing midnight in both directions.
     */
    public function isOnDutyAt(User $user, CarbonInterface $at): bool
    {
        $date = $at->toDateString();
        $yesterday = $at->copy()->subDay()->toDateString();
        $dates = [$date, $yesterday];
        $overrides = $this->overrideMap([$user->id], $dates);
        $groupOverrides = $user->shift_group_id ? $this->groupOverrideMap([$user->shift_group_id], $dates) : [];

        return $this->evaluate($user, $at->format('H:i:s'), $date, $yesterday, $overrides, $groupOverrides, $at);
    }

    /**
     * Bulk lookup: user ids on duty at `$at`, optionally within one plant.
     * Only active staff are ever on duty. Tenant scoping comes from the
     * models' global scopes.
     *
     * @return Collection<int, int>
     */
    public function onDutyUserIdsAt(
        CarbonInterface $at,
        ?int $plantId = null,
        bool $includeDefaultFallback = true,
    ): Collection {
        $date = $at->toDateString();
        $yesterday = $at->copy()->subDay()->toDateString();
        $dates = [$date, $yesterday];

        $users = User::query()
            ->with('defaultShiftTemplate')
            ->when($plantId, fn ($query) => $query->where('plant_id', $plantId))
            ->where('is_active', true)
            ->get();

        if ($users->isEmpty()) {
            return collect();
        }

        $userIds = $users->pluck('id')->all();
        $groupIds = $users->pluck('shift_group_id')->filter()->unique()->all();

        $overrides = $this->overrideMap($userIds, $dates);
        $groupOverrides = $this->groupOverrideMap($groupIds, $dates);
        $time = $at->format('H:i:s');

        return $users
            ->filter(fn ($user) => $this->evaluate($user, $time, $date, $yesterday, $overrides, $groupOverrides, $at, $includeDefaultFallback))
            ->pluck('id')
            ->values();
    }

    /**
     * The override row for each "userId|date" key, shift templates eager-loaded.
     *
     * @param  array<int>  $userIds
     * @param  array<int, string>  $dates
     * @return array<string, UserShiftSchedule>
     */
    private function overrideMap(array $userIds, array $dates): array
    {
        if ($userIds === [] || $dates === []) {
            return [];
        }

        return UserShiftSchedule::with('shiftTemplate')
            ->whereIn('user_id', $userIds)
            ->whereIn('work_date', $dates)
            ->get()
            ->mapWithKeys(fn (UserShiftSchedule $row) => [
                $row->user_id . '|' . $row->work_date => $row,
            ])
            ->all();
    }

    /**
     * Group schedules for each "groupId|date" key (supports multiple mid-shift windows).
     *
     * @param  array<int>  $groupIds
     * @param  array<int, string>  $dates
     * @return array<string, Collection<int, GroupShiftSchedule>>
     */
    private function groupOverrideMap(array $groupIds, array $dates): array
    {
        if ($groupIds === [] || $dates === []) {
            return [];
        }

        return GroupShiftSchedule::with('shiftTemplate')
            ->whereIn('shift_group_id', $groupIds)
            ->whereIn('schedule_date', $dates)
            ->get()
            ->groupBy(fn (GroupShiftSchedule $row) => $row->shift_group_id . '|' . (is_string($row->schedule_date) ? $row->schedule_date : $row->schedule_date->format('Y-m-d')))
            ->all();
    }

    /**
     * Shift in force on a date: individual roster override beats group,
     * group schedule beats default baseline.
     *
     * @param  array<string, UserShiftSchedule>  $overrides
     * @param  array<string, Collection<int, GroupShiftSchedule>>  $groupOverrides
     */
    private function shiftRow(
        User $user,
        string $date,
        array $overrides,
        array $groupOverrides = [],
        ?CarbonInterface $at = null,
        bool $includeDefaultFallback = true,
    ): ?ShiftTemplate {
        // 1. Individual worker override (highest priority)
        $key = $user->id . '|' . $date;
        if (array_key_exists($key, $overrides)) {
            $schedule = $overrides[$key];
            if ($schedule->is_rest_day) {
                return null; // Explicitly off-duty on individual rest day
            }
            return $schedule->shiftTemplate;
        }

        // 2. Inherited Shift Group schedule (Group A, Group B, Group C)
        if ($user->shift_group_id) {
            $groupKey = $user->shift_group_id . '|' . $date;
            if (array_key_exists($groupKey, $groupOverrides)) {
                $rows = $groupOverrides[$groupKey];
                $groupSchedule = $this->matchingGroupSchedule($rows, $at);

                if (! $groupSchedule) {
                    return null; // Group had a mid-shift window that already closed before `$at`
                }
                if ($groupSchedule->is_rest_day) {
                    return null; // Explicitly off-duty on group rotating rest day
                }
                return $groupSchedule->shiftTemplate;
            }
        }

        // 3. User default baseline (excluded when strictly checking explicit roster)
        return $includeDefaultFallback ? $user->defaultShiftTemplate : null;
    }

    /**
     * @param  Collection<int, GroupShiftSchedule>  $rows
     */
    private function matchingGroupSchedule(Collection $rows, ?CarbonInterface $at): ?GroupShiftSchedule
    {
        if (! $at) {
            return $rows->firstWhere('effective_to', null) ?? $rows->last();
        }

        return $rows->first(function (GroupShiftSchedule $row) use ($at): bool {
            $afterStart = $row->effective_from === null || $at->gte($row->effective_from);
            $beforeEnd = $row->effective_to === null || $at->lt($row->effective_to);

            return $afterStart && $beforeEnd;
        });
    }

    /**
     * @param  array<string, UserShiftSchedule>  $overrides
     * @param  array<string, Collection<int, GroupShiftSchedule>>  $groupOverrides
     */
    private function evaluate(
        User $user,
        string $time,
        string $date,
        string $yesterday,
        array $overrides,
        array $groupOverrides = [],
        ?CarbonInterface $at = null,
        bool $includeDefaultFallback = true,
    ): bool {
        $current = $this->shiftRow($user, $date, $overrides, $groupOverrides, $at, $includeDefaultFallback);
        if ($current && $current->is_active && $this->coversSameDay($current, $time)) {
            return true;
        }

        // Morning tail of the previous date's overnight shift.
        $previous = $this->shiftRow($user, $yesterday, $overrides, $groupOverrides, $at, $includeDefaultFallback);
        if ($previous && $previous->is_active && $this->isOvernight($previous) && $time <= $previous->end_time) {
            return true;
        }

        return false;
    }

    /**
     * Does this date's shift cover `$time` on its own calendar day?
     * (The overnight morning tail is handled separately via yesterday's row.)
     */
    private function coversSameDay(ShiftTemplate $shift, string $time): bool
    {
        if ($shift->start_time === $shift->end_time) {
            return true; // 24-hour coverage
        }

        if (! $this->isOvernight($shift)) {
            return $time >= $shift->start_time && $time <= $shift->end_time;
        }

        return $time >= $shift->start_time; // evening half; morning half belongs to the next date
    }

    private function isOvernight(ShiftTemplate $shift): bool
    {
        return $shift->start_time > $shift->end_time;
    }
}
