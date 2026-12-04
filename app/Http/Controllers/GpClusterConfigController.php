<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateGpClusterTargetRequest;
use App\Models\AuditLog;
use App\Models\GpCluster;
use App\Models\GpClusterTarget;
use App\Models\SystemSetting;
use App\Services\GpClusterReportService;
use App\Services\GpClusterService;
use App\Services\GpClusterTargetImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class GpClusterConfigController extends Controller
{
    public function __construct(
        protected GpClusterTargetImportService $importService,
        protected GpClusterReportService $reportService,
        protected GpClusterService $clusterService
    ) {}

    /**
     * District-wise Cluster Configuration page (Excel targets vs official DB GP counts + audit history).
     */
    public function index(): View
    {
        $user = Auth::user();
        $this->authorize('configureTargets', GpCluster::class);

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $isDistrictScoped = $scopedDistrictIds !== null;

        $targetsQuery = GpClusterTarget::with(['district', 'updatedBy'])->orderBy('district_id');
        if ($isDistrictScoped) {
            $targetsQuery->whereIn('district_id', $scopedDistrictIds);
        }
        $targets = $targetsQuery->get();

        $districtStats = $this->reportService->getDistrictTargetStats($scopedDistrictIds)->keyBy('district_id');

        $rows = $targets->map(function (GpClusterTarget $t) use ($districtStats) {
            $stat = $districtStats->get($t->district_id);
            $actualGps = $stat['total_gps'] ?? 0;
            $reqGps = $t->estimated_required_gps;

            return [
                'target' => $t,
                'district' => $t->district,
                'actual_gps' => $actualGps,
                'assigned_gps' => $stat['assigned_gps'] ?? 0,
                'unassigned_gps' => $stat['unassigned_gps'] ?? 0,
                'created_4gp' => $stat['created_4gp'] ?? 0,
                'created_5gp' => $stat['created_5gp'] ?? 0,
                'created_total' => $stat['created_total'] ?? 0,
                'estimated_required_gps' => $reqGps,
                'gp_difference' => $actualGps - $reqGps,
            ];
        });

        $totals = [
            'directorate_batches' => $isDistrictScoped ? 0 : (int) SystemSetting::get('gp_cluster_directorate_batches_target', 100),
            'district_batches' => $targets->sum('district_level_batches'),
            'block_batches' => $targets->sum('block_level_batches'),
            'target_4gp' => $targets->sum('target_4gp_clusters'),
            'target_5gp' => $targets->sum('target_5gp_clusters'),
            'target_total' => $targets->sum('total_target_clusters'),
            'estimated_gps' => $targets->sum(fn($t) => $t->estimated_required_gps),
            'actual_gps' => $districtStats->sum('total_gps'),
        ];

        $auditLogsQuery = AuditLog::with('user')
            ->whereIn('event', ['gp_cluster_target_updated', 'gp_cluster_targets_imported'])
            ->latest('id');

        if ($isDistrictScoped) {
            $targetIds = $targets->pluck('id')->toArray();
            $auditLogsQuery
                ->where('auditable_type', GpClusterTarget::class)
                ->whereIn('auditable_id', !empty($targetIds) ? $targetIds : [-1]);
        }

        $auditLogs = $auditLogsQuery->limit(25)->get();
        $scopedDistrictNames = $targets->pluck('district.name')->filter()->values();

        return view('gp-clusters.configuration', compact(
            'rows',
            'totals',
            'auditLogs',
            'isDistrictScoped',
            'scopedDistrictNames'
        ));
    }

    /**
     * Update district-wise 4-GP and 5-GP cluster targets with audit logging.
     */
    public function updateTarget(UpdateGpClusterTargetRequest $request, GpClusterTarget $target): RedirectResponse
    {
        $this->authorize('configureDistrictTarget', [GpCluster::class, $target]);
        $validated = $request->validated();
        $user = Auth::user();

        $oldValues = $target->only([
            'target_4gp_clusters',
            'target_5gp_clusters',
            'total_target_clusters',
            'district_level_batches',
            'block_level_batches',
            'notes',
        ]);

        $new4 = (int) $validated['target_4gp_clusters'];
        $new5 = (int) $validated['target_5gp_clusters'];
        $newTotal = $new4 + $new5;

        // Safeguard: cannot shrink target below already-created active clusters in that district
        $active4 = GpCluster::where('district_id', $target->district_id)->where('status', GpCluster::STATUS_ACTIVE)->where('cluster_type', GpCluster::TYPE_4GP)->count();
        $active5 = GpCluster::where('district_id', $target->district_id)->where('status', GpCluster::STATUS_ACTIVE)->where('cluster_type', GpCluster::TYPE_5GP)->count();

        if ($new4 < $active4 || $new5 < $active5) {
            return back()->withErrors([
                'target' => "Cannot lower targets for {$target->district?->name} below currently active clusters (Active: {$active4} 4-GP, {$active5} 5-GP).",
            ]);
        }

        DB::transaction(function () use ($target, $validated, $new4, $new5, $newTotal, $user, $oldValues) {
            $target->update([
                'target_4gp_clusters' => $new4,
                'target_5gp_clusters' => $new5,
                'total_target_clusters' => $newTotal,
                'district_level_batches' => $validated['district_level_batches'] ?? $target->district_level_batches,
                'block_level_batches' => $validated['block_level_batches'] ?? $target->block_level_batches,
                'notes' => $validated['notes'] ?? $target->notes,
                'updated_by' => $user->id,
            ]);

            AuditLog::record('gp_cluster_target_updated', $target, $oldValues, [
                'district' => $target->district?->name,
                'target_4gp_clusters' => $new4,
                'target_5gp_clusters' => $new5,
                'total_target_clusters' => $newTotal,
                'notes' => $target->notes,
            ]);
        });

        return back()->with('status', "Updated GP cluster targets for {$target->district?->name} ({$new4} 4-GP + {$new5} 5-GP = {$newTotal} total).");
    }

    /**
     * Import or re-sync targets from an uploaded Excel workbook or reference spreadsheet.
     */
    public function importExcel(Request $request): RedirectResponse
    {
        $this->authorize('importExcelTargets', GpCluster::class);
        $user = Auth::user();

        $request->validate([
            'excel_file' => ['nullable', 'file', 'mimes:xlsx,xls'],
        ]);

        if ($request->hasFile('excel_file')) {
            $filePath = $request->file('excel_file')->getRealPath();
        } else {
            $filePath = database_path('seeders/data/OSDP_District_wise_Training_Batches.xlsx');
        }

        $summary = $this->importService->importFromExcel($filePath, $user);

        return back()->with(
            'status',
            "Imported targets for {$summary['imported_districts']} districts ({$summary['total_4gp']} 4-GP + {$summary['total_5gp']} 5-GP = {$summary['total_gp_clusters']} GP clusters)."
        );
    }
}
