<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Resolves a worker's effective shift and whether they are on duty.
 *
 * Effective shift = date roster override (auth_user_shift_schedules)
 * when one exists for the date, otherwise the user's active default
 * shift (auth_users.default_shift_template_id).
 *
 * Convention: `work_date` is the date a shift STARTS. A Night Shift
 * dated Mon 22:00-06:00 runs Mon 22:00 -> Tue 06:00, so its morning
 * tail belongs to Tuesday's check while the row is dated Monday.
 */
class ShiftResolutionService
{
    /**
     * Effective shift for the date of `$at` (override beats default).
     * Callers decide whether an inactive template still counts.
     */
    public function effectiveShiftAt(User $user, CarbonInterface $at): ?ShiftTemplate
    {
        return $this->shiftRow(
            $user,
            $at->toDateString(),
            $this->overrideMap([$user->id], [$at->toDateString()])
        );
    }

    /**
     * Is the user on duty at this exact instant?
     * Handles overnight shifts crossing midnight in both directions.
     */
    public function isOnDutyAt(User $user, CarbonInterface $at): bool
    {
        $date = $at->toDateString();
        $yesterday = $at->copy()->subDay()->toDateString();
        $overrides = $this->overrideMap([$user->id], [$date, $yesterday]);

        return $this->evaluate($user, $at->format('H:i:s'), $date, $yesterday, $overrides);
    }

    /**
     * Bulk lookup: user ids on duty at `$at`, optionally within one plant.
     * Only active staff are ever on duty. Tenant scoping comes from the
     * models' global scopes.
     *
     * @return Collection<int, int>
     */
    public function onDutyUserIdsAt(CarbonInterface $at, ?int $plantId = null): Collection
    {
        $date = $at->toDateString();
        $yesterday = $at->copy()->subDay()->toDateString();

        $users = User::query()
            ->with('defaultShiftTemplate')
            ->when($plantId, fn ($query) => $query->where('plant_id', $plantId))
            ->where('is_active', true)
            ->get();

        if ($users->isEmpty()) {
            return collect();
        }

        $overrides = $this->overrideMap($users->pluck('id')->all(), [$date, $yesterday]);
        $time = $at->format('H:i:s');

        return $users
            ->filter(fn ($user) => $this->evaluate($user, $time, $date, $yesterday, $overrides))
            ->pluck('id')
            ->values();
    }

    /**
     * The override row for each "userId|date" key, shift templates eager-loaded.
     *
     * @param  array<int>  $userIds
     * @param  array<int, string>  $dates
     * @return array<string, ShiftTemplate>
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
                $row->user_id . '|' . $row->work_date => $row->shiftTemplate,
            ])
            ->all();
    }

    /**
     * Shift in force on a date: roster override, else default baseline.
     *
     * @param  array<string, ShiftTemplate>  $overrides
     */
    private function shiftRow(User $user, string $date, array $overrides): ?ShiftTemplate
    {
        return $overrides[$user->id . '|' . $date] ?? $user->defaultShiftTemplate;
    }

    /**
     * @param  array<string, ShiftTemplate>  $overrides
     */
    private function evaluate(User $user, string $time, string $date, string $yesterday, array $overrides): bool
    {
        $current = $this->shiftRow($user, $date, $overrides);
        if ($current && $current->is_active && $this->coversSameDay($current, $time)) {
            return true;
        }

        // Morning tail of the previous date's overnight shift.
        $previous = $this->shiftRow($user, $yesterday, $overrides);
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
