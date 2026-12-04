<?php

namespace App\Http\Controllers;

use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterMember;
use App\Models\GramPanchayat;
use App\Services\GpClusterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class GpClusterAssignmentController extends Controller
{
    public function __construct(protected GpClusterService $clusterService) {}

    /**
     * Dedicated GP Assignment Management page (District/Block counts, unassigned/assigned GPs, assign/replace tools).
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);

        $districtQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtQuery->whereIn('id', $scopedDistrictIds);
        }
        $districts = $districtQuery->get();

        $filterDistrictId = $request->filled('district_id')
            ? (int) $request->input('district_id')
            : ($districts->count() === 1 ? $districts->first()->id : null);

        if ($scopedDistrictIds !== null && $filterDistrictId !== null && !in_array($filterDistrictId, $scopedDistrictIds, true)) {
            $filterDistrictId = -1;
        }

        $filterBlockId = $request->filled('block_id') ? (int) $request->input('block_id') : null;
        $assignmentStatus = $request->input('assignment_status'); // assigned, unassigned, or null
        $search = trim((string) $request->input('search', ''));

        $blocks = $filterDistrictId && $filterDistrictId > 0
            ? Block::where('district_id', $filterDistrictId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $activeDistrictScope = $filterDistrictId && $filterDistrictId > 0
            ? [$filterDistrictId]
            : ($scopedDistrictIds ?? $districts->pluck('id')->toArray());

        // Top KPI counts for the selected district/block scope
        $baseMetricGpQuery = GramPanchayat::whereIn('district_id', $activeDistrictScope)->where('is_active', true);
        if ($filterBlockId) {
            $baseMetricGpQuery->where('block_id', $filterBlockId);
        }

        $totalGps = (clone $baseMetricGpQuery)->count();
        $assignedGps = (clone $baseMetricGpQuery)->whereHas('activeClusterAssignment')->count();
        $unassignedGps = max(0, $totalGps - $assignedGps);

        $gpsIn4Gp = GpClusterMember::whereNotNull('active_gram_panchayat_id')
            ->whereHas('gramPanchayat', function ($q) use ($activeDistrictScope, $filterBlockId) {
                $q->whereIn('district_id', $activeDistrictScope)->where('is_active', true);
                if ($filterBlockId) {
                    $q->where('block_id', $filterBlockId);
                }
            })
            ->whereHas('cluster', fn($c) => $c->where('cluster_type', GpCluster::TYPE_4GP)->where('status', GpCluster::STATUS_ACTIVE))
            ->count();

        $gpsIn5Gp = GpClusterMember::whereNotNull('active_gram_panchayat_id')
            ->whereHas('gramPanchayat', function ($q) use ($activeDistrictScope, $filterBlockId) {
                $q->whereIn('district_id', $activeDistrictScope)->where('is_active', true);
                if ($filterBlockId) {
                    $q->where('block_id', $filterBlockId);
                }
            })
            ->whereHas('cluster', fn($c) => $c->where('cluster_type', GpCluster::TYPE_5GP)->where('status', GpCluster::STATUS_ACTIVE))
            ->count();

        // Main GP list query
        $gpQuery = GramPanchayat::with([
            'district',
            'block',
            'activeClusterAssignment.cluster',
            'clusterAssignments.cluster',
        ])->whereIn('gram_panchayats.district_id', $activeDistrictScope)
          ->where('gram_panchayats.is_active', true);

        if ($filterBlockId) {
            $gpQuery->where('gram_panchayats.block_id', $filterBlockId);
        }
        if ($assignmentStatus === 'assigned') {
            $gpQuery->whereHas('activeClusterAssignment');
        } elseif ($assignmentStatus === 'unassigned') {
            $gpQuery->whereDoesntHave('activeClusterAssignment');
        }
        if ($search !== '') {
            $gpQuery->where(function ($q) use ($search) {
                $q->where('gram_panchayats.name', 'like', "%{$search}%")
                  ->orWhere('gram_panchayats.code', 'like', "%{$search}%")
                  ->orWhereHas('block', fn($b) => $b->where('name', 'like', "%{$search}%"));
            });
        }

        $gramPanchayats = $gpQuery
            ->join('blocks', 'gram_panchayats.block_id', '=', 'blocks.id')
            ->orderBy('gram_panchayats.district_id')
            ->orderBy('blocks.name')
            ->orderBy('gram_panchayats.name')
            ->select('gram_panchayats.*')
            ->paginate(20)
            ->withQueryString();

        // Active clusters in the scoped districts for direct Assign / Replace modals
        $canManageAny = $user->can('create', GpCluster::class);
        $targetClusters = $canManageAny
            ? GpCluster::forUserScope($user)
                ->whereIn('district_id', $activeDistrictScope)
                ->where('status', GpCluster::STATUS_ACTIVE)
                ->with(['activeMembers.gramPanchayat'])
                ->orderBy('cluster_code')
                ->get()
                ->map(fn(GpCluster $c) => [
                    'id' => $c->id,
                    'district_id' => $c->district_id,
                    'cluster_code' => $c->cluster_code,
                    'cluster_name' => $c->cluster_name,
                    'cluster_type' => $c->cluster_type,
                    'required_gp_count' => $c->required_gp_count,
                    'active_count' => $c->activeMembers->count(),
                    'has_open_slot' => $c->activeMembers->count() < $c->required_gp_count,
                    'members' => $c->activeMembers->map(fn($m) => [
                        'gp_id' => $m->gram_panchayat_id,
                        'gp_name' => $m->gramPanchayat?->name ?? 'GP',
                        'participants' => $m->participant_allocation,
                    ])->values(),
                ])->values()
            : collect();

        $metrics = [
            'total_gps' => $totalGps,
            'assigned_gps' => $assignedGps,
            'unassigned_gps' => $unassignedGps,
            'gps_in_4gp' => $gpsIn4Gp,
            'gps_in_5gp' => $gpsIn5Gp,
        ];

        return view('gp-clusters.assignments', compact(
            'gramPanchayats',
            'districts',
            'blocks',
            'metrics',
            'filterDistrictId',
            'filterBlockId',
            'assignmentStatus',
            'search',
            'targetClusters',
            'canManageAny'
        ));
    }

    /**
     * Assign an unassigned GP directly to an open-slot cluster OR replace an existing GP inside a full cluster.
     */
    public function assignGp(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gram_panchayat_id' => ['required', 'integer', 'exists:gram_panchayats,id'],
            'gp_cluster_id' => ['required', 'integer', 'exists:gp_clusters,id'],
            'action_mode' => ['required', 'in:fill_slot,replace'],
            'replace_gp_id' => ['required_if:action_mode,replace', 'nullable', 'integer', 'exists:gram_panchayats,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $cluster = GpCluster::findOrFail((int) $validated['gp_cluster_id']);
        $this->authorize('update', $cluster);

        $user = Auth::user();
        $gpId = (int) $validated['gram_panchayat_id'];

        if ($validated['action_mode'] === 'replace') {
            $this->clusterService->replaceGp(
                $cluster,
                (int) $validated['replace_gp_id'],
                $gpId,
                $user,
                $validated['reason'] ?? 'Replaced via GP Assignment Management'
            );

            return back()->with('status', "Gram Panchayat replaced cleanly inside cluster {$cluster->cluster_code}.");
        }

        $this->clusterService->assignGpToOpenSlot(
            $cluster,
            $gpId,
            $user,
            null,
            $validated['reason'] ?? 'Assigned via GP Assignment Management'
        );

        return back()->with('status', "Gram Panchayat assigned cleanly to cluster {$cluster->cluster_code}.");
    }
}
