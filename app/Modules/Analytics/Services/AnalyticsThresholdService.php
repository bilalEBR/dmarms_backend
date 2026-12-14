<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Analytics\Models\AnalyticsPlantThreshold;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Plant;

class AnalyticsThresholdService
{
    public function canEdit(?User $actor): bool
    {
        if (! $actor || $actor->plant_id !== null) {
            return false;
        }

        return $actor->hasAnyRole(['Company Manager', 'Super Admin']);
    }

    /**
     * Return thresholds for all visible plants in the actor's tenant/plant scope.
     *
     * @return array{can_edit: bool, plants: list<array<string, mixed>>}
     */
    public function listForActor(User $actor): array
    {
        $plants = Plant::query()
            ->orderBy('plant_name')
            ->get(['id', 'tenant_id', 'plant_name', 'code']);

        $savedByPlant = AnalyticsPlantThreshold::query()
            ->with('updatedBy:id,name')
            ->get()
            ->keyBy('plant_id');

        $rows = $plants->map(function (Plant $plant) use ($savedByPlant): array {
            $saved = $savedByPlant->get($plant->id);

            return [
                'plant_id' => $plant->id,
                'plant_name' => $plant->plant_name,
                'code' => $plant->code,
                'is_customized' => $saved !== null,
                'updated_at' => $saved?->updated_at?->toISOString(),
                'updated_by' => $saved?->updatedBy?->name,
                ...$this->formatThreshold($saved),
            ];
        })->values()->all();

        return [
            'can_edit' => $this->canEdit($actor),
            'plants' => $rows,
        ];
    }

    /**
     * Resolve effective thresholds for a plant (or defaults for multi-plant/company view).
     *
     * @return array<string, float|int>
     */
    public function forPlant(?int $plantId): array
    {
        if ($plantId === null) {
            return AnalyticsPlantThreshold::defaults();
        }

        $saved = AnalyticsPlantThreshold::query()
            ->where('plant_id', $plantId)
            ->first();

        return $this->formatThreshold($saved);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function upsertForPlant(Plant $plant, User $actor, array $attributes): array
    {
        $record = AnalyticsPlantThreshold::updateOrCreate(
            ['plant_id' => $plant->id],
            [
                'tenant_id' => $plant->tenant_id,
                'baseline_hours' => $attributes['baseline_hours'],
                'mtbf_healthy_hours' => $attributes['mtbf_healthy_hours'],
                'mtbf_moderate_hours' => $attributes['mtbf_moderate_hours'],
                'mttr_healthy_minutes' => $attributes['mttr_healthy_minutes'],
                'mttr_moderate_minutes' => $attributes['mttr_moderate_minutes'],
                'availability_healthy_percent' => $attributes['availability_healthy_percent'],
                'availability_moderate_percent' => $attributes['availability_moderate_percent'],
                'cost_healthy_etb' => $attributes['cost_healthy_etb'],
                'cost_moderate_etb' => $attributes['cost_moderate_etb'],
                'cost_watchlist_percent' => $attributes['cost_watchlist_percent'],
                'cost_replace_percent' => $attributes['cost_replace_percent'],
                'updated_by_user_id' => $actor->id,
            ],
        );

        return [
            'plant_id' => $plant->id,
            'plant_name' => $plant->plant_name,
            'code' => $plant->code,
            'is_customized' => true,
            'updated_at' => $record->updated_at?->toISOString(),
            'updated_by' => $actor->name,
            ...$this->formatThreshold($record),
        ];
    }

    /**
     * Scale MTBF thresholds proportionally from baseline_hours to the period's scheduled operating hours.
     *
     * @param  array<string, float|int>  $threshold
     * @return array{baseline_hours: float, scheduled_hours: float, healthy_hours: float, moderate_hours: float}
     */
    public function scaleMtbfThresholds(array $threshold, float $scheduledHours): array
    {
        $baseline = max(0.01, (float) $threshold['baseline_hours']);
        $factor = max(0.0, $scheduledHours) / $baseline;

        return [
            'baseline_hours' => round($baseline, 2),
            'scheduled_hours' => round($scheduledHours, 1),
            'healthy_hours' => round((float) $threshold['mtbf_healthy_hours'] * $factor, 1),
            'moderate_hours' => round((float) $threshold['mtbf_moderate_hours'] * $factor, 1),
        ];
    }

    /**
     * @param  array{healthy_hours: float, moderate_hours: float}  $scaled
     */
    public function rateMtbf(float $mtbfHours, array $scaled): string
    {
        if ($mtbfHours >= $scaled['healthy_hours']) {
            return 'EXCELLENT';
        }
        if ($mtbfHours >= $scaled['moderate_hours']) {
            return 'GOOD';
        }

        return 'POOR_RELIABILITY';
    }

    /**
     * @param  array<string, float|int>  $threshold
     */
    public function rateMttr(float $mttrMinutes, array $threshold): string
    {
        if ($mttrMinutes <= (int) $threshold['mttr_healthy_minutes']) {
            return 'EXCELLENT';
        }
        if ($mttrMinutes <= (int) $threshold['mttr_moderate_minutes']) {
            return 'GOOD';
        }

        return 'POOR';
    }

    /**
     * @param  array<string, float|int>  $threshold
     */
    public function rateAvailability(float $availabilityPercent, array $threshold): string
    {
        if ($availabilityPercent >= (float) $threshold['availability_healthy_percent']) {
            return 'EXCELLENT';
        }
        if ($availabilityPercent >= (float) $threshold['availability_moderate_percent']) {
            return 'GOOD';
        }

        return 'POOR';
    }

    /**
     * Scale ETB spend thresholds proportionally from baseline_hours to the period's scheduled operating hours.
     *
     * @param  array<string, float|int>  $threshold
     * @return array{baseline_hours: float, scheduled_hours: float, healthy_etb: float, moderate_etb: float}
     */
    public function scaleCostThresholds(array $threshold, float $scheduledHours): array
    {
        $baseline = max(0.01, (float) $threshold['baseline_hours']);
        $factor = max(0.0, $scheduledHours) / $baseline;

        return [
            'baseline_hours' => round($baseline, 2),
            'scheduled_hours' => round($scheduledHours, 1),
            'healthy_etb' => round((float) $threshold['cost_healthy_etb'] * $factor, 2),
            'moderate_etb' => round((float) $threshold['cost_moderate_etb'] * $factor, 2),
        ];
    }

    /**
     * @param  array{healthy_etb: float, moderate_etb: float}  $scaledCost
     */
    public function rateCost(float $totalCost, array $scaledCost): string
    {
        if ($totalCost <= $scaledCost['healthy_etb']) {
            return 'EXCELLENT';
        }
        if ($totalCost <= $scaledCost['moderate_etb']) {
            return 'GOOD';
        }

        return 'POOR';
    }

    /**
     * @return array<string, float|int>
     */
    private function formatThreshold(?AnalyticsPlantThreshold $record): array
    {
        $defaults = AnalyticsPlantThreshold::defaults();

        if (! $record) {
            return $defaults;
        }

        return [
            'baseline_hours' => (float) $record->baseline_hours,
            'mtbf_healthy_hours' => (float) $record->mtbf_healthy_hours,
            'mtbf_moderate_hours' => (float) $record->mtbf_moderate_hours,
            'mttr_healthy_minutes' => (int) $record->mttr_healthy_minutes,
            'mttr_moderate_minutes' => (int) $record->mttr_moderate_minutes,
            'availability_healthy_percent' => (float) $record->availability_healthy_percent,
            'availability_moderate_percent' => (float) $record->availability_moderate_percent,
            'cost_healthy_etb' => (float) $record->cost_healthy_etb,
            'cost_moderate_etb' => (float) $record->cost_moderate_etb,
            'cost_watchlist_percent' => (float) $record->cost_watchlist_percent,
            'cost_replace_percent' => (float) $record->cost_replace_percent,
        ];
    }
}

