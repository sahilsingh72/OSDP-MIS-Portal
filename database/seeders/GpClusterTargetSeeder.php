<?php

namespace Database\Seeders;

use App\Services\GpClusterTargetImportService;
use Illuminate\Database\Seeder;

class GpClusterTargetSeeder extends Seeder
{
    /**
     * Run the database seeds using the reference OSDP district-wise training batches Excel file.
     */
    public function run(): void
    {
        $path = database_path('seeders/data/OSDP_District_wise_Training_Batches.xlsx');
        if (!file_exists($path)) {
            $this->command?->warn("Reference Excel file not found at {$path}; skipping GP cluster targets seed.");
            return;
        }

        $service = app(GpClusterTargetImportService::class);
        $summary = $service->importFromExcel($path);

        $this->command?->info(
            "Seeded GP cluster targets for {$summary['imported_districts']} districts "
            . "({$summary['total_4gp']} 4-GP + {$summary['total_5gp']} 5-GP = {$summary['total_gp_clusters']} GP clusters)."
        );
    }
}
