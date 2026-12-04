<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGpClusterRequest;
use App\Http\Requests\UpdateGpClusterRequest;
use App\Models\AuditLog;
use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Models\User;
use App\Services\GpClusterAutoGeneratorService;
use App\Services\GpClusterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class GpClusterController extends Controller
{
    public function __construct(
        protected GpClusterService $clusterService,
        protected GpClusterAutoGeneratorService $autoGenerator
    ) {}

    /**
     * Cluster List page (searchable, filterable, paginated).
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);

        $query = GpCluster::forUserScope($user)
            ->with(['district', 'primaryBlock', 'coordinator', 'activeMembers.gramPanchayat.block'])
            ->withCount('activeMembers');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('cluster_code', 'like', "%{$search}%")
                  ->orWhere('cluster_name', 'like', "%{$search}%")
                  ->orWhereHas('activeMembers.gramPanchayat', fn($gp) => $gp->where('name', 'like', "%{$search}%"));
            });
        }

        $filterDistrictId = $request->filled('district_id') ? (int) $request->input('district_id') : null;
        if ($scopedDistrictIds !== null && $filterDistrictId !== null && !in_array($filterDistrictId, $scopedDistrictIds, true)) {
            $filterDistrictId = -1;
        }
        if ($filterDistrictId !== null) {
            $query->where('district_id', $filterDistrictId);
        }

        if ($request->filled('block_id')) {
            $blockId = (int) $request->input('block_id');
            $query->where(function ($q) use ($blockId) {
                $q->where('primary_block_id', $blockId)
                  ->orWhereHas('activeMembers.gramPanchayat', fn($gp) => $gp->where('block_id', $blockId));
            });
        }

        if (in_array($request->input('cluster_type'), [GpCluster::TYPE_4GP, GpCluster::TYPE_5GP], true)) {
            $query->where('cluster_type', $request->input('cluster_type'));
        }

        if (in_array($request->input('status'), [GpCluster::STATUS_ACTIVE, GpCluster::STATUS_INACTIVE], true)) {
            $query->where('status', $request->input('status'));
        }

        $clusters = $query->orderByDesc('id')->paginate(15)->withQueryString();

        $districts = $this->getAuthorizedDistricts($scopedDistrictIds);
        $blocks = $filterDistrictId && $filterDistrictId > 0
            ? Block::where('district_id', $filterDistrictId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        return view('gp-clusters.index', compact('clusters', 'districts', 'blocks'));
    }

    /**
     * Show manual Cluster Creation interface (Step 1 District -> Step 2 Type -> Step 3 Details -> Step 4 Assign GPs).
     */
    public function create(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('create', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $districts = $this->getAuthorizedDistricts($scopedDistrictIds);

        $defaultDistrictId = $request->integer('district_id')
            ?: ($districts->count() === 1 ? $districts->first()->id : null);

        $coordinators = User::where('is_active', true)
            ->whereHas('roles', fn($q) => $q->whereIn('name', ['super-admin', 'pmu', 'district-coordinator', 'field-trainer']))
            ->orderBy('name')
            ->get(['id', 'name', 'designation']);

        return view('gp-clusters.create', compact('districts', 'defaultDistrictId', 'coordinators'));
    }

    /**
     * AJAX Endpoint: Fetch district active GPs, assignment statuses, cluster target headroom, and next cluster code.
     */
    public function getDistrictGps(Request $request, District $district): JsonResponse
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        if ($scopedDistrictIds !== null && !in_array($district->id, $scopedDistrictIds, true)) {
            abort(403, 'Unauthorized district access.');
        }

        $gps = GramPanchayat::forDistrict($district->id)
            ->where('gram_panchayats.is_active', true)
            ->with(['block', 'activeClusterAssignment.cluster'])
            ->join('blocks', 'gram_panchayats.block_id', '=', 'blocks.id')
            ->orderBy('blocks.name')
            ->orderBy('gram_panchayats.name')
            ->select('gram_panchayats.*')
            ->get()
            ->map(function (GramPanchayat $gp) use ($district) {
                $active = $gp->activeClusterAssignment;
                return [
                    'id' => $gp->id,
                    'name' => $gp->name,
                    'code' => $gp->display_code,
                    'block_id' => $gp->block_id,
                    'block_name' => $gp->block?->name ?? 'Unknown Block',
                    'district_name' => $district->name,
                    'is_assigned' => $active !== null,
                    'assigned_cluster_code' => $active?->cluster?->cluster_code,
                ];
            })->values();

        $blocks = Block::where('district_id', $district->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $target = GpClusterTarget::where('district_id', $district->id)->first();
        $activeClusters = GpCluster::where('district_id', $district->id)
            ->where('status', GpCluster::STATUS_ACTIVE)
            ->get(['id', 'cluster_type']);

        $active4 = $activeClusters->where('cluster_type', GpCluster::TYPE_4GP)->count();
        $active5 = $activeClusters->where('cluster_type', GpCluster::TYPE_5GP)->count();

        return response()->json([
            'district' => [
                'id' => $district->id,
                'name' => $district->name,
                'code' => $district->code,
            ],
            'suggested_codes' => [
                GpCluster::TYPE_4GP => $this->clusterService->generateClusterCode($district, GpCluster::TYPE_4GP),
                GpCluster::TYPE_5GP => $this->clusterService->generateClusterCode($district, GpCluster::TYPE_5GP),
            ],
            'stats' => [
                'total_gps' => $gps->count(),
                'assigned_gps' => $gps->where('is_assigned', true)->count(),
                'unassigned_gps' => $gps->where('is_assigned', false)->count(),
                'target_4gp' => $target?->target_4gp_clusters,
                'target_5gp' => $target?->target_5gp_clusters,
                'target_total' => $target?->total_target_clusters,
                'active_4gp' => $active4,
                'active_5gp' => $active5,
                'active_total' => $activeClusters->count(),
            ],
            'blocks' => $blocks,
            'gps' => $gps,
        ]);
    }

    /**
     * Store a newly created GP cluster.
     */
    public function store(StoreGpClusterRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = Auth::user();

        $gpIds = array_map('intval', $validated['gram_panchayat_ids']);
        $allocationsMap = null;
        if (!empty($validated['allocations']) && is_array($validated['allocations'])) {
            $allocationsMap = [];
            foreach ($gpIds as $gpId) {
                $allocationsMap[$gpId] = (int) ($validated['allocations'][$gpId] ?? ($validated['cluster_type'] === GpCluster::TYPE_4GP ? 4 : 3));
            }
        }

        $cluster = $this->clusterService->createCluster($validated, $gpIds, $user, $allocationsMap);

        return redirect()->route('gp-clusters.show', $cluster)
            ->with('status', "GP Cluster '{$cluster->cluster_code}' ({$cluster->cluster_name}) created successfully with {$cluster->required_gp_count} Gram Panchayats.");
    }

    /**
     * Show Cluster Details page (info, assigned GPs, participant allocation editor, remove/replace GP, audit trail).
     */
    public function show(GpCluster $gpCluster): View
    {
        $user = Auth::user();
        $this->authorize('view', $gpCluster);

        $gpCluster->load([
            'district',
            'primaryBlock',
            'coordinator',
            'creator',
            'updater',
            'activeMembers.gramPanchayat.block',
            'activeMembers.assignedBy',
            'members' => fn($q) => $q->with(['gramPanchayat.block', 'assignedBy', 'unassignedBy'])->latest('id'),
        ]);

        $canManage = $user->can('update', $gpCluster);
        $hasDependentBatches = $gpCluster->hasDependentTrainingRecords();

        $unassignedDistrictGps = $canManage
            ? GramPanchayat::forDistrict($gpCluster->district_id)
                ->where('gram_panchayats.is_active', true)
                ->whereDoesntHave('activeClusterAssignment')
                ->with('block')
                ->join('blocks', 'gram_panchayats.block_id', '=', 'blocks.id')
                ->orderBy('blocks.name')
                ->orderBy('gram_panchayats.name')
                ->select('gram_panchayats.*')
                ->get()
            : collect();

        $auditLogs = AuditLog::with('user')
            ->where('auditable_type', GpCluster::class)
            ->where('auditable_id', $gpCluster->id)
            ->latest('id')
            ->limit(25)
            ->get();

        return view('gp-clusters.show', compact(
            'gpCluster',
            'canManage',
            'hasDependentBatches',
            'unassignedDistrictGps',
            'auditLogs'
        ));
    }

    /**
     * Show Edit Cluster details form.
     */
    public function edit(GpCluster $gpCluster): View
    {
        $this->authorize('update', $gpCluster);
        $gpCluster->load(['district', 'primaryBlock', 'coordinator', 'activeMembers.gramPanchayat']);

        $coordinators = User::where('is_active', true)
            ->whereHas('roles', fn($q) => $q->whereIn('name', ['super-admin', 'pmu', 'district-coordinator', 'field-trainer']))
            ->orderBy('name')
            ->get(['id', 'name', 'designation']);

        return view('gp-clusters.edit', compact('gpCluster', 'coordinators'));
    }

    /**
     * Update cluster metadata and status.
     */
    public function update(UpdateGpClusterRequest $request, GpCluster $gpCluster): RedirectResponse
    {
        $updated = $this->clusterService->updateCluster($gpCluster, $request->validated(), Auth::user());

        return redirect()->route('gp-clusters.show', $updated)
            ->with('status', "GP Cluster '{$updated->cluster_code}' updated successfully.");
    }

    /**
     * Update per-GP participant allocations inside a cluster (total must equal 16).
     */
    public function updateAllocations(Request $request, GpCluster $gpCluster): RedirectResponse
    {
        $this->authorize('update', $gpCluster);

        $validated = $request->validate([
            'allocations' => ['required', 'array'],
            'allocations.*' => ['required', 'integer', 'min:1', 'max:16'],
        ]);

        $this->clusterService->updateParticipantAllocations($gpCluster, $validated['allocations'], Auth::user());

        return back()->with('status', 'Participant allocation updated successfully (Total: 16 participants).');
    }

    /**
     * Assign an unassigned GP into an open slot on this cluster.
     */
    public function assignOpenSlot(Request $request, GpCluster $gpCluster): RedirectResponse
    {
        $this->authorize('update', $gpCluster);

        $validated = $request->validate([
            'gram_panchayat_id' => ['required', 'integer', 'exists:gram_panchayats,id'],
            'participant_allocation' => ['nullable', 'integer', 'min:1', 'max:16'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->clusterService->assignGpToOpenSlot(
            $gpCluster,
            (int) $validated['gram_panchayat_id'],
            Auth::user(),
            isset($validated['participant_allocation']) ? (int) $validated['participant_allocation'] : null,
            $validated['notes'] ?? null
        );

        return back()->with('status', 'Gram Panchayat assigned to open slot successfully.');
    }

    /**
     * Remove an active GP from a cluster (preserves history, keeps master GP intact).
     */
    public function removeGp(Request $request, GpCluster $gpCluster, GramPanchayat $gramPanchayat): RedirectResponse
    {
        $this->authorize('update', $gpCluster);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->clusterService->removeGp($gpCluster, $gramPanchayat->id, Auth::user(), $validated['reason'] ?? null);

        return back()->with('status', "Removed '{$gramPanchayat->name}' from cluster {$gpCluster->cluster_code}. Assign a replacement GP to restore full capacity.");
    }

    /**
     * Replace an existing active GP in a cluster with another unassigned active GP from the same district.
     */
    public function replaceGp(Request $request, GpCluster $gpCluster): RedirectResponse
    {
        $this->authorize('update', $gpCluster);

        $validated = $request->validate([
            'old_gram_panchayat_id' => ['required', 'integer', 'exists:gram_panchayats,id'],
            'new_gram_panchayat_id' => ['required', 'integer', 'exists:gram_panchayats,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->clusterService->replaceGp(
            $gpCluster,
            (int) $validated['old_gram_panchayat_id'],
            (int) $validated['new_gram_panchayat_id'],
            Auth::user(),
            $validated['reason'] ?? null
        );

        return back()->with('status', 'Gram Panchayat replaced successfully with full audit trail.');
    }

    /**
     * Activate or deactivate a cluster.
     */
    public function toggleStatus(GpCluster $gpCluster): RedirectResponse
    {
        $this->authorize('update', $gpCluster);
        $updated = $this->clusterService->toggleStatus($gpCluster, Auth::user());

        $verb = $updated->status === GpCluster::STATUS_ACTIVE ? 'activated' : 'deactivated';

        return back()->with('status', "Cluster '{$updated->cluster_code}' has been {$verb}.");
    }

    /**
     * Safely delete a cluster if no dependent training batches exist.
     */
    public function destroy(GpCluster $gpCluster): RedirectResponse
    {
        $this->authorize('delete', $gpCluster);
        $code = $gpCluster->cluster_code;

        $this->clusterService->deleteCluster($gpCluster, Auth::user());

        return redirect()->route('gp-clusters.index')
            ->with('status', "GP Cluster '{$code}' was deleted and its Gram Panchayats were returned to unassigned pool.");
    }

    /**
     * Show Automatic Cluster Generation configuration form.
     */
    public function autoGenerateForm(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('create', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $districts = $this->getAuthorizedDistricts($scopedDistrictIds);

        $districtStats = [];
        foreach ($districts as $d) {
            $target = GpClusterTarget::where('district_id', $d->id)->first();
            $active4 = GpCluster::where('district_id', $d->id)->where('status', GpCluster::STATUS_ACTIVE)->where('cluster_type', GpCluster::TYPE_4GP)->count();
            $active5 = GpCluster::where('district_id', $d->id)->where('status', GpCluster::STATUS_ACTIVE)->where('cluster_type', GpCluster::TYPE_5GP)->count();
            $unassignedCount = GramPanchayat::forDistrict($d->id)->where('is_active', true)->whereDoesntHave('activeClusterAssignment')->count();

            $districtStats[$d->id] = [
                'name' => $d->name,
                'target_4gp' => (int) ($target?->target_4gp_clusters ?? 0),
                'target_5gp' => (int) ($target?->target_5gp_clusters ?? 0),
                'remaining_4gp' => max(0, (int) ($target?->target_4gp_clusters ?? 0) - $active4),
                'remaining_5gp' => max(0, (int) ($target?->target_5gp_clusters ?? 0) - $active5),
                'unassigned_gps' => $unassignedCount,
            ];
        }

        $selectedDistrictId = $request->integer('district_id')
            ?: ($districts->count() === 1 ? $districts->first()->id : ($districts->first()?->id));

        return view('gp-clusters.auto-generate', compact('districts', 'districtStats', 'selectedDistrictId'));
    }

    /**
     * Generate an editable preview of proposed clusters without persisting to database.
     */
    public function autoGeneratePreview(Request $request): View
    {
        $user = Auth::user();

        $validated = $request->validate([
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'count_4gp' => ['required', 'integer', 'min:0', 'max:500'],
            'count_5gp' => ['required', 'integer', 'min:0', 'max:200'],
            'grouping_strategy' => ['required', Rule::in([GpCluster::MODE_AUTO_BLOCK_GROUPED, GpCluster::MODE_AUTO_SEQUENTIAL])],
            'alloc_5gp' => ['nullable', 'array', 'size:5'],
            'alloc_5gp.*' => ['integer', 'min:1', 'max:16'],
        ]);

        $district = District::findOrFail((int) $validated['district_id']);
        $this->authorize('manageInDistrict', [GpCluster::class, $district->id]);

        $preview = $this->autoGenerator->generatePreview(
            $district,
            (int) $validated['count_4gp'],
            (int) $validated['count_5gp'],
            $validated['grouping_strategy'],
            $user,
            !empty($validated['alloc_5gp']) ? array_map('intval', $validated['alloc_5gp']) : null
        );

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $districts = $this->getAuthorizedDistricts($scopedDistrictIds);

        return view('gp-clusters.auto-generate-preview', compact('preview', 'districts'));
    }

    /**
     * Confirm and transactionally save reviewed/edited proposed clusters.
     */
    public function autoGenerateConfirm(Request $request): RedirectResponse
    {
        $user = Auth::user();

        $validated = $request->validate([
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'grouping_strategy' => ['required', Rule::in([GpCluster::MODE_AUTO_BLOCK_GROUPED, GpCluster::MODE_AUTO_SEQUENTIAL])],
            'clusters' => ['required', 'array', 'min:1'],
            'clusters.*.cluster_code' => ['required', 'string', 'max:50'],
            'clusters.*.cluster_name' => ['required', 'string', 'max:255'],
            'clusters.*.cluster_type' => ['required', Rule::in([GpCluster::TYPE_4GP, GpCluster::TYPE_5GP])],
            'clusters.*.gps' => ['required', 'array', 'min:4', 'max:5'],
            'clusters.*.gps.*.gram_panchayat_id' => ['required', 'integer', 'exists:gram_panchayats,id'],
            'clusters.*.gps.*.participant_allocation' => ['required', 'integer', 'min:1', 'max:16'],
        ]);

        $districtId = (int) $validated['district_id'];
        $this->authorize('manageInDistrict', [GpCluster::class, $districtId]);

        $created = $this->autoGenerator->confirmAndSave(
            $districtId,
            $validated['clusters'],
            $validated['grouping_strategy'],
            $user
        );

        return redirect()->route('gp-clusters.index', ['district_id' => $districtId])
            ->with('status', "Successfully confirmed and saved {$created->count()} GP cluster(s) transactionally.");
    }

    protected function getAuthorizedDistricts(?array $scopedDistrictIds)
    {
        $q = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $q->whereIn('id', $scopedDistrictIds);
        }
        return $q->get();
    }
}
