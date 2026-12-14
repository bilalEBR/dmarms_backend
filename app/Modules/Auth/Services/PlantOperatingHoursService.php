<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\UserShiftSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class PlantOperatingHoursService
{
    /**
     * Resolve per-plant scheduled operating hours (for 1 asset) across [$from, $to].
     *
     * Priority per plant:
     * 1. Daily shift roster (auth_group_shift_schedules + auth_user_shift_schedules),
     *    respecting mid-shift effective_from/effective_to and merging overlaps.
     * 2. Active shift templates (if the plant has never used the daily roster).
     * 3. 24h/day calendar fallback (if neither roster nor shift templates exist).
     *
     * @param  array<int>  $plantIds
     * @return array<int, array{hours: float, source: string}>
     */
    public function scheduledHoursByPlant(
        array $plantIds,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $overrideDays = null,
    ): array {
        $plantIds = array_values(array_unique(array_filter($plantIds)));
        if ($plantIds === []) {
            return [];
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $days = $overrideDays ?? max(1, (int) Carbon::parse($fromDate)->diffInDays(Carbon::parse($toDate)) + 1);

        // Determine which plants have ever used the daily shift roster.
        $plantsWithGroupRoster = GroupShiftSchedule::query()
            ->whereIn('plant_id', $plantIds)
            ->distinct()
            ->pluck('plant_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $plantsWithUserRoster = UserShiftSchedule::query()
            ->whereIn('plant_id', $plantIds)
            ->distinct()
            ->pluck('plant_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $rosterPlantSet = array_flip(array_merge($plantsWithGroupRoster, $plantsWithUserRoster));

        $groupRows = GroupShiftSchedule::with('shiftTemplate')
            ->whereIn('plant_id', $plantIds)
            ->whereBetween('schedule_date', [$fromDate, $toDate])
            ->where('is_rest_day', false)
            ->get()
            ->groupBy('plant_id');

        $userRows = UserShiftSchedule::with('shiftTemplate')
            ->whereIn('plant_id', $plantIds)
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->where('is_rest_day', false)
            ->get()
            ->groupBy('plant_id');

        $templatesByPlant = ShiftTemplate::query()
            ->whereIn('plant_id', $plantIds)
            ->where('is_active', true)
            ->get()
            ->groupBy('plant_id');

        $result = [];

        foreach ($plantIds as $plantId) {
            $plantId = (int) $plantId;

            if (isset($rosterPlantSet[$plantId])) {
                $hours = $this->sumRosterHours(
                    $groupRows->get($plantId, collect()),
                    $userRows->get($plantId, collect()),
                );

                $result[$plantId] = [
                    'hours' => round($hours, 1),
                    'source' => 'shift_roster',
                ];
                continue;
            }

            $templates = $templatesByPlant->get($plantId, collect());
            if ($templates->isNotEmpty()) {
                $dailyHours = $this->sumTemplateDailyHours($templates, $fromDate);
                $result[$plantId] = [
                    'hours' => round($dailyHours * $days, 1),
                    'source' => 'shift_templates',
                ];
                continue;
            }

            $result[$plantId] = [
                'hours' => round($days * 24.0, 1),
                'source' => 'calendar_24h',
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, GroupShiftSchedule>  $groupRows
     * @param  Collection<int, UserShiftSchedule>  $userRows
     */
    private function sumRosterHours(Collection $groupRows, Collection $userRows): float
    {
        $intervals = [];

        foreach ($groupRows as $row) {
            if (! $row->shiftTemplate) {
                continue;
            }
            $date = is_string($row->schedule_date)
                ? $row->schedule_date
                : $row->schedule_date->format('Y-m-d');

            $interval = $this->buildInterval(
                $date,
                $row->shiftTemplate,
                $row->effective_from,
                $row->effective_to,
            );
            if ($interval) {
                $intervals[] = $interval;
            }
        }

        foreach ($userRows as $row) {
            if (! $row->shiftTemplate) {
                continue;
            }
            $date = is_string($row->work_date)
                ? $row->work_date
                : $row->work_date->format('Y-m-d');

            $interval = $this->buildInterval($date, $row->shiftTemplate, null, null);
            if ($interval) {
                $intervals[] = $interval;
            }
        }

        return $this->mergedMinutes($intervals) / 60;
    }

    /**
     * @param  Collection<int, ShiftTemplate>  $templates
     */
    private function sumTemplateDailyHours(Collection $templates, string $referenceDate): float
    {
        $intervals = [];
        foreach ($templates as $template) {
            $interval = $this->buildInterval($referenceDate, $template, null, null);
            if ($interval) {
                $intervals[] = $interval;
            }
        }

        return min(24.0, $this->mergedMinutes($intervals) / 60);
    }

    /**
     * @return array{0: int, 1: int}|null Unix timestamp pair [start, end]
     */
    private function buildInterval(
        string $date,
        ShiftTemplate $shift,
        ?CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo,
    ): ?array {
        $start = Carbon::parse($date . ' ' . $shift->start_time);
        $end = Carbon::parse($date . ' ' . $shift->end_time);

        if ($shift->start_time === $shift->end_time) {
            $end = $start->copy()->addDay();
        } elseif ($shift->start_time > $shift->end_time) {
            $end = $end->addDay();
        }

        if ($effectiveFrom && $effectiveFrom->gt($start)) {
            $start = $effectiveFrom->copy();
        }
        if ($effectiveTo && $effectiveTo->lt($end)) {
            $end = $effectiveTo->copy();
        }

        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();

        if ($endTs <= $startTs) {
            return null;
        }

        return [$startTs, $endTs];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $intervals
     */
    private function mergedMinutes(array $intervals): float
    {
        if ($intervals === []) {
            return 0.0;
        }

        usort($intervals, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $merged = [$intervals[0]];
        for ($i = 1, $count = count($intervals); $i < $count; $i++) {
            $lastIdx = count($merged) - 1;
            if ($intervals[$i][0] <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $intervals[$i][1]);
            } else {
                $merged[] = $intervals[$i];
            }
        }

        $seconds = 0;
        foreach ($merged as [$s, $e]) {
            $seconds += ($e - $s);
        }

        return $seconds / 60;
    }
}
