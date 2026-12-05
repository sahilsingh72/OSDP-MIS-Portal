<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\TrainingBatch;
use App\Models\TrainingPlan;
use App\Models\TrainingTier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AuthorizationAndScopingTest extends TestCase
{
    use DatabaseTransactions;
    /**
     * Test guest cannot access protected batch management routes.
     */
    public function test_guest_cannot_access_batches(): void
    {
        $response = $this->get('/batches');
        $response->assertRedirect('/login');
    }

    /**
     * Test District Coordinator can only see batches within assigned district.
     */
    public function test_district_coordinator_cannot_view_batches_from_unassigned_districts(): void
    {
        $dcKhordha = User::where('email', 'dc.khordha@osdp.gov.in')->first();
        $cuttack = District::where('code', 'CTC')->first();

        // Batch located in Cuttack
        $cuttackBatch = TrainingBatch::where('district_id', $cuttack->id)->first();
        $this->assertNotNull($cuttackBatch);

        // Khordha DC attempts to access Cuttack batch
        $response = $this->actingAs($dcKhordha)->get("/batches/{$cuttackBatch->id}");

        $response->assertStatus(403);
    }

    /**
     * Test Field Trainer cannot approve or review their own batches.
     */
    public function test_field_trainer_cannot_review_batches(): void
    {
        $trainer = User::where('email', 'trainer.mohanty@osdp.gov.in')->first();
        $batch = TrainingBatch::whereHas('trainers', function ($q) use ($trainer) {
            $q->where('users.id', $trainer->id);
        })->first();
        $this->assertNotNull($batch);

        $response = $this->actingAs($trainer)->post("/batches/{$batch->id}/reviews", [
            'decision' => 'verified',
            'remarks' => 'Attempting self-approval',
        ]);

        $response->assertStatus(403);
    }

    /**
     * Test Super Admin and PMU have statewide access to any batch.
     */
    public function test_pmu_can_access_any_district_batch(): void
    {
        $pmu = User::where('email', 'pmu@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($batch);

        $response = $this->actingAs($pmu)->get("/batches/{$batch->id}");
        $response->assertStatus(200);
    }

    /**
     * Test Field Trainer cannot edit or update batches.
     */
    public function test_field_trainer_cannot_edit_batches(): void
    {
        $trainer = User::where('email', 'trainer.mohanty@osdp.gov.in')->first();
        $batch = TrainingBatch::whereHas('trainers', function ($q) use ($trainer) {
            $q->where('users.id', $trainer->id);
        })->first();
        $this->assertNotNull($batch);

        // Edit page must return 403 Forbidden
        $responseEdit = $this->actingAs($trainer)->get("/batches/{$batch->id}/edit");
        $responseEdit->assertStatus(403);

        // Update request must return 403 Forbidden
        $responseUpdate = $this->actingAs($trainer)->put("/batches/{$batch->id}", [
            'training_tier_id' => $batch->training_tier_id,
            'scheduled_date' => $batch->scheduled_date->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '17:30',
            'status' => 'scheduled',
            'planned_participants' => 30,
            'primary_trainer_id' => $trainer->id,
            'modules' => $batch->modules->pluck('id')->toArray(),
        ]);
        $responseUpdate->assertStatus(403);

        // Batch show page must not render the edit link
        $responseShow = $this->actingAs($trainer)->get("/batches/{$batch->id}");
        $responseShow->assertStatus(200);
        $responseShow->assertDontSee(route('batches.edit', $batch));
    }

    /**
     * Test Master Data Training Tiers Hierarchy counts show state totals only for Admin/PMU/OCAC
     * and district-only totals for district-level users.
     */
    public function test_master_data_training_tiers_hierarchy_is_scoped_by_district_except_state_roles(): void
    {
        $admin = User::role('super-admin')->firstOrFail();
        $pmu = User::role('pmu')->firstOrFail();
        $ocac = User::role('ocac')->firstOrFail();

        $khordha = District::where('code', 'KHD')->firstOrFail();
        $cuttack = District::where('code', 'CTC')->firstOrFail();
        $tier = TrainingTier::where('code', 'block')->firstOrFail();
        $plan = TrainingPlan::where('status', 'active')->firstOrFail();

        $beforeTotal = TrainingBatch::where('training_tier_id', $tier->id)->count();
        $beforeKhd = TrainingBatch::where('training_tier_id', $tier->id)->where('district_id', $khordha->id)->count();

        TrainingBatch::create([
            'batch_code' => 'TEST-MD-KHD-' . uniqid(),
            'training_plan_id' => $plan->id,
            'training_tier_id' => $tier->id,
            'district_id' => $khordha->id,
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'status' => 'scheduled',
            'planned_participants' => 30,
        ]);

        TrainingBatch::create([
            'batch_code' => 'TEST-MD-CTC-' . uniqid(),
            'training_plan_id' => $plan->id,
            'training_tier_id' => $tier->id,
            'district_id' => $cuttack->id,
            'scheduled_date' => now()->addDays(3)->toDateString(),
            'status' => 'scheduled',
            'planned_participants' => 30,
        ]);

        // State roles see all batches (+2) and all 30 Districts of Odisha
        foreach ([$admin, $pmu, $ocac] as $stateUser) {
            $resp = $this->actingAs($stateUser)->get(route('master-data.index'))->assertOk();
            $tiers = $resp->viewData('tiers')->keyBy('id');
            $this->assertEquals($beforeTotal + 2, $tiers->get($tier->id)->batches_count);
            $this->assertCount(30, $resp->viewData('districts'));
            $resp->assertSee('All State Data');
            $resp->assertSee('Districts of Odisha (30 Administrative Units)');
        }

        // District Coordinator & Field Monitor/Trainer in Khordha see ONLY Khordha count (+1) and ONLY Khordha district
        $dcKhordha = User::where('email', 'dc.khordha@osdp.gov.in')->firstOrFail();
        $trainerKhordha = User::factory()->create(['is_active' => true, 'district_id' => $khordha->id]);
        $trainerKhordha->assignRole('field-trainer');
        $trainerKhordha->givePermissionTo('master-data.view');

        foreach ([$dcKhordha, $trainerKhordha] as $districtUser) {
            $resp = $this->actingAs($districtUser)->get(route('master-data.index'))->assertOk();
            $tiers = $resp->viewData('tiers')->keyBy('id');
            $districtsView = $resp->viewData('districts');
            $this->assertEquals($beforeKhd + 1, $tiers->get($tier->id)->batches_count);
            $this->assertCount(1, $districtsView);
            $this->assertEquals($khordha->id, $districtsView->first()->id);
            $resp->assertSee($khordha->name . ' District');
            $resp->assertSee('Assigned District Overview');
            $resp->assertDontSee('30 Districts of Odisha');
        }
    }
}
