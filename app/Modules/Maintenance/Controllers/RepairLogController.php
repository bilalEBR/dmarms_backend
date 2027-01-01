<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Services\MaintenancePhotoService;
use App\Modules\Maintenance\Services\RepairLogService;
use App\Modules\Maintenance\Services\WorkOrderLoader;
use App\Modules\Maintenance\Services\WorkOrderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RepairLogController extends Controller
{
    public function __construct(
        private readonly RepairLogService $repairLogs,
        private readonly MaintenancePhotoService $photos,
        private readonly WorkOrderLoader $loader,
        private readonly WorkOrderPresenter $presenter,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'work_order_id' => ['nullable', 'integer', 'exists:maint_work_orders,id'],
            'technical_review_status' => ['nullable', Rule::in([
                RepairLog::REVIEW_PENDING,
                RepairLog::REVIEW_APPROVED,
                RepairLog::REVIEW_REVISION_REQUESTED,
                RepairLog::REVIEW_REJECTED,
            ])],
            'latest_only' => ['nullable', 'boolean'],
        ]);

        $query = RepairLog::with([
            'workOrder.assetItem',
            'technician',
            'photos',
            'steps.photos',
            'steps.feedback.author',
            'feedback.author',
            'usedSpareParts.sparePart',
        ])->latest('submitted_at');

        if ($request->user()->hasRole('Technician')) {
            $query->where('technician_user_id', $request->user()->id);
        }

        foreach (['work_order_id', 'technical_review_status'] as $field) {
            if (array_key_exists($field, $filters) && $filters[$field] !== null) {
                $query->where($field, $filters[$field]);
            }
        }

        if ($request->boolean('latest_only')) {
            $query->whereNull('superseded_at');
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get()
                ->map(fn (RepairLog $log) => [
                    ...$this->presenter->log($log, $request->user()),
                    'work_order' => $log->workOrder
                        ? [
                            'id' => $log->workOrder->id,
                            'work_order_number' => $log->workOrder->work_order_number,
                            'type' => $log->workOrder->type,
                            'source' => $log->workOrder->source,
                            'status' => $log->workOrder->status,
                            'priority' => $log->workOrder->priority,
                            'production_verification_status' => $log->workOrder->production_verification_status,
                            'asset_item' => $log->workOrder->assetItem
                                ? [
                                    'id' => $log->workOrder->assetItem->id,
                                    'name' => $log->workOrder->assetItem->name,
                                    'status' => $log->workOrder->assetItem->status,
                                ]
                                : null,
                        ]
                        : null,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $log = RepairLog::with([
            'workOrder.assetItem',
            'technician',
            'technicalReviewedBy',
            'photos',
            'steps.photos',
            'steps.feedback.author',
            'feedback.author',
            'usedSpareParts.sparePart',
        ])->findOrFail($id);

        $this->assertTechnicianCanView($request, $log);

        return response()->json([
            'status' => 'success',
            'data' => $this->presenter->log($log, $request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'work_order_id' => ['required', 'integer', 'exists:maint_work_orders,id'],
            'repair_action_summary' => ['required', 'string', 'max:255'],
            'repair_secret_notes' => ['required', 'string'],
            'labor_hours' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'photos' => ['nullable', 'array'],
            'photo_captions' => ['nullable', 'array'],
            'steps' => ['nullable', 'array'],
            'steps.*.description' => ['required_with:steps', 'string'],
            'steps.*.photo_paths' => ['nullable', 'array'],
            'steps.*.photo_paths.*' => ['string'],
            'spare_parts' => ['nullable', 'array'],
            'spare_parts.*.id' => ['required', 'integer', 'exists:inv_spare_parts,id'],
            'spare_parts.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $workOrder = WorkOrder::findOrFail($validated['work_order_id']);

        $validated['photos'] = $this->photos->store($request, 'photos', 'maintenance/repair-logs');
        $validated['photo_captions'] = $request->input('photo_captions', []);

        $this->repairLogs->submit($workOrder, $request->user(), $validated);

        return $this->respondWithWorkOrder(
            $workOrder->fresh(),
            $request,
            'Repair log submitted. Awaiting Technical Review and Production Release.',
            201
        );
    }

    public function verifyOperator(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['nullable', Rule::in(['Approve', 'Reject'])],
            'reason' => ['required_if:decision,Reject', 'nullable', 'string', 'max:5000'],
        ]);

        $log = RepairLog::findOrFail($id);
        $decision = $validated['decision'] ?? 'Approve';

        if ($decision === 'Approve') {
            $this->repairLogs->approveProduction($log, $request->user());
        } else {
            $this->repairLogs->rejectProduction($log, $request->user(), $validated['reason']);
        }

        return $this->respondWithWorkOrder(
            $log->workOrder->fresh(),
            $request,
            $decision === 'Approve'
                ? 'Production Release Gate approved.'
                : 'Production Release Gate rejected.'
        );
    }

    public function approveTechnical(Request $request, int $id): JsonResponse
    {
        $log = RepairLog::findOrFail($id);
        $this->repairLogs->approveTechnical($log, $request->user());

        return $this->respondWithWorkOrder(
            $log->workOrder->fresh(),
            $request,
            'Technical Review Gate approved.'
        );
    }

    public function requestRevision(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $log = RepairLog::findOrFail($id);
        $this->repairLogs->requestRevision($log, $request->user(), $validated['reason']);

        return $this->respondWithWorkOrder(
            $log->workOrder->fresh(),
            $request,
            'Revision requested.'
        );
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $log = RepairLog::findOrFail($id);
        $this->repairLogs->reject($log, $request->user(), $validated['reason']);

        return $this->respondWithWorkOrder(
            $log->workOrder->fresh(),
            $request,
            'Repair log rejected.'
        );
    }

    public function feedback(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'step_id' => ['nullable', 'integer', 'exists:maint_repair_log_steps,id'],
        ]);

        $log = RepairLog::with('workOrder')->findOrFail($id);
        $this->assertTechnicianCanView($request, $log);

        $feedback = $this->repairLogs->feedback(
            $log,
            $request->user(),
            $validated['message'],
            $validated['step_id'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Feedback added.',
            'data' => [
                'id' => $feedback->id,
                'repair_log_id' => $feedback->repair_log_id,
                'step_id' => $feedback->step_id,
                'message' => $feedback->message,
                'is_system' => $feedback->is_system,
                'author' => $feedback->author
                    ? ['id' => $feedback->author->id, 'name' => $feedback->author->name]
                    : null,
                'created_at' => $feedback->created_at,
            ],
        ], 201);
    }

    private function assertTechnicianCanView(Request $request, RepairLog $log): void
    {
        if (! $request->user()->hasRole('Technician')) {
            return;
        }

        $isAssigned = $log->workOrder
            && (int) $log->workOrder->assigned_tech_id === (int) $request->user()->id;

        if (! $isAssigned && (int) $log->technician_user_id !== (int) $request->user()->id) {
            throw new HttpException(403, 'This repair log is not assigned to you.');
        }
    }

    private function respondWithWorkOrder(
        WorkOrder $workOrder,
        Request $request,
        string $message,
        int $status = 200
    ): JsonResponse {
        $this->loader->load($workOrder, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $this->presenter->detail($workOrder, $request->user()),
        ], $status);
    }
}
