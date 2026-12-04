<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\District;
use App\Models\GpClusterTarget;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class GpClusterTargetImportService
{
    /**
     * Canonical mapping from common Odisha Excel/official spelling variations to District ISO-like DB code.
     */
    protected const NAME_TO_CODE_ALIASES = [
        'angul' => 'ANG',
        'anugola' => 'ANG',
        'anugul' => 'ANG',
        'balangir' => 'BLG',
        'bolangir' => 'BLG',
        'balasore' => 'BLS',
        'baleshwar' => 'BLS',
        'baleswar' => 'BLS',
        'bargarh' => 'BRG',
        'baragada' => 'BRG',
        'baragarh' => 'BRG',
        'bhadrak' => 'BHD',
        'boudh' => 'BOD',
        'baudh' => 'BOD',
        'cuttack' => 'CTC',
        'kataka' => 'CTC',
        'deogarh' => 'DEG',
        'debagada' => 'DEG',
        'debagarh' => 'DEG',
        'dhenkanal' => 'DNK',
        'gajapati' => 'GAJ',
        'ganjam' => 'GNJ',
        'jagatsinghpur' => 'JSP',
        'jagatsinghapur' => 'JSP',
        'jajpur' => 'JJP',
        'jharsuguda' => 'JHG',
        'kalahandi' => 'KLH',
        'kandhamal' => 'KND',
        'kandhamala' => 'KND',
        'kendrapara' => 'KNP',
        'kendrapada' => 'KNP',
        'keonjhar' => 'KDJ',
        'kendujhar' => 'KDJ',
        'khordha' => 'KHD',
        'khurda' => 'KHD',
        'koraput' => 'KRP',
        'malkangiri' => 'MLK',
        'mayurbhanj' => 'MYB',
        'nabarangpur' => 'NBP',
        'nawarangpur' => 'NBP',
        'nayagarh' => 'NYG',
        'nayagada' => 'NYG',
        'nuapada' => 'NPD',
        'puri' => 'PUR',
        'rayagada' => 'RYG',
        'sambalpur' => 'SBP',
        'subarnapur' => 'SON',
        'sonepur' => 'SON',
        'sundargarh' => 'SNG',
        'sundergarh' => 'SNG',
        'sundaragada' => 'SNG',
    ];

    /**
     * Parse both sheets of OSDP_District_wise_Training_Batches.xlsx and import district cluster targets.
     *
     * @return array{imported_districts: int, total_4gp: int, total_5gp: int, total_gp_clusters: int, directorate_batches: int, district_batches: int, block_batches: int, warnings: array<int, string>}
     */
    public function importFromExcel(string $filePath, ?User $actingUser = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw ValidationException::withMessages([
                'excel_file' => 'Excel planning file was not found or cannot be read.',
            ]);
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($filePath);

        $batchesSheet = $spreadsheet->getSheetByName('District-wise Batches');
        $clustersSheet = $spreadsheet->getSheetByName('GP Cluster Details');

        if (!$batchesSheet || !$clustersSheet) {
            throw ValidationException::withMessages([
                'excel_file' => 'Excel workbook must contain both "District-wise Batches" and "GP Cluster Details" worksheets.',
            ]);
        }

        $batchRows = $batchesSheet->toArray(null, true, true, false);
        $clusterRows = $clustersSheet->toArray(null, true, true, false);

        // Extract Directorate-level & District/Block batch allocations from Sheet 1
        $directorateBatches = 100;
        $districtBatchData = [];
        foreach ($batchRows as $row) {
            $sl = trim((string) ($row[0] ?? ''));
            $distName = trim((string) ($row[1] ?? ''));
            if ($distName === '') {
                continue;
            }

            if (stripos($distName, 'Directorate Level') !== false && is_numeric($row[5] ?? null)) {
                $directorateBatches = (int) $row[5];
                continue;
            }

            if (is_numeric($sl) && (int) $sl >= 1) {
                $districtBatchData[$this->normalizeKey($distName)] = [
                    'excel_name' => $distName,
                    'district_level' => (int) ($row[2] ?? 0),
                    'block_level' => (int) ($row[3] ?? 0),
                    'gp_level' => (int) ($row[4] ?? 0),
                ];
            }
        }

        // Extract 4-GP & 5-GP clusters from Sheet 2 ("GP Cluster Details")
        $clusterRowsParsed = [];
        foreach ($clusterRows as $row) {
            $sl = trim((string) ($row[0] ?? ''));
            $distName = trim((string) ($row[1] ?? ''));
            if (!is_numeric($sl) || (int) $sl < 1 || $distName === '') {
                continue;
            }

            $c4 = (int) ($row[2] ?? 0);
            $c5 = (int) ($row[3] ?? 0);
            $cTotal = (int) ($row[4] ?? ($c4 + $c5));

            $clusterRowsParsed[] = [
                'excel_name' => $distName,
                'target_4gp' => $c4,
                'target_5gp' => $c5,
                'total_target' => $c4 + $c5,
                'excel_total_col' => $cTotal,
            ];
        }

        if (empty($clusterRowsParsed)) {
            throw ValidationException::withMessages([
                'excel_file' => 'No valid district rows were found in the "GP Cluster Details" worksheet.',
            ]);
        }

        // Load existing DB districts keyed dynamically by name and code
        $districts = District::all();
        $byLowerName = [];
        $byCode = [];
        foreach ($districts as $district) {
            $byLowerName[$this->normalizeKey($district->name)] = $district;
            $byCode[strtoupper(trim($district->code))] = $district;
        }

        $warnings = [];
        $total4 = 0;
        $total5 = 0;
        $totalDistBatches = 0;
        $totalBlockBatches = 0;

        DB::transaction(function () use (
            $clusterRowsParsed,
            $districtBatchData,
            $byLowerName,
            $byCode,
            $actingUser,
            $directorateBatches,
            &$warnings,
            &$total4,
            &$total5,
            &$totalDistBatches,
            &$totalBlockBatches
        ) {
            foreach ($clusterRowsParsed as $item) {
                $key = $this->normalizeKey($item['excel_name']);
                $district = $byLowerName[$key] ?? null;

                if (!$district && isset(self::NAME_TO_CODE_ALIASES[$key])) {
                    $code = self::NAME_TO_CODE_ALIASES[$key];
                    $district = $byCode[$code] ?? null;
                }

                if (!$district) {
                    throw ValidationException::withMessages([
                        'excel_file' => "Could not match district '{$item['excel_name']}' from Excel to any existing district in the database.",
                    ]);
                }

                $sheet1 = $districtBatchData[$key] ?? ['district_level' => 2, 'block_level' => 0];
                $actualGpCount = DB::table('gram_panchayats')
                    ->where('district_id', $district->id)
                    ->where('is_active', true)
                    ->count();
                $reqGps = ($item['target_4gp'] * 4) + ($item['target_5gp'] * 5);

                if ($actualGpCount > 0 && $reqGps > $actualGpCount) {
                    $warnings[] = "{$district->name} ({$item['excel_name']}): Excel target needs {$reqGps} GPs, whereas database has {$actualGpCount} active GPs.";
                }

                $note = $actualGpCount > 0 && $reqGps !== $actualGpCount
                    ? "Imported from Excel ({$reqGps} estimated GPs vs {$actualGpCount} actual active GPs in master registry)."
                    : 'Imported from OSDP_District_wise_Training_Batches.xlsx';

                GpClusterTarget::updateOrCreate(
                    ['district_id' => $district->id],
                    [
                        'excel_district_name' => $item['excel_name'],
                        'district_level_batches' => $sheet1['district_level'],
                        'block_level_batches' => $sheet1['block_level'],
                        'target_4gp_clusters' => $item['target_4gp'],
                        'target_5gp_clusters' => $item['target_5gp'],
                        'total_target_clusters' => $item['total_target'],
                        'notes' => $note,
                        'updated_by' => $actingUser?->id,
                    ]
                );

                $total4 += $item['target_4gp'];
                $total5 += $item['target_5gp'];
                $totalDistBatches += $sheet1['district_level'];
                $totalBlockBatches += $sheet1['block_level'];
            }

            SystemSetting::updateOrCreate(
                ['key' => 'gp_cluster_directorate_batches_target'],
                [
                    'value' => (string) $directorateBatches,
                    'description' => 'Directorate level state-wide training batches from OSDP planning workbook',
                    'group' => 'gp_clusters',
                ]
            );

            if ($actingUser) {
                AuditLog::record('gp_cluster_targets_imported', null, null, [
                    'imported_districts' => count($clusterRowsParsed),
                    'total_4gp' => $total4,
                    'total_5gp' => $total5,
                    'total_gp_clusters' => $total4 + $total5,
                    'directorate_batches' => $directorateBatches,
                ]);
            }
        });

        return [
            'imported_districts' => count($clusterRowsParsed),
            'total_4gp' => $total4,
            'total_5gp' => $total5,
            'total_gp_clusters' => $total4 + $total5,
            'directorate_batches' => $directorateBatches,
            'district_batches' => $totalDistBatches,
            'block_batches' => $totalBlockBatches,
            'warnings' => $warnings,
        ];
    }

    protected function normalizeKey(string $name): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim($name)) ?? '');
    }
}
