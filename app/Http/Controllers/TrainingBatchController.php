<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GramPanchayat;
use App\Models\SystemSetting;
use App\Models\TrainingBatch;
use App\Models\TrainingModule;
use App\Models\TrainingPlan;
use App\Models\TrainingTier;
use App\Models\User;
use App\Models\Venue;
use App\Services\GpClusterService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TrainingBatchController extends Controller
{
    public function __construct(protected GpClusterService $clusterService) {}
    /**
     * Display a listing of training batches with filters.
     */
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $this->authorize('viewAny', TrainingBatch::class);

        $query = TrainingBatch::forUserScope($user)
            ->with(['tier', 'district', 'block', 'gpCluster', 'venue', 'trainers']);

        // Filters
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('batch_code', 'like', "%{$search}%")
                  ->orWhere('remarks', 'like', "%{$search}%");
            });
        }

        if ($request->filled('tier_id')) {
            $query->where('training_tier_id', $request->input('tier_id'));
        }

        if ($request->filled('district_id')) {
            $query->where('district_id', $request->input('district_id'));
        }

        if ($request->filled('block_id')) {
            $query->where('block_id', $request->input('block_id'));
        }

        if ($request->filled('status')) {
            $status = $request->input('status');
            if ($status === 'in_progress') {
                $query->whereIn('status', [
                    TrainingBatch::STATUS_IN_PROGRESS,
                    TrainingBatch::STATUS_AWAITING_EVIDENCE,
                    TrainingBatch::STATUS_CORRECTION_REQUIRED,
                ]);
            } elseif ($status === 'submitted') {
                $query->whereIn('status', [
                    TrainingBatch::STATUS_SUBMITTED,
                    TrainingBatch::STATUS_UNDER_REVIEW,
                ]);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('date_from')) {
            $query->whereDate('scheduled_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('scheduled_date', '<=', $request->input('date_to'));
        }

        if ($request->boolean('overdue_only')) {
            $query->whereNotIn('status', [TrainingBatch::STATUS_VERIFIED, TrainingBatch::STATUS_CLOSED, TrainingBatch::STATUS_SUBMITTED])
                  ->where('submission_deadline', '<', Carbon::now());
        }

        $batches = $query->orderByDesc('scheduled_date')->paginate(15)->withQueryString();

        // Reference master data for filters
        $tiers = TrainingTier::where('is_active', true)->get();
        $districts = District::where('is_active', true)->get();
        if ($user->hasRole('district-coordinator')) {
            $assignedIds = $user->assignedDistricts()->pluck('districts.id')->toArray();
            $districts = $districts->whereIn('id', $assignedIds);
        }

        return view('batches.index', compact('batches', 'tiers', 'districts'));
    }

    /**
     * Show form for scheduling a new batch.
     */
    public function create(): View
    {
        $this->authorize('create', TrainingBatch::class);

        /** @var User $user */
        $user = Auth::user();

        $activePlan = TrainingPlan::where('status', 'active')->firstOrFail();
        $hierarchyData = $this->buildFormHierarchyData($user);

        $selectedDistrictId = !empty($hierarchyData['selectedDistrictId']) ? (int) $hierarchyData['selectedDistrictId'] : null;
        $trainers = $this->resolveFormTrainers($user, $selectedDistrictId);
        $venues = Venue::where('is_active', true)->get();
        $modules = TrainingModule::where('is_active', true)->orderBy('module_number')->get();

        return view('batches.create', array_merge(
            compact('activePlan', 'trainers', 'venues', 'modules'),
            $hierarchyData
        ));
    }

    /**
     * Store a newly created batch.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', TrainingBatch::class);

        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'training_tier_id' => ['required', 'exists:training_tiers,id'],
            'district_id' => ['nullable', 'exists:districts,id'],
            'block_id' => ['nullable', 'exists:blocks,id'],
            'gp_cluster_id' => ['nullable', 'integer', 'exists:gp_clusters,id'],
            'venue_id' => ['nullable', 'exists:venues,id'],
            'scheduled_date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required'],
            'end_time' => ['required', 'after:start_time'],
            'planned_participants' => ['required', 'integer', 'min:1', 'max:500'],
            'primary_trainer_id' => ['required', 'exists:users,id'],
            'co_trainer_id' => ['nullable', 'exists:users,id', 'different:primary_trainer_id'],
            'modules' => ['required', 'array', 'min:1'],
            'modules.*' => ['exists:training_modules,id'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        [$tier, $blockId, $gpClusterId, $assignedGpIds] = $this->resolveTierHierarchy($validated, $user);
        $this->validateAssignedTrainers($validated, $user);

        // Generate deterministic unique Batch Code
        $tierCode = match ($tier->code) {
            'directorate' => 'DIR',
            'district' => 'DST',
            'block' => 'BLK',
            'gram_panchayat' => 'GP',
            default => 'GEN',
        };

        $distCode = 'STA';
        if (!empty($validated['district_id'])) {
            $distCode = District::where('id', $validated['district_id'])->value('code') ?? 'DST';
        }

        $seq = TrainingBatch::withTrashed()->count() + 1;
        do {
            $batchCode = sprintf('OSDP-%s-%s-%04d', $tierCode, $distCode, $seq);
            $seq++;
        } while (TrainingBatch::withTrashed()->where('batch_code', $batchCode)->exists());

        // Calculate 48-hour submission deadline from end of scheduled session
        $deadlineHours = (int)SystemSetting::get('submission_deadline_hours', 48);
        $scheduledEnd = Carbon::parse($validated['scheduled_date'] . ' ' . $validated['end_time']);
        $submissionDeadline = $scheduledEnd->copy()->addHours($deadlineHours);

        $activePlan = TrainingPlan::where('status', 'active')->firstOrFail();

        DB::transaction(function () use ($validated, $blockId, $gpClusterId, $assignedGpIds, $batchCode, $submissionDeadline, $activePlan, $user) {
            $batch = TrainingBatch::create([
                'batch_code' => $batchCode,
                'training_plan_id' => $activePlan->id,
                'training_tier_id' => $validated['training_tier_id'],
                'district_id' => $validated['district_id'] ?? null,
                'block_id' => $blockId,
                'gp_cluster_id' => $gpClusterId,
                'venue_id' => $validated['venue_id'] ?? null,
                'scheduled_date' => $validated['scheduled_date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'status' => TrainingBatch::STATUS_SCHEDULED,
                'planned_participants' => $validated['planned_participants'],
                'submission_deadline' => $submissionDeadline,
                'remarks' => $validated['remarks'] ?? null,
                'created_by' => $user->id,
            ]);

            // Assign primary trainer
            $batch->trainers()->attach($validated['primary_trainer_id'], ['role' => 'primary']);

            // Assign co-trainer if provided
            if (!empty($validated['co_trainer_id'])) {
                $batch->trainers()->attach($validated['co_trainer_id'], ['role' => 'co-trainer']);
            }

            // Sync GPs exclusively from the selected GP cluster
            if (!empty($assignedGpIds)) {
                $batch->clusterGps()->sync($assignedGpIds);
            }

            // Sync covered modules
            $batch->modules()->sync($validated['modules']);

            AuditLog::record('batch_created', $batch, null, $batch->toArray());
        });

        return redirect()->route('batches.index')->with('status', "Training Batch {$batchCode} scheduled successfully!");
    }

    /**
     * Display batch details, attendance summary, evidence status, and review logs.
     */
    public function show(TrainingBatch $batch): View
    {
        $this->authorize('view', $batch);

        $batch->load([
            'plan',
            'tier',
            'district',
            'block',
            'gpCluster.district',
            'venue',
            'trainers',
            'clusterGps.block',
            'modules',
            'uploads.uploader',
            'summary',
            'feedback',
            'reviews.reviewer',
            'fieldVerifications.monitor',
            'batchParticipants.participant',
            'batchParticipants.attendance',
        ]);

        $evidenceStatus = $batch->evidence_status;

        return view('batches.show', compact('batch', 'evidenceStatus'));
    }

    /**
     * Show form for editing batch parameters.
     */
    public function edit(TrainingBatch $batch): View
    {
        $this->authorize('update', $batch);

        /** @var User $user */
        $user = Auth::user();

        $hierarchyData = $this->buildFormHierarchyData($user, $batch);

        $selectedDistrictId = !empty($hierarchyData['selectedDistrictId']) ? (int) $hierarchyData['selectedDistrictId'] : null;
        $trainers = $this->resolveFormTrainers($user, $selectedDistrictId, $batch);

        $venues = Venue::where('is_active', true)->orderBy('name')->get();

        $modules = TrainingModule::where('is_active', true)
            ->orWhereIn('id', $batch->modules->pluck('id'))
            ->orderBy('module_number')
            ->get();

        $primaryTrainer = $batch->trainers->firstWhere('pivot.role', 'primary') ?? $batch->trainers->first();
        $coTrainer = $batch->trainers->firstWhere('pivot.role', 'co-trainer');
        $primaryTrainerId = $primaryTrainer?->id;
        $coTrainerId = $coTrainer?->id;

        $selectedModuleIds = $batch->modules->pluck('id')->toArray();

        return view('batches.edit', array_merge(
            compact('batch', 'trainers', 'venues', 'modules', 'primaryTrainerId', 'coTrainerId', 'selectedModuleIds'),
            $hierarchyData
        ));
    }

    /**
     * Update batch parameters and handle status transitions.
     */
    public function update(Request $request, TrainingBatch $batch): RedirectResponse
    {
        $this->authorize('update', $batch);

        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'training_tier_id' => ['required', 'exists:training_tiers,id'],
            'district_id' => ['nullable', 'exists:districts,id'],
            'block_id' => ['nullable', 'exists:blocks,id'],
            'gp_cluster_id' => ['nullable', 'integer', 'exists:gp_clusters,id'],
            'venue_id' => ['nullable', 'exists:venues,id'],
            'primary_trainer_id' => ['required', 'exists:users,id'],
            'co_trainer_id' => ['nullable', 'different:primary_trainer_id', 'exists:users,id'],
            'modules' => ['required', 'array', 'min:1'],
            'modules.*' => ['exists:training_modules,id'],
            'scheduled_date' => ['required', 'date'],
            'start_time' => ['required'],
            'end_time' => ['required', 'after:start_time'],
            'actual_start_time' => ['nullable'],
            'actual_end_time' => ['nullable'],
            'status' => ['required', 'string'],
            'planned_participants' => ['required', 'integer', 'min:1', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        [$tier, $blockId, $gpClusterId, $assignedGpIds] = $this->resolveTierHierarchy($validated, $user, $batch);
        $this->validateAssignedTrainers($validated, $user);

        $old = $batch->toArray();

        DB::transaction(function () use ($batch, $validated, $blockId, $gpClusterId, $assignedGpIds) {
            $batch->update([
                'training_tier_id' => $validated['training_tier_id'],
                'district_id' => $validated['district_id'] ?? null,
                'block_id' => $blockId,
                'gp_cluster_id' => $gpClusterId,
                'venue_id' => $validated['venue_id'] ?? null,
                'scheduled_date' => $validated['scheduled_date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'actual_start_time' => $validated['actual_start_time'] ?? null,
                'actual_end_time' => $validated['actual_end_time'] ?? null,
                'status' => $validated['status'],
                'planned_participants' => $validated['planned_participants'],
                'remarks' => $validated['remarks'] ?? null,
            ]);

            // Sync trainers with roles
            $trainerSync = [
                $validated['primary_trainer_id'] => ['role' => 'primary'],
            ];
            if (!empty($validated['co_trainer_id'])) {
                $trainerSync[$validated['co_trainer_id']] = ['role' => 'co-trainer'];
            }
            $batch->trainers()->sync($trainerSync);

            // Sync curriculum modules
            $batch->modules()->sync($validated['modules']);

            // Sync cluster GPs exclusively from the selected cluster (or detach on non-GP tier)
            if (!empty($assignedGpIds)) {
                $batch->clusterGps()->sync($assignedGpIds);
            } else {
                $batch->clusterGps()->detach();
            }
        });

        AuditLog::record('batch_updated', $batch, $old, $batch->fresh()->toArray());

        return redirect()->route('batches.show', $batch)->with('status', 'Batch details updated successfully.');
    }

    /**
     * Build shared tier, district, block, and created-GP-cluster view data for batch create/edit forms.
     */
    protected function buildFormHierarchyData(User $user, ?TrainingBatch $batch = null): array
    {
        $tiers = TrainingTier::where('is_active', true)->get();
        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);

        $districtsQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtsQuery->whereIn('id', $scopedDistrictIds);
        }
        $districts = $districtsQuery->get();

        $gpTier = $tiers->firstWhere('code', 'gram_panchayat');
        $selectedTierId = old('training_tier_id', $batch?->training_tier_id);
        $isGpTier = $gpTier && (string) $selectedTierId === (string) $gpTier->id;

        $defaultDistrictId = $districts->count() === 1 ? $districts->first()->id : null;
        $selectedDistrictId = old('district_id', $batch?->district_id ?? $defaultDistrictId);

        $clustersExistQuery = GpCluster::where('status', GpCluster::STATUS_ACTIVE);
        if ($scopedDistrictIds !== null) {
            $clustersExistQuery->whereIn('district_id', $scopedDistrictIds);
        }
        $hasAnyCreatedClusters = $clustersExistQuery->exists();

        $selectedGpClusterId = old('gp_cluster_id', $batch?->gp_cluster_id);
        $includeClusterId = $batch?->gp_cluster_id;

        $initialGpClusters = $selectedDistrictId
            ? $this->clusterService->getClustersForDistrictSelection((int) $selectedDistrictId, $includeClusterId)
            : [];

        $blocks = $selectedDistrictId
            ? Block::where('district_id', $selectedDistrictId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        return compact(
            'tiers',
            'districts',
            'blocks',
            'isGpTier',
            'selectedDistrictId',
            'selectedGpClusterId',
            'initialGpClusters',
            'hasAnyCreatedClusters',
            'includeClusterId'
        );
    }

    /**
     * Validate and resolve administrative hierarchy inputs based on selected training tier.
     *
     * @return array{0: TrainingTier, 1: ?int, 2: ?int, 3: array<int, int>}
     */
    protected function resolveTierHierarchy(array $validated, User $user, ?TrainingBatch $existingBatch = null): array
    {
        $tier = TrainingTier::findOrFail($validated['training_tier_id']);

        if ($user->hasRole('district-coordinator')) {
            if (empty($validated['district_id']) || !$user->isAssignedToDistrict((int) $validated['district_id'])) {
                throw ValidationException::withMessages([
                    'district_id' => 'You are only authorized to schedule batches within your assigned district.',
                ]);
            }
        }

        if ($tier->code === 'gram_panchayat') {
            if (empty($validated['district_id'])) {
                throw ValidationException::withMessages([
                    'district_id' => 'District is required for Gram Panchayat Cluster tier batches.',
                ]);
            }

            if (empty($validated['gp_cluster_id'])) {
                $districtHasClusters = GpCluster::where('district_id', (int) $validated['district_id'])
                    ->where('status', GpCluster::STATUS_ACTIVE)
                    ->exists();

                $message = $districtHasClusters
                    ? 'Please select a created GP Cluster for this Gram Panchayat tier batch.'
                    : 'No GP cluster has been created in the selected district yet. Please create a GP Cluster first.';

                throw ValidationException::withMessages(['gp_cluster_id' => $message]);
            }

            $cluster = GpCluster::with('activeMembers')->find((int) $validated['gp_cluster_id']);
            $isKeepingExistingCluster = $existingBatch && (int) $existingBatch->gp_cluster_id === (int) $cluster?->id;

            if (!$cluster || (int) $cluster->district_id !== (int) $validated['district_id'] || ($cluster->status !== GpCluster::STATUS_ACTIVE && !$isKeepingExistingCluster)) {
                throw ValidationException::withMessages([
                    'gp_cluster_id' => 'Selected GP Cluster must be an active created cluster belonging to the chosen District.',
                ]);
            }

            $assignedGpIds = $cluster->activeMembers->pluck('gram_panchayat_id')->toArray();
            if (empty($assignedGpIds) && $isKeepingExistingCluster) {
                $assignedGpIds = $existingBatch->clusterGps()->pluck('gram_panchayats.id')->toArray();
            }

            if (empty($assignedGpIds)) {
                throw ValidationException::withMessages([
                    'gp_cluster_id' => 'Selected GP Cluster does not have any active Gram Panchayats assigned.',
                ]);
            }

            // Block option is intentionally removed for GP tier batches
            return [$tier, null, $cluster->id, $assignedGpIds];
        }

        // Standard hierarchy check for Block/District/Directorate tiers
        if (!empty($validated['block_id']) && !empty($validated['district_id'])) {
            $blockBelongs = Block::where('id', $validated['block_id'])
                ->where('district_id', $validated['district_id'])
                ->exists();
            if (!$blockBelongs) {
                throw ValidationException::withMessages([
                    'block_id' => 'The selected Block does not belong to the chosen District.',
                ]);
            }
        }

        return [$tier, $validated['block_id'] ?? null, null, []];
    }

    /**
     * Submit batch evidence pack for review.
     */
    public function submitForReview(TrainingBatch $batch): RedirectResponse
    {
        $this->authorize('submit', $batch);

        $evidence = $batch->evidence_status;
        if (!$evidence['is_complete']) {
            return back()->withErrors(['evidence' => 'All six mandatory evidence items must be uploaded before submitting for verification.']);
        }

        $oldStatus = $batch->status;
        $batch->update([
            'status' => TrainingBatch::STATUS_SUBMITTED,
            'submitted_at' => Carbon::now(),
        ]);

        AuditLog::record('batch_submitted_for_review', $batch, ['status' => $oldStatus], ['status' => TrainingBatch::STATUS_SUBMITTED]);

        return back()->with('status', 'Batch evidence pack submitted successfully! It is now pending review.');
    }

    /**
     * API: Return active field trainers scoped by district and the authenticated user's jurisdiction.
     */
    public function getTrainersByDistrict(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $districtId = $request->filled('district_id') ? (int) $request->query('district_id') : null;
        $batchId = $request->filled('batch_id') ? (int) $request->query('batch_id') : null;
        $batch = null;

        if ($batchId !== null) {
            $batch = TrainingBatch::with('trainers')->findOrFail($batchId);
            $this->authorize('update', $batch);
        } else {
            $this->authorize('create', TrainingBatch::class);
        }

        $trainers = $this->resolveFormTrainers($user, $districtId, $batch);

        return response()->json(
            $trainers->map(fn (User $trainer) => [
                'id' => $trainer->id,
                'name' => $trainer->name,
                'email' => $trainer->email,
            ])->values()
        );
    }

    /**
     * Resolve field trainers visible in batch create/edit Trainer Deployment dropdowns.
     */
    protected function resolveFormTrainers(User $user, ?int $selectedDistrictId = null, ?TrainingBatch $batch = null): Collection
    {
        $scopedDistrictIds = $user->accessibleDistrictIds();
        $batchTrainerIds = $batch ? $batch->trainers->pluck('id')->all() : [];

        $query = User::role('field-trainer')->orderBy('name');

        if ($scopedDistrictIds !== null) {
            // District-scoped users always stay strictly within their assigned district(s)
            if ($selectedDistrictId !== null) {
                $filterIds = in_array($selectedDistrictId, $scopedDistrictIds, true)
                    ? [$selectedDistrictId]
                    : [-1];
            } else {
                $filterIds = !empty($scopedDistrictIds) ? $scopedDistrictIds : [-1];
            }

            $query->inDistricts($filterIds);

            if (!empty($batchTrainerIds)) {
                $query->where(function ($q) use ($batchTrainerIds) {
                    $q->where('is_active', true)->orWhereIn('id', $batchTrainerIds);
                });
            } else {
                $query->where('is_active', true);
            }

            return $query->get(['id', 'name', 'email']);
        }

        // Statewide roles: narrow by selected district when chosen; preserve existing assigned trainers on same-district edit
        if ($selectedDistrictId !== null) {
            $query->where(function ($q) use ($selectedDistrictId, $batch, $batchTrainerIds) {
                $q->where(function ($activeInDistrict) use ($selectedDistrictId) {
                    $activeInDistrict->where('is_active', true)
                        ->inDistricts([$selectedDistrictId]);
                });

                if ($batch && (int) $batch->district_id === $selectedDistrictId && !empty($batchTrainerIds)) {
                    $q->orWhereIn('id', $batchTrainerIds);
                }
            });
        } else {
            $query->where(function ($q) use ($batchTrainerIds) {
                $q->where('is_active', true);
                if (!empty($batchTrainerIds)) {
                    $q->orWhereIn('id', $batchTrainerIds);
                }
            });
        }

        return $query->get(['id', 'name', 'email']);
    }

    /**
     * Ensure district-scoped users only deploy trainers from their authorized district(s).
     */
    protected function validateAssignedTrainers(array $validated, User $user): void
    {
        $scopedDistrictIds = $user->accessibleDistrictIds();
        if ($scopedDistrictIds === null) {
            return;
        }

        $allowedDistrictIds = !empty($validated['district_id'])
            ? array_values(array_intersect($scopedDistrictIds, [(int) $validated['district_id']]))
            : $scopedDistrictIds;

        if (empty($allowedDistrictIds)) {
            $allowedDistrictIds = [-1];
        }

        foreach (['primary_trainer_id' => 'Primary Master Trainer', 'co_trainer_id' => 'Co-Trainer'] as $field => $label) {
            if (empty($validated[$field])) {
                continue;
            }

            $validTrainer = User::role('field-trainer')
                ->where('id', $validated[$field])
                ->inDistricts($allowedDistrictIds)
                ->exists();

            if (!$validTrainer) {
                throw ValidationException::withMessages([
                    $field => "{$label} must belong to your assigned district.",
                ]);
            }
        }
    }
}
