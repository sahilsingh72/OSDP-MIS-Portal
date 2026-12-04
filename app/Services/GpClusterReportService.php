<?php

namespace App\Services;

use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterMember;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GpClusterReportService
{
    public const REPORT_TYPES = [
        'statewide_summary' => 'Statewide GP Cluster Summary',
        'district_wise' => 'District-wise Cluster Report',
        'block_wise' => 'Block-wise GP Assignment Report',
        'clusters_4gp' => '4-GP Cluster Report',
        'clusters_5gp' => '5-GP Cluster Report',
        'gp_assignment_status' => 'Assigned & Unassigned GP Report',
        'formation_progress' => 'Cluster Formation Progress Report',
    ];

    public function __construct(protected GpClusterService $clusterService) {}

    /**
     * Build structured tabular data (headers + rows + summary) for any report type, scoped by user role.
     *
     * @return array{title: string, headers: array<int, string>, rows: Collection, meta: array<string, mixed>}
     */
    public function buildReport(string $reportType, Request $request, User $user): array
    {
        $scopedDistrictIds = $this->clusterService->authorizedDistrictIds($user);
        $filterDistrictId = $request->filled('district_id') ? (int) $request->input('district_id') : null;
        $filterBlockId = $request->filled('block_id') ? (int) $request->input('block_id') : null;
        $filterStatus = $request->filled('status') ? $request->input('status') : null;

        // Enforce district scoping even if district_id query param is forged
        if ($scopedDistrictIds !== null && $filterDistrictId !== null && !in_array($filterDistrictId, $scopedDistrictIds, true)) {
            $filterDistrictId = -1;
        }

        return match ($reportType) {
            'statewide_summary' => $this->buildStatewideSummary($scopedDistrictIds, $filterDistrictId),
            'district_wise' => $this->buildDistrictWiseReport($scopedDistrictIds, $filterDistrictId),
            'block_wise' => $this->buildBlockWiseReport($scopedDistrictIds, $filterDistrictId, $filterBlockId),
            'clusters_4gp' => $this->buildClusterTypeReport(GpCluster::TYPE_4GP, $user, $filterDistrictId, $filterBlockId, $filterStatus),
            'clusters_5gp' => $this->buildClusterTypeReport(GpCluster::TYPE_5GP, $user, $filterDistrictId, $filterBlockId, $filterStatus),
            'gp_assignment_status' => $this->buildGpAssignmentStatusReport($scopedDistrictIds, $filterDistrictId, $filterBlockId, $request->input('assignment_status')),
            'formation_progress' => $this->buildFormationProgressReport($scopedDistrictIds, $filterDistrictId),
            default => $this->buildStatewideSummary($scopedDistrictIds, $filterDistrictId),
        };
    }

    protected function buildStatewideSummary(?array $scopedDistrictIds, ?int $filterDistrictId): array
    {
        $districtQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtQuery->whereIn('id', $scopedDistrictIds);
        }
        if ($filterDistrictId !== null) {
            $districtQuery->where('id', $filterDistrictId);
        }
        $districtIds = $districtQuery->pluck('id')->toArray();

        $totalDistricts = count($districtIds);
        $totalBlocks = Block::whereIn('district_id', $districtIds)->where('is_active', true)->count();
        $totalGps = GramPanchayat::whereIn('district_id', $districtIds)->where('is_active', true)->count();

        $assignedGps = GpClusterMember::whereNotNull('active_gram_panchayat_id')
            ->whereHas('cluster', fn($q) => $q->whereIn('district_id', $districtIds)->where('status', GpCluster::STATUS_ACTIVE))
            ->count();

        $targets = GpClusterTarget::whereIn('district_id', $districtIds)->get();
        $target4 = $targets->sum('target_4gp_clusters');
        $target5 = $targets->sum('target_5gp_clusters');
        $targetTotal = $targets->sum('total_target_clusters');

        $clusters = GpCluster::whereIn('district_id', $districtIds)->where('status', GpCluster::STATUS_ACTIVE)->get();
        $created4 = $clusters->where('cluster_type', GpCluster::TYPE_4GP)->count();
        $created5 = $clusters->where('cluster_type', GpCluster::TYPE_5GP)->count();
        $createdTotal = $clusters->count();

        $directorateBatches = $scopedDistrictIds === null && $filterDistrictId === null
            ? (int) SystemSetting::get('gp_cluster_directorate_batches_target', 100)
            : 0;
        $districtBatches = $targets->sum('district_level_batches');
        $blockBatches = $targets->sum('block_level_batches');

        $rows = collect([
            ['Directorate Level (Statewide Planning Reference)', $directorateBatches, '-', '-', '-'],
            ['District Level Batches (Planning Reference)', $districtBatches, '-', '-', '-'],
            ['Block Level Batches (Planning Reference)', $blockBatches, '-', '-', '-'],
            ['4-GP Clusters (16 Participants each)', $target4, $created4, max(0, $target4 - $created4), $target4 > 0 ? round(($created4 / $target4) * 100, 2) . '%' : '0%'],
            ['5-GP Clusters (16 Participants each)', $target5, $created5, max(0, $target5 - $created5), $target5 > 0 ? round(($created5 / $target5) * 100, 2) . '%' : '0%'],
            ['Total GP-Level Clusters (4-GP + 5-GP)', $targetTotal, $createdTotal, max(0, $targetTotal - $createdTotal), $targetTotal > 0 ? round(($createdTotal / $targetTotal) * 100, 2) . '%' : '0%'],
            ['Grand Total Training Batches (All Tiers Target)', $directorateBatches + $districtBatches + $blockBatches + $targetTotal, '-', '-', '-'],
            ['Gram Panchayats Coverage (Active Master GPs)', $totalGps, $assignedGps, max(0, $totalGps - $assignedGps), $totalGps > 0 ? round(($assignedGps / $totalGps) * 100, 2) . '%' : '0%'],
            ['Expected Training Participants (GP Clusters)', $targetTotal * 16, $clusters->sum('expected_participants'), max(0, ($targetTotal - $createdTotal) * 16), '-'],
        ]);

        return [
            'title' => self::REPORT_TYPES['statewide_summary'],
            'headers' => ['Programme Metric / Category', 'Target / Master Total', 'Created / Assigned', 'Pending / Unassigned', 'Completion %'],
            'rows' => $rows,
            'meta' => compact('totalDistricts', 'totalBlocks', 'totalGps', 'assignedGps', 'targetTotal', 'createdTotal'),
        ];
    }

    protected function buildDistrictWiseReport(?array $scopedDistrictIds, ?int $filterDistrictId): array
    {
        $districts = $this->getDistrictTargetStats($scopedDistrictIds, $filterDistrictId);

        $rows = $districts->map(function ($row, $idx) {
            return [
                $idx + 1,
                $row['district_name'],
                $row['district_code'],
                $row['total_blocks'],
                $row['total_gps'],
                $row['target_4gp'],
                $row['target_5gp'],
                $row['target_total'],
                $row['created_4gp'],
                $row['created_5gp'],
                $row['created_total'],
                $row['pending_total'],
                $row['assigned_gps'],
                $row['unassigned_gps'],
                $row['progress_pct'] . '%',
            ];
        });

        return [
            'title' => self::REPORT_TYPES['district_wise'],
            'headers' => [
                'Sl. No', 'District', 'Code', 'Blocks', 'Active GPs',
                'Target 4-GP', 'Target 5-GP', 'Total Target',
                'Created 4-GP', 'Created 5-GP', 'Total Created', 'Pending Clusters',
                'Assigned GPs', 'Unassigned GPs', 'Progress %',
            ],
            'rows' => $rows,
            'meta' => [],
        ];
    }

    protected function buildBlockWiseReport(?array $scopedDistrictIds, ?int $filterDistrictId, ?int $filterBlockId): array
    {
        $blockQuery = Block::with('district')->where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $blockQuery->whereIn('district_id', $scopedDistrictIds);
        }
        if ($filterDistrictId !== null) {
            $blockQuery->where('district_id', $filterDistrictId);
        }
        if ($filterBlockId !== null) {
            $blockQuery->where('id', $filterBlockId);
        }

        $blocks = $blockQuery->get();
        $blockIds = $blocks->pluck('id')->toArray();

        $totalGpsByBlock = DB::table('gram_panchayats')
            ->whereIn('block_id', $blockIds)
            ->where('is_active', true)
            ->select('block_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('block_id')
            ->pluck('cnt', 'block_id');

        $assignedStatsByBlock = DB::table('gp_cluster_members')
            ->join('gram_panchayats', 'gp_cluster_members.gram_panchayat_id', '=', 'gram_panchayats.id')
            ->join('gp_clusters', 'gp_cluster_members.gp_cluster_id', '=', 'gp_clusters.id')
            ->whereIn('gram_panchayats.block_id', $blockIds)
            ->whereNotNull('gp_cluster_members.active_gram_panchayat_id')
            ->whereNull('gp_clusters.deleted_at')
            ->where('gp_clusters.status', GpCluster::STATUS_ACTIVE)
            ->select(
                'gram_panchayats.block_id',
                DB::raw('COUNT(*) as assigned_gps'),
                DB::raw("SUM(CASE WHEN gp_clusters.cluster_type = '4_gp' THEN 1 ELSE 0 END) as gps_in_4gp"),
                DB::raw("SUM(CASE WHEN gp_clusters.cluster_type = '5_gp' THEN 1 ELSE 0 END) as gps_in_5gp"),
                DB::raw('COUNT(DISTINCT gp_clusters.id) as clusters_count')
            )
            ->groupBy('gram_panchayats.block_id')
            ->get()
            ->keyBy('block_id');

        $rows = $blocks->values()->map(function (Block $block, $idx) use ($totalGpsByBlock, $assignedStatsByBlock) {
            $total = (int) ($totalGpsByBlock[$block->id] ?? 0);
            $stat = $assignedStatsByBlock->get($block->id);
            $assigned = (int) ($stat->assigned_gps ?? 0);
            $unassigned = max(0, $total - $assigned);
            $pct = $total > 0 ? round(($assigned / $total) * 100, 2) : 0;

            return [
                $idx + 1,
                $block->district?->name ?? 'N/A',
                $block->name,
                $total,
                $assigned,
                $unassigned,
                (int) ($stat->gps_in_4gp ?? 0),
                (int) ($stat->gps_in_5gp ?? 0),
                (int) ($stat->clusters_count ?? 0),
                $pct . '%',
            ];
        });

        return [
            'title' => self::REPORT_TYPES['block_wise'],
            'headers' => [
                'Sl. No', 'District', 'Block Name', 'Total Active GPs',
                'Assigned GPs', 'Unassigned GPs', 'GPs in 4-GP Clusters',
                'GPs in 5-GP Clusters', 'Active Clusters Touching Block', 'GP Assignment %',
            ],
            'rows' => $rows,
            'meta' => [],
        ];
    }

    protected function buildClusterTypeReport(string $clusterType, User $user, ?int $filterDistrictId, ?int $filterBlockId, ?string $filterStatus): array
    {
        $query = GpCluster::forUserScope($user)
            ->where('cluster_type', $clusterType)
            ->with(['district', 'primaryBlock', 'coordinator', 'activeMembers.gramPanchayat.block'])
            ->orderBy('district_id')
            ->orderBy('cluster_code');

        if ($filterDistrictId !== null) {
            $query->where('district_id', $filterDistrictId);
        }
        if ($filterBlockId !== null) {
            $query->where(function ($q) use ($filterBlockId) {
                $q->where('primary_block_id', $filterBlockId)
                  ->orWhereHas('activeMembers.gramPanchayat', fn($gp) => $gp->where('block_id', $filterBlockId));
            });
        }
        if ($filterStatus !== null && in_array($filterStatus, [GpCluster::STATUS_ACTIVE, GpCluster::STATUS_INACTIVE], true)) {
            $query->where('status', $filterStatus);
        }

        $clusters = $query->get();

        $rows = $clusters->values()->map(function (GpCluster $c, $idx) {
            $gpSummary = $c->activeMembers->map(function ($m) {
                $gpName = $m->gramPanchayat?->name ?? 'GP';
                $blk = $m->gramPanchayat?->block?->name ?? '';
                return "{$gpName} ({$blk}: {$m->participant_allocation}p)";
            })->implode('; ');

            return [
                $idx + 1,
                $c->cluster_code,
                $c->cluster_name,
                $c->district?->name ?? 'N/A',
                $c->primaryBlock?->name ?? 'Mixed',
                $c->activeMembers->count() . ' / ' . $c->required_gp_count,
                $c->activeMembers->sum('participant_allocation'),
                $gpSummary ?: '—',
                ucfirst($c->status),
                $c->created_at?->format('Y-m-d'),
            ];
        });

        $key = $clusterType === GpCluster::TYPE_5GP ? 'clusters_5gp' : 'clusters_4gp';

        return [
            'title' => self::REPORT_TYPES[$key],
            'headers' => [
                'Sl. No', 'Cluster Code', 'Cluster Name', 'District', 'Primary Block',
                'Assigned / Required GPs', 'Participants', 'Assigned GPs (Block & Allocation)', 'Status', 'Created Date',
            ],
            'rows' => $rows,
            'meta' => [],
        ];
    }

    protected function buildGpAssignmentStatusReport(?array $scopedDistrictIds, ?int $filterDistrictId, ?int $filterBlockId, ?string $assignmentStatus): array
    {
        $query = GramPanchayat::with(['district', 'block', 'activeClusterAssignment.cluster'])
            ->where('gram_panchayats.is_active', true);

        if ($scopedDistrictIds !== null) {
            $query->whereIn('gram_panchayats.district_id', $scopedDistrictIds);
        }
        if ($filterDistrictId !== null) {
            $query->forDistrict($filterDistrictId);
        }
        if ($filterBlockId !== null) {
            $query->where('gram_panchayats.block_id', $filterBlockId);
        }
        if ($assignmentStatus === 'assigned') {
            $query->whereHas('activeClusterAssignment');
        } elseif ($assignmentStatus === 'unassigned') {
            $query->whereDoesntHave('activeClusterAssignment');
        }

        $gps = $query->orderBy('gram_panchayats.district_id')
            ->orderBy('gram_panchayats.block_id')
            ->orderBy('gram_panchayats.name')
            ->limit(2000)
            ->get();

        $rows = $gps->values()->map(function (GramPanchayat $gp, $idx) {
            $active = $gp->activeClusterAssignment;
            $cluster = $active?->cluster;
            return [
                $idx + 1,
                $gp->district?->name ?? $gp->block?->district?->name ?? 'N/A',
                $gp->block?->name ?? 'N/A',
                $gp->name,
                $gp->display_code,
                $active ? 'Assigned' : 'Unassigned',
                $cluster?->cluster_code ?? '—',
                $cluster?->type_label ?? '—',
                $active?->participant_allocation ?? '—',
            ];
        });

        return [
            'title' => self::REPORT_TYPES['gp_assignment_status'],
            'headers' => [
                'Sl. No', 'District', 'Block', 'GP Name', 'GP Code',
                'Assignment Status', 'Active Cluster Code', 'Cluster Type', 'Participant Allocation',
            ],
            'rows' => $rows,
            'meta' => ['truncated_notice' => $gps->count() >= 2000 ? 'Display capped at 2,000 rows; filter by district/block or export Excel for targeted subsets.' : null],
        ];
    }

    protected function buildFormationProgressReport(?array $scopedDistrictIds, ?int $filterDistrictId): array
    {
        $stats = $this->getDistrictTargetStats($scopedDistrictIds, $filterDistrictId);

        $rows = $stats->map(function ($r, $idx) {
            $neededForRemainingTarget = (max(0, $r['target_4gp'] - $r['created_4gp']) * 4) + (max(0, $r['target_5gp'] - $r['created_5gp']) * 5);
            $gap = $r['unassigned_gps'] - $neededForRemainingTarget;
            $feasibility = $neededForRemainingTarget === 0
                ? 'Target Achieved'
                : ($gap >= 0 ? "Feasible (+{$gap} GPs buffer)" : 'Needs Adjustment (' . abs($gap) . ' GPs short)');

            return [
                $idx + 1,
                $r['district_name'],
                $r['target_total'],
                $r['created_total'],
                $r['pending_total'],
                $r['progress_pct'] . '%',
                $r['unassigned_gps'],
                $neededForRemainingTarget,
                $feasibility,
            ];
        });

        return [
            'title' => self::REPORT_TYPES['formation_progress'],
            'headers' => [
                'Sl. No', 'District', 'Target Clusters', 'Created Clusters',
                'Pending Clusters', 'Progress %', 'Unassigned GPs Available',
                'GPs Needed for Pending Target', 'Target vs Official GP Feasibility',
            ],
            'rows' => $rows,
            'meta' => [],
        ];
    }

    /**
     * Compute comprehensive district-wise statistics dynamically from the database.
     */
    public function getDistrictTargetStats(?array $scopedDistrictIds = null, ?int $filterDistrictId = null): Collection
    {
        $districtQuery = District::where('is_active', true)->orderBy('name');
        if ($scopedDistrictIds !== null) {
            $districtQuery->whereIn('id', $scopedDistrictIds);
        }
        if ($filterDistrictId !== null) {
            $districtQuery->where('id', $filterDistrictId);
        }

        $districts = $districtQuery->get();
        $districtIds = $districts->pluck('id')->toArray();

        $targets = GpClusterTarget::whereIn('district_id', $districtIds)->get()->keyBy('district_id');

        $blockCounts = DB::table('blocks')
            ->whereIn('district_id', $districtIds)
            ->where('is_active', true)
            ->select('district_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('district_id')
            ->pluck('cnt', 'district_id');

        $gpCounts = DB::table('gram_panchayats')
            ->whereIn('district_id', $districtIds)
            ->where('is_active', true)
            ->select('district_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('district_id')
            ->pluck('cnt', 'district_id');

        $clusterCounts = DB::table('gp_clusters')
            ->whereIn('district_id', $districtIds)
            ->whereNull('deleted_at')
            ->where('status', GpCluster::STATUS_ACTIVE)
            ->select(
                'district_id',
                DB::raw("SUM(CASE WHEN cluster_type = '4_gp' THEN 1 ELSE 0 END) as created_4gp"),
                DB::raw("SUM(CASE WHEN cluster_type = '5_gp' THEN 1 ELSE 0 END) as created_5gp"),
                DB::raw('COUNT(*) as created_total')
            )
            ->groupBy('district_id')
            ->get()
            ->keyBy('district_id');

        $assignedGpCounts = DB::table('gp_cluster_members')
            ->join('gp_clusters', 'gp_cluster_members.gp_cluster_id', '=', 'gp_clusters.id')
            ->whereIn('gp_clusters.district_id', $districtIds)
            ->whereNull('gp_clusters.deleted_at')
            ->where('gp_clusters.status', GpCluster::STATUS_ACTIVE)
            ->whereNotNull('gp_cluster_members.active_gram_panchayat_id')
            ->select('gp_clusters.district_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('gp_clusters.district_id')
            ->pluck('cnt', 'district_id');

        return $districts->map(function (District $d) use ($targets, $blockCounts, $gpCounts, $clusterCounts, $assignedGpCounts) {
            $target = $targets->get($d->id);
            $cStat = $clusterCounts->get($d->id);

            $target4 = (int) ($target?->target_4gp_clusters ?? 0);
            $target5 = (int) ($target?->target_5gp_clusters ?? 0);
            $targetTotal = (int) ($target?->total_target_clusters ?? ($target4 + $target5));

            $created4 = (int) ($cStat->created_4gp ?? 0);
            $created5 = (int) ($cStat->created_5gp ?? 0);
            $createdTotal = (int) ($cStat->created_total ?? 0);
            $pendingTotal = max(0, $targetTotal - $createdTotal);

            $totalGps = (int) ($gpCounts[$d->id] ?? 0);
            $assignedGps = (int) ($assignedGpCounts[$d->id] ?? 0);
            $unassignedGps = max(0, $totalGps - $assignedGps);

            $progressPct = $targetTotal > 0 ? round(min(100, ($createdTotal / $targetTotal) * 100), 2) : 0.00;

            return [
                'district_id' => $d->id,
                'district_name' => $d->name,
                'district_code' => $d->code,
                'excel_district_name' => $target?->excel_district_name,
                'total_blocks' => (int) ($blockCounts[$d->id] ?? 0),
                'total_gps' => $totalGps,
                'assigned_gps' => $assignedGps,
                'unassigned_gps' => $unassignedGps,
                'target_4gp' => $target4,
                'target_5gp' => $target5,
                'target_total' => $targetTotal,
                'created_4gp' => $created4,
                'created_5gp' => $created5,
                'created_total' => $createdTotal,
                'pending_total' => $pendingTotal,
                'progress_pct' => $progressPct,
            ];
        })->values();
    }

    /**
     * Export any report as an Excel (.xlsx) workbook using PhpSpreadsheet.
     */
    public function streamExcelExport(string $reportType, Request $request, User $user): StreamedResponse
    {
        $report = $this->buildReport($reportType, $request, $user);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $report['title']) ?: 'Report', 0, 31));

        // Title Banner
        $sheet->setCellValue('A1', 'OSDP 2.0 - ' . $report['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $sheet->setCellValue('A2', 'Generated At: ' . now()->format('d M Y H:i') . ' | User: ' . $user->name);
        $sheet->getStyle('A2')->getFont()->setSize(9)->setItalic(true);

        // Headers
        $colIdx = 1;
        foreach ($report['headers'] as $header) {
            $cell = $sheet->getCell([$colIdx, 4]);
            $cell->setValue($header);
            $sheet->getStyle([$colIdx, 4])->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
            ]);
            $sheet->getColumnDimensionByColumn($colIdx)->setAutoSize(true);
            $colIdx++;
        }

        // Data rows
        $rowNum = 5;
        foreach ($report['rows'] as $row) {
            $c = 1;
            foreach ($row as $val) {
                $sheet->setCellValue([$c, $rowNum], $val);
                $c++;
            }
            $rowNum++;
        }

        $filename = 'osdp_gp_cluster_' . $reportType . '_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Stream any report as UTF-8 CSV.
     */
    public function streamCsvExport(string $reportType, Request $request, User $user): StreamedResponse
    {
        $report = $this->buildReport($reportType, $request, $user);
        $filename = 'osdp_gp_cluster_' . $reportType . '_' . date('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($report) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($handle, $report['headers']);
            foreach ($report['rows'] as $row) {
                fputcsv($handle, is_array($row) ? $row : $row->toArray());
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
