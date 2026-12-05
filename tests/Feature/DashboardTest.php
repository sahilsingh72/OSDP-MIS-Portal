<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\GpClusterTarget;
use App\Models\TrainingBatch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Test authorized user can view dashboard with training event calendar.
     */
    public function test_user_can_view_dashboard_with_training_event_calendar(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();

        $response = $this->actingAs($admin)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('Training Event Calendar');
        $response->assertSee('Live Schedule');
        $response->assertSee('trainingCalendar');
        $response->assertSee('Selected Date Agenda');
        $response->assertViewHas('calendarBatches');

        $calendarBatches = $response->viewData('calendarBatches');
        $this->assertNotEmpty($calendarBatches);

        // Verify structure of mapped calendar batch
        $sample = $calendarBatches->first();
        $this->assertArrayHasKey('id', $sample);
        $this->assertArrayHasKey('batch_code', $sample);
        $this->assertArrayHasKey('date', $sample);
        $this->assertArrayHasKey('time_range', $sample);
        $this->assertArrayHasKey('status', $sample);
        $this->assertArrayHasKey('district_name', $sample);
        $this->assertArrayHasKey('show_url', $sample);
    }

    public function test_dashboard_total_batch_target_is_statewide_for_admin_pmu_ocac_and_district_scoped_for_others(): void
    {
        $admin = User::role('super-admin')->firstOrFail();
        $pmu = User::role('pmu')->firstOrFail();
        $ocac = User::role('ocac')->firstOrFail();
        $khordha = District::where('code', 'KHD')->firstOrFail();
        $khdTargetRow = GpClusterTarget::where('district_id', $khordha->id)->firstOrFail();
        $expectedKhdTarget = $khdTargetRow->district_level_batches
            + $khdTargetRow->block_level_batches
            + $khdTargetRow->total_target_clusters;

        foreach ([$admin, $pmu, $ocac] as $stateUser) {
            $resp = $this->actingAs($stateUser)->get('/dashboard');
            $resp->assertOk()
                ->assertViewHas('targetBatches', 2149)
                ->assertSee('/ 2,149 target');
        }

        $dcKhordha = User::factory()->create(['is_active' => true, 'district_id' => $khordha->id]);
        $dcKhordha->assignRole('district-coordinator');
        $dcKhordha->assignedDistricts()->sync([$khordha->id]);

        $monitorKhordha = User::factory()->create(['is_active' => true, 'district_id' => $khordha->id]);
        $monitorKhordha->assignRole('field-monitor');
        $monitorKhordha->assignedDistricts()->sync([$khordha->id]);

        $trainerKhordha = User::factory()->create(['is_active' => true, 'district_id' => $khordha->id]);
        $trainerKhordha->assignRole('field-trainer');

        foreach ([$dcKhordha, $monitorKhordha, $trainerKhordha] as $districtUser) {
            $resp = $this->actingAs($districtUser)->get('/dashboard');
            $resp->assertOk()
                ->assertViewHas('targetBatches', $expectedKhdTarget)
                ->assertSee('/ ' . number_format($expectedKhdTarget) . ' target')
                ->assertDontSee('/ 2,149 target');
        }
    }
}
