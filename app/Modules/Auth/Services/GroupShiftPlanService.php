<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Generates multi-week / monthly group shift schedules with optional
 * automatic weekly rotation, per-week overrides, and existing-roster protection.
 */
class GroupShiftPlanService
{
    /**
     * @param  array<int>  $rotationOrder
     * @param  array<int, array{shift_group_id: int, shift_template_id: int}>  $assignments
     * @param  array<int>  $restWeekdays  Carbon dayOfWeek integers (0 = Sunday .. 6 = Saturday)
     * @param  array<int, array{week: int, shift_group_id: int, shift_template_id: int|null}>  $weekOverrides
     * @return array{affected_cells: int, skipped_cells: int, weeks: int, start_date: string, end_date: string}
     */
    public function applyPlan(
        string $startDate,
        int $weeks,
        array $rotationOrder,
        array $assignments,
        bool $autoRotate,
        array $restWeekdays = [],
        array $weekOverrides = [],
        bool $preserveExisting = true,
    ): array {
        $start = Carbon::parse($startDate)->startOfDay();
        $endDate = $start->copy()->addDays(($weeks * 7) - 1);
        $now = Carbon::now();

        $groupIds = array_values(array_unique(array_column($assignments, 'shift_group_id')));
        $groups = ShiftGroup::whereIn('id', $groupIds)->get()->keyBy('id');

        $overrideMap = [];
        $overrideTemplateIds = [];
        foreach ($weekOverrides as $ov) {
            $key = ((int) $ov['week']) . '|' . ((int) $ov['shift_group_id']);
            $overrideMap[$key] = $ov['shift_template_id'] !== null ? (int) $ov['shift_template_id'] : null;
            if ($ov['shift_template_id'] !== null) {
                $overrideTemplateIds[] = (int) $ov['shift_template_id'];
            }
        }

        $templateIds = array_values(array_unique(array_merge(
            $rotationOrder,
            array_column($assignments, 'shift_template_id'),
            $overrideTemplateIds,
        )));
        $templates = ShiftTemplate::whereIn('id', $templateIds)->get()->keyBy('id');

        // Preload existing open schedules in the target window when preserving Daily Roster edits
        $existingKeys = [];
        if ($preserveExisting && $groupIds !== []) {
            $existingRows = GroupShiftSchedule::query()
                ->whereIn('shift_group_id', $groupIds)
                ->whereBetween('schedule_date', [$start->toDateString(), $endDate->toDateString()])
                ->whereNull('effective_to')
                ->get(['shift_group_id', 'schedule_date']);

            foreach ($existingRows as $row) {
                $d = is_string($row->schedule_date)
                    ? $row->schedule_date
                    : $row->schedule_date->format('Y-m-d');
                $existingKeys[$row->shift_group_id . '|' . $d] = true;
            }
        }

        $affected = 0;
        $skipped = 0;

        DB::transaction(function () use (
            $start,
            $weeks,
            $rotationOrder,
            $assignments,
            $autoRotate,
            $restWeekdays,
            $overrideMap,
            $preserveExisting,
            $existingKeys,
            $groups,
            $templates,
            $now,
            &$affected,
            &$skipped,
        ): void {
            $rotationCount = count($rotationOrder);

            for ($weekIdx = 0; $weekIdx < $weeks; $weekIdx++) {
                $weekNumber = $weekIdx + 1;

                foreach ($assignments as $entry) {
                    $groupId = (int) $entry['shift_group_id'];
                    $group = $groups->get($groupId);
                    if (! $group) {
                        continue;
                    }

                    $overrideKey = $weekNumber . '|' . $groupId;
                    if (array_key_exists($overrideKey, $overrideMap)) {
                        $weekShiftId = $overrideMap[$overrideKey];
                    } else {
                        $initialShiftId = (int) $entry['shift_template_id'];
                        $weekShiftId = $initialShiftId;

                        if ($autoRotate && $rotationCount > 0) {
                            $pos = array_search($initialShiftId, $rotationOrder, true);
                            if ($pos !== false) {
                                $weekShiftId = (int) $rotationOrder[($pos + $weekIdx) % $rotationCount];
                            }
                        }
                    }

                    /** @var ShiftTemplate|null $weekTemplate */
                    $weekTemplate = $weekShiftId ? $templates->get($weekShiftId) : null;

                    for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
                        $date = $start->copy()->addDays(($weekIdx * 7) + $dayOffset);
                        $dateStr = $date->toDateString();

                        if ($preserveExisting && isset($existingKeys[$groupId . '|' . $dateStr])) {
                            $skipped++;
                            continue;
                        }

                        // Explicit null override for this week = leave unscheduled / rest
                        $isRestDay = $weekShiftId === null || in_array($date->dayOfWeek, $restWeekdays, true);

                        if (! $preserveExisting) {
                            $this->closeOrDeleteOpenRows($groupId, $dateStr, $now);
                        }

                        $dayShiftId = $isRestDay ? null : $weekShiftId;
                        $effectiveFrom = (! $isRestDay && $weekTemplate && $this->isShiftActiveAt($weekTemplate, $dateStr, $now))
                            ? $now
                            : null;

                        GroupShiftSchedule::create([
                            'tenant_id' => $group->tenant_id,
                            'plant_id' => $group->plant_id,
                            'shift_group_id' => $groupId,
                            'shift_template_id' => $dayShiftId,
                            'schedule_date' => $dateStr,
                            'is_rest_day' => $isRestDay,
                            'effective_from' => $effectiveFrom,
                            'effective_to' => null,
                        ]);

                        $affected++;
                    }
                }
            }
        });

        return [
            'affected_cells' => $affected,
            'skipped_cells' => $skipped,
            'weeks' => $weeks,
            'start_date' => $start->toDateString(),
            'end_date' => $endDate->toDateString(),
        ];
    }

    private function closeOrDeleteOpenRows(int $groupId, string $dateStr, Carbon $now): void
    {
        $openRows = GroupShiftSchedule::with('shiftTemplate')
            ->where('shift_group_id', $groupId)
            ->where('schedule_date', $dateStr)
            ->whereNull('effective_to')
            ->get();

        foreach ($openRows as $row) {
            if ($row->shiftTemplate && $this->isShiftActiveAt($row->shiftTemplate, $dateStr, $now)) {
                $row->update(['effective_to' => $now]);
            } else {
                $row->delete();
            }
        }
    }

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
