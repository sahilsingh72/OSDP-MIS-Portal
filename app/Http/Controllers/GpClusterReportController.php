<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Services\GpClusterReportService;
use App\Services\GpClusterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GpClusterReportController extends Controller
{
    public function __construct(
        protected GpClusterReportService $reportService,
        protected GpClusterService $clusterService
    ) {}

    /**
     * Display GP Cluster Reports & Exports hub across all 7 required report views.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $reportType = $request->query('type', 'statewide_summary');
        if (!array_key_exists($reportType, GpClusterReportService::REPORT_TYPES)) {
            $reportType = 'statewide_summary';
        }

        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $districtQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtQuery->whereIn('id', $scopedDistrictIds);
        }
        $districts = $districtQuery->get();

        $filterDistrictId = $request->filled('district_id') ? (int) $request->input('district_id') : null;
        if ($scopedDistrictIds !== null && $filterDistrictId !== null && !in_array($filterDistrictId, $scopedDistrictIds, true)) {
            $filterDistrictId = null;
        }
        $blocks = $filterDistrictId
            ? Block::where('district_id', $filterDistrictId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $report = $this->reportService->buildReport($reportType, $request, $user);
        $reportTypes = GpClusterReportService::REPORT_TYPES;

        return view('gp-clusters.reports', compact('reportType', 'reportTypes', 'report', 'districts', 'blocks'));
    }

    /**
     * Download report as Excel (.xlsx) workbook using PhpSpreadsheet.
     */
    public function exportExcel(Request $request): StreamedResponse
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $reportType = $request->query('type', 'statewide_summary');
        if (!array_key_exists($reportType, GpClusterReportService::REPORT_TYPES)) {
            $reportType = 'statewide_summary';
        }

        AuditLog::record('gp_cluster_report_excel', null, null, ['report_type' => $reportType]);

        return $this->reportService->streamExcelExport($reportType, $request, $user);
    }

    /**
     * Download report as UTF-8 CSV spreadsheet.
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $user = Auth::user();
        $this->authorize('viewAny', GpCluster::class);

        $reportType = $request->query('type', 'statewide_summary');
        if (!array_key_exists($reportType, GpClusterReportService::REPORT_TYPES)) {
            $reportType = 'statewide_summary';
        }

        AuditLog::record('gp_cluster_report_csv', null, null, ['report_type' => $reportType]);

        return $this->reportService->streamCsvExport($reportType, $request, $user);
    }
}
