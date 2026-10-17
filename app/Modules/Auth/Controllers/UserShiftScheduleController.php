<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class UserShiftScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = UserShiftSchedule::with(['user', 'shiftTemplate']);

        $workDate = $request->query('work_date');
        if (is_string($workDate) && $workDate !== '') {
            $query->where('work_date', $workDate);
        }

        $assignments = $query->orderBy('work_date')->orderBy('id')->get();

        return response()->json(['status' => 'success', 'data' => $assignments]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->scope();

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:auth_users,id'],
            'shift_template_id' => ['required', 'integer', 'exists:auth_shift_templates,id'],
            'work_date' => ['required', 'date'],
        ]);

        if (! $scope->isGlobal()) {
            $validated['tenant_id'] = $scope->tenantId;
            if ($scope->plantId) {
                $validated['plant_id'] = $scope->plantId;
            }
        }

        if (! $scope->isGlobal() && $scope->plantId) {
            User::whereKey($validated['user_id'])->where('plant_id', $scope->plantId)->firstOrFail();
            ShiftTemplate::whereKey($validated['shift_template_id'])
                ->where('plant_id', $scope->plantId)
                ->firstOrFail();
        }

        $assignment = UserShiftSchedule::updateOrCreate(
            [
                'user_id' => $validated['user_id'],
                'work_date' => $validated['work_date'],
            ],
            [
                'tenant_id' => $validated['tenant_id'] ?? null,
                'plant_id' => $validated['plant_id'] ?? null,
                'shift_template_id' => $validated['shift_template_id'],
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => $assignment->fresh(['user', 'shiftTemplate']),
        ], 201);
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
