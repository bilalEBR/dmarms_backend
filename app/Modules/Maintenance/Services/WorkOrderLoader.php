<?php

namespace App\Modules\Maintenance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;

class WorkOrderLoader
{
    /**
     * Load every relationship needed to build a role-safe detail payload.
     */
    public function load(WorkOrder $workOrder, User $user): WorkOrder
    {
        $workOrder->load([
            'assetItem',
            'faultCategory',
            'reportedBy',
            'assignedTech',
            'photos',
            'downtimeRecord',
            'selectedRepairLog.technician',
        ]);

        $canSeeRepairDetails = $user->hasRole('Technician') || $user->hasRole('Technical Manager');

        if ($canSeeRepairDetails) {
            $workOrder->load([
                'usedSpareParts.sparePart',
                'repairLogs.technician',
                'repairLogs.photos',
                'repairLogs.steps.photos',
                'repairLogs.feedback.author',
                'repairLogs.usedSpareParts.sparePart',
                'repairLog' => fn ($query) => $query->with([
                    'technician',
                    'photos',
                    'steps.photos',
                    'feedback.author',
                    'usedSpareParts.sparePart',
                ]),
            ]);
        } else {
            $workOrder->load('repairLog.technician');
        }

        return $workOrder;
    }
}
