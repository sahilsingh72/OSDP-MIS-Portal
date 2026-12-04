<?php

namespace App\Http\Controllers;

use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterMember;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Services\GpClusterReportService;
use App\Services\GpClusterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class GpClusterDashboardController extends Controller
{
    public function __construct(
        protected GpClusterService $clusterService,
        protected GpClusterReportService $reportService
    ) {}

    /**
     * Display the GP Cluster Dashboard with live KPI cards, charts, and district progress summary.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);

        // Build district options respecting user scope
        $districtQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtQuery->whereIn('id', $scopedDistrictIds);
        }
        $districts = $districtQuery->get();

        // Filters
        $filterDistrictId = $request->filled('district_id') ? (int) $request->input('district_id') : null;
        if ($scopedDistrictIds !== null && $filterDistrictId !== null && !in_array($filterDistrictId, $scopedDistrictIds, true)) {
            $filterDistrictId = null;
        }
        $filterBlockId = $request->filled('block_id') ? (int) $request->input('block_id') : null;
        $filterType = in_array($request->input('cluster_type'), [GpCluster::TYPE_4GP, GpCluster::TYPE_5GP], true)
            ? $request->input('cluster_type')
            : null;
        $filterStatus = in_array($request->input('status'), [GpCluster::STATUS_ACTIVE, GpCluster::STATUS_INACTIVE], true)
            ? $request->input('status')
            : null;

        $blocks = $filterDistrictId
            ? Block::where('district_id', $filterDistrictId)->where('is_active', true)->orderBy('name')->get()
            : ($scopedDistrictIds !== null
                ? Block::whereIn('district_id', $scopedDistrictIds)->where('is_active', true)->orderBy('name')->get()
                : collect());

        $activeDistrictIds = $filterDistrictId
            ? [$filterDistrictId]
            : ($scopedDistrictIds ?? $districts->pluck('id')->toArray());

        // Dynamic KPI card metrics calculated from database
        $totalDistricts = count($activeDistrictIds);

        $blockCountQuery = Block::whereIn('district_id', $activeDistrictIds)->where('is_active', true);
        if ($filterBlockId) {
            $blockCountQuery->where('id', $filterBlockId);
        }
        $totalBlocks = $blockCountQuery->count();

        $gpCountQuery = GramPanchayat::whereIn('district_id', $activeDistrictIds)->where('is_active', true);
        if ($filterBlockId) {
            $gpCountQuery->where('block_id', $filterBlockId);
        }
        $totalGps = $gpCountQuery->count();

        // Target clusters
        $targetQuery = GpClusterTarget::whereIn('district_id', $activeDistrictIds);
        $target4Gp = (int) (clone $targetQuery)->sum('target_4gp_clusters');
        $target5Gp = (int) (clone $targetQuery)->sum('target_5gp_clusters');
        $totalRequiredClusters = (int) (clone $targetQuery)->sum('total_target_clusters');

        // Filtered Clusters query
        $clusterQuery = GpCluster::forUserScope($user)->whereIn('district_id', $activeDistrictIds);
        if ($filterBlockId) {
            $clusterQuery->where(function ($q) use ($filterBlockId) {
                $q->where('primary_block_id', $filterBlockId)
                  ->orWhereHas('activeMembers.gramPanchayat', fn($gp) => $gp->where('block_id', $filterBlockId));
            });
        }
        if ($filterType) {
            $clusterQuery->where('cluster_type', $filterType);
        }
        if ($filterStatus) {
            $clusterQuery->where('status', $filterStatus);
        } else {
            // Default KPI cluster progress counts active clusters unless explicitly filtered to inactive
            $clusterQuery->where('status', GpCluster::STATUS_ACTIVE);
        }

        $createdClusters = (clone $clusterQuery)->count();
        $clusters4Gp = (clone $clusterQuery)->where('cluster_type', GpCluster::TYPE_4GP)->count();
        $clusters5Gp = (clone $clusterQuery)->where('cluster_type', GpCluster::TYPE_5GP)->count();
        $pendingClusters = max(0, $totalRequiredClusters - $createdClusters);

        // Assigned vs Unassigned active GPs
        $assignedGpQuery = GpClusterMember::whereNotNull('active_gram_panchayat_id')
            ->whereHas('gramPanchayat', function ($q) use ($activeDistrictIds, $filterBlockId) {
                $q->whereIn('district_id', $activeDistrictIds)->where('is_active', true);
                if ($filterBlockId) {
                    $q->where('block_id', $filterBlockId);
                }
            });
        $assignedGps = $assignedGpQuery->count();
        $unassignedGps = max(0, $totalGps - $assignedGps);

        $districtStats = $this->reportService->getDistrictTargetStats($scopedDistrictIds, $filterDistrictId);

        $recentClusters = GpCluster::forUserScope($user)
            ->with(['district', 'primaryBlock', 'activeMembers.gramPanchayat'])
            ->latest('id')
            ->limit(6)
            ->get();

        $chartData = [
            'labels' => $districtStats->pluck('district_name')->values()->toArray(),
            'targets' => $districtStats->pluck('target_total')->values()->toArray(),
            'created' => $districtStats->pluck('created_total')->values()->toArray(),
            'pending' => $districtStats->pluck('pending_total')->values()->toArray(),
            'progress' => $districtStats->pluck('progress_pct')->values()->toArray(),
            'clusters_4gp' => $clusters4Gp,
            'clusters_5gp' => $clusters5Gp,
            'assigned_gps' => $assignedGps,
            'unassigned_gps' => $unassignedGps,
        ];

        $kpis = [
            'total_districts' => $totalDistricts,
            'total_blocks' => $totalBlocks,
            'total_gps' => $totalGps,
            'total_required_clusters' => $totalRequiredClusters,
            'target_4gp' => $target4Gp,
            'target_5gp' => $target5Gp,
            'created_clusters' => $createdClusters,
            'pending_clusters' => $pendingClusters,
            'assigned_gps' => $assignedGps,
            'unassigned_gps' => $unassignedGps,
            'clusters_4gp' => $clusters4Gp,
            'clusters_5gp' => $clusters5Gp,
            'overall_progress_pct' => $totalRequiredClusters > 0
                ? round(min(100, ($createdClusters / $totalRequiredClusters) * 100), 2)
                : 0.00,
        ];

        return view('gp-clusters.dashboard', compact(
            'kpis',
            'districtStats',
            'recentClusters',
            'chartData',
            'districts',
            'blocks',
            'filterDistrictId',
            'filterBlockId',
            'filterType',
            'filterStatus'
        ));
    }
}
