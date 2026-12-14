<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\ShiftResolutionService;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderPhoto;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Services\MaintenancePhotoService;
use App\Modules\Maintenance\Services\RepairLogService;
use App\Modules\Maintenance\Services\WorkOrderLoader;
use App\Modules\Maintenance\Services\WorkOrderPresenter;
use App\Modules\Maintenance\Services\WorkOrderWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkOrderController extends Controller
{
    public function __construct(
        private readonly WorkOrderWorkflowService $workflow,
        private readonly WorkOrderPresenter $presenter,
        private readonly RepairLogService $repairLogs,
        private readonly MaintenancePhotoService $photos,
        private readonly WorkOrderLoader $loader,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'assigned_tech_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'reported_by_user_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'status' => ['nullable', Rule::in([
                WorkOrder::STATUS_PENDING,
                WorkOrder::STATUS_ASSIGNED,
                WorkOrder::STATUS_IN_PROGRESS,
                WorkOrder::STATUS_HANDOVER,
                WorkOrder::STATUS_READY_FOR_VERIFICATION,
                WorkOrder::STATUS_REOPENED,
                WorkOrder::STATUS_COMPLETED,
                WorkOrder::STATUS_REJECTED,
            ])],
            'priority' => ['nullable', Rule::in(['Critical', 'High', 'Medium', 'Low'])],
            'type' => ['nullable', Rule::in(['Corrective_Breakdown', 'Preventive_Scheduled'])],
            'source' => ['nullable', Rule::in([
                WorkOrder::SOURCE_OPERATOR,
                WorkOrder::SOURCE_MANAGER,
                WorkOrder::SOURCE_PM,
            ])],
            'asset_item_id' => ['nullable', 'integer', 'exists:asset_items,id'],
            'fault_category_id' => ['nullable', 'integer', 'exists:maint_fault_categories,id'],
            'assigned_to_me' => ['nullable', 'boolean'],
            'reported_by_me' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'completed' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'paginate' => ['nullable', 'boolean'],
        ]);

        $query = WorkOrder::with([
            'assetItem',
            'faultCategory',
            'reportedBy',
            'assignedTech',
            'repairLog.technician',
            'photos',
            'downtimeRecord',
        ])->latest();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($builder) use ($like) {
                $builder->where('work_order_number', 'like', $like)
                    ->orWhere('issue_description', 'like', $like)
                    ->orWhereHas('assetItem', function ($asset) use ($like) {
                        $asset->where('name', 'like', $like)
                            ->orWhere('serial_number', 'like', $like);
                    })
                    ->orWhereHas('assignedTech', function ($tech) use ($like) {
                        $tech->where('name', 'like', $like);
                    })
                    ->orWhereHas('reportedBy', function ($reporter) use ($like) {
                        $reporter->where('name', 'like', $like);
                    });
            });
        }

        foreach ([
            'assigned_tech_id',
            'reported_by_user_id',
            'status',
            'priority',
            'type',
            'source',
            'asset_item_id',
            'fault_category_id',
        ] as $field) {
            if (array_key_exists($field, $filters) && $filters[$field] !== null) {
                $query->where($field, $filters[$field]);
            }
        }

        if ($request->boolean('assigned_to_me')) {
            $query->where('assigned_tech_id', $request->user()->id);
        }

        if ($request->boolean('reported_by_me')) {
            $query->where('reported_by_user_id', $request->user()->id);
        }

        if ($request->has('active')) {
            if ($request->boolean('active')) {
                $query->whereIn('status', WorkOrder::OPEN_STATUSES);
            } else {
                $query->whereNotIn('status', WorkOrder::OPEN_STATUSES);
            }
        } elseif ($request->boolean('completed')) {
            $query->whereIn('status', [WorkOrder::STATUS_COMPLETED, WorkOrder::STATUS_REJECTED]);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $paginated = $query->paginate($perPage);

            $statsBase = WorkOrder::query();
            if ($request->boolean('assigned_to_me')) {
                $statsBase->where('assigned_tech_id', $request->user()->id);
            } elseif ($request->boolean('reported_by_me')) {
                $statsBase->where('reported_by_user_id', $request->user()->id);
            }

            $statsOpen = (clone $statsBase)->whereIn('status', WorkOrder::OPEN_STATUSES)->count();
            $statsAssigned = (clone $statsBase)->where('status', WorkOrder::STATUS_ASSIGNED)->count();
            $statsInProgress = (clone $statsBase)->where('status', WorkOrder::STATUS_IN_PROGRESS)->count();
            $statsVerification = (clone $statsBase)->where('status', WorkOrder::STATUS_READY_FOR_VERIFICATION)->count();
            $statsCompleted = (clone $statsBase)->where('status', WorkOrder::STATUS_COMPLETED)->count();

            $items = collect($paginated->items())
                ->map(fn (WorkOrder $workOrder) => $this->presenter->list($workOrder, $request->user()))
                ->values()
                ->all();

            return response()->json([
                'status' => 'success',
                'data' => $items,
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'stats' => [
                        'open' => $statsOpen,
                        'assigned' => $statsAssigned,
                        'in_progress' => $statsInProgress,
                        'verification' => $statsVerification,
                        'completed' => $statsCompleted,
                    ],
                ],
            ]);
        }

        $workOrders = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $workOrders
                ->map(fn (WorkOrder $workOrder) => $this->presenter->list($workOrder, $request->user()))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $workOrder = WorkOrder::findOrFail($id);
        $this->loadForResponse($workOrder, $request->user());

        return response()->json([
            'status' => 'success',
            'data' => $this->presenter->detail($workOrder, $request->user()),
        ]);
    }

    /**
     * Production Operator point-of-failure breakdown report.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_item_id' => ['required', 'integer', 'exists:asset_items,id'],
            'fault_category_id' => ['nullable', 'integer', 'exists:maint_fault_categories,id'],
            'priority' => ['required', Rule::in(['Critical', 'High', 'Medium', 'Low'])],
            'issue_description' => ['nullable', 'string'],
            'photos' => ['nullable', 'array'],
            'photo_captions' => ['nullable', 'array'],
        ]);

        $asset = AssetItem::findOrFail($validated['asset_item_id']);
        $this->assertFaultCategory($validated['fault_category_id'] ?? null, $asset);

        $workOrder = $this->workflow->create([
            'department_id' => $asset->department_id,
            'fault_category_id' => $validated['fault_category_id'] ?? null,
            'reported_by_user_id' => $request->user()->id,
            'type' => 'Corrective_Breakdown',
            'priority' => $validated['priority'],
            'source' => WorkOrder::SOURCE_OPERATOR,
            'issue_description' => !empty($validated['issue_description'])
                ? $validated['issue_description']
                : 'Machine breakdown reported by operator',
        ], $asset, true);

        $this->attachWorkOrderPhotos($request, $workOrder);
        $workOrder = $workOrder->fresh();
        $this->loadForResponse($workOrder, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Fault report submitted and work order created.',
            'data' => $this->presenter->detail($workOrder, $request->user()),
        ], 201);
    }

    /**
     * Technical Manager manual work order.
     */
    public function storeManual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_item_id' => ['required', 'integer', 'exists:asset_items,id'],
            'fault_category_id' => ['nullable', 'integer', 'exists:maint_fault_categories,id'],
            'type' => ['required', Rule::in(['Corrective_Breakdown', 'Preventive_Scheduled'])],
            'priority' => ['required', Rule::in(['Critical', 'High', 'Medium', 'Low'])],
            'issue_description' => ['required', 'string'],
            'requires_downtime' => ['nullable', 'boolean'],
            'photos' => ['nullable', 'array'],
            'photo_captions' => ['nullable', 'array'],
        ]);

        $asset = AssetItem::findOrFail($validated['asset_item_id']);
        $this->assertFaultCategory($validated['fault_category_id'] ?? null, $asset);

        $workOrder = $this->workflow->create([
            'department_id' => $asset->department_id,
            'fault_category_id' => $validated['fault_category_id'] ?? null,
            'reported_by_user_id' => $request->user()->id,
            'type' => $validated['type'],
            'priority' => $validated['priority'],
            'source' => WorkOrder::SOURCE_MANAGER,
            'issue_description' => $validated['issue_description'],
        ], $asset, (bool) ($validated['requires_downtime'] ?? false));

        $this->attachWorkOrderPhotos($request, $workOrder);
        $workOrder = $workOrder->fresh();
        $this->loadForResponse($workOrder, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Manual work order created.',
            'data' => $this->presenter->detail($workOrder, $request->user()),
        ], 201);
    }

    public function assignmentSuggestions(Request $request): JsonResponse
    {
        $shiftResolver = app(ShiftResolutionService::class);
        $now = Carbon::now();

        $technicians = User::whereHas('roles', fn ($query) => $query->where('name', 'Technician'))
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (User $technician) use ($shiftResolver, $now) {
                $onDuty = $shiftResolver->isOnDutyAt($technician, $now);

                return [
                    'id' => $technician->id,
                    'name' => $technician->name,
                    'on_duty' => $onDuty,
                    'open_work_orders' => WorkOrder::where('assigned_tech_id', $technician->id)
                        ->whereIn('status', WorkOrder::OPEN_STATUSES)
                        ->count(),
                ];
            })
            ->sortBy('open_work_orders')
            ->sortByDesc('on_duty')
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'at' => $now->toDateTimeString(),
                'technicians' => $technicians,
            ],
        ]);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'assigned_tech_id' => ['required', 'integer', 'exists:auth_users,id'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->assign($workOrder, $validated['assigned_tech_id'], $request->user());

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Technician assigned. Awaiting acceptance.');
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->accept($workOrder, $request->user());

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Assignment accepted.');
    }

    public function start(Request $request, int $id): JsonResponse
    {
        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->start($workOrder, $request->user());

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Work started.');
    }

    public function handover(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->handover($workOrder, $request->user(), $validated['notes'] ?? null);

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Work handed over.');
    }

    public function shiftHandoff(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->shiftHandoff($workOrder, $request->user(), $validated['note']);

        return $this->respondWithDetail(
            $workOrder->fresh(),
            $request->user(),
            'Work order handed off to next shift.'
        );
    }

    public function verifyProduction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['Approve', 'Reject'])],
            'reason' => ['required_if:decision,Reject', 'nullable', 'string', 'max:5000'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $latestLog = $workOrder->repairLog()->first();

        if ($latestLog) {
            if ($validated['decision'] === 'Approve') {
                $this->repairLogs->approveProduction($latestLog, $request->user());
            } else {
                $this->repairLogs->rejectProduction($latestLog, $request->user(), $validated['reason']);
            }
        } else {
            if ($validated['decision'] === 'Approve') {
                $this->workflow->productionApprove($workOrder, $request->user());
            } else {
                $this->workflow->productionReject($workOrder, $request->user(), $validated['reason']);
            }
        }

        return $this->respondWithDetail(
            $workOrder->fresh(),
            $request->user(),
            $validated['decision'] === 'Approve'
                ? 'Production Release Gate approved.'
                : 'Production Release Gate rejected.'
        );
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->reopen($workOrder, $request->user(), $validated['reason']);

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Work order reopened.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:5000'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $this->workflow->cancel($workOrder, $request->user(), $validated['reason'] ?? null);

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Work order cancelled.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $workOrder = WorkOrder::findOrFail($id);

        if (
            ! $user->hasRole('Technical Manager')
            && (int) $workOrder->reported_by_user_id !== (int) $user->id
        ) {
            throw new HttpException(403, 'You are not allowed to delete this work order.');
        }

        $this->workflow->deleteUnassigned($workOrder, $user);

        return response()->json([
            'status' => 'success',
            'message' => 'Work order deleted.',
            'data' => null,
        ]);
    }

    public function selectRepairLog(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'repair_log_id' => ['required', 'integer', 'exists:maint_repair_logs,id'],
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $log = $workOrder->repairLogs()->whereKey($validated['repair_log_id'])->firstOrFail();

        if ($log->technical_review_status !== RepairLog::REVIEW_APPROVED) {
            throw new HttpException(422, 'Only a technically approved repair log can be selected for asset history.');
        }

        $workOrder->update(['selected_repair_log_id' => $log->id]);

        return $this->respondWithDetail($workOrder->fresh(), $request->user(), 'Repair log selected for asset history.');
    }

    private function assertFaultCategory(?int $faultCategoryId, AssetItem $asset): void
    {
        if ($faultCategoryId === null) {
            return;
        }

        $exists = FaultCategory::whereKey($faultCategoryId)
            ->where('plant_id', $asset->plant_id)
            ->exists();

        if (! $exists) {
            throw new HttpException(422, 'The selected fault category does not belong to this asset plant.');
        }
    }

    private function attachWorkOrderPhotos(Request $request, WorkOrder $workOrder): void
    {
        $paths = $this->photos->store($request, 'photos', 'maintenance/faults');
        $captions = $request->input('photo_captions', []);
        $captions = is_array($captions) ? array_values($captions) : [];

        foreach ($paths as $index => $path) {
            WorkOrderPhoto::create([
                'work_order_id' => $workOrder->id,
                'photo_path' => $path,
                'caption' => is_string($captions[$index] ?? null) ? $captions[$index] : null,
            ]);
        }
    }

    private function respondWithDetail(WorkOrder $workOrder, User $user, string $message): JsonResponse
    {
        $this->loader->load($workOrder, $user);

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $this->presenter->detail($workOrder, $user),
        ]);
    }

    private function loadForResponse(WorkOrder $workOrder, User $user): void
    {
        $this->loader->load($workOrder, $user);
    }
}
