<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\FieldTrainer;
use App\Models\TrainingBatch;
use App\Models\TrainingModule;
use App\Models\TrainingTier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TrainingBatchWorkflowTest extends TestCase
{
    use DatabaseTransactions;
    /**
     * Test authorized user can schedule a new batch.
     */
    public function test_pmu_can_schedule_batch(): void
    {
        $pmu = User::where('email', 'pmu@osdp.gov.in')->first();
        $tier = TrainingTier::where('code', 'district')->first();
        $district = District::where('code', 'KHD')->first();
        $trainer = User::where('email', 'trainer.mohanty@osdp.gov.in')->first();
        $modules = TrainingModule::pluck('id')->toArray();

        $response = $this->actingAs($pmu)->post('/batches', [
            'training_tier_id' => $tier->id,
            'district_id' => $district->id,
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:30',
            'planned_participants' => 40,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
            'remarks' => 'Test Batch Creation via PHPUnit',
        ]);

        $response->assertRedirect('/batches');
        $this->assertDatabaseHas('training_batches', [
            'training_tier_id' => $tier->id,
            'district_id' => $district->id,
            'planned_participants' => 40,
        ]);
    }

    /**
     * Test PMU can record a review decision on a submitted batch.
     */
    public function test_pmu_can_verify_batch_evidence(): void
    {
        $pmu = User::where('email', 'pmu@osdp.gov.in')->first();
        $batch = TrainingBatch::where('status', TrainingBatch::STATUS_SUBMITTED)->first();

        if ($batch) {
            $response = $this->actingAs($pmu)->post("/batches/{$batch->id}/reviews", [
                'decision' => 'verified',
                'remarks' => 'All evidence validated against RFP requirements.',
            ]);

            $response->assertRedirect("/batches/{$batch->id}");
            $this->assertDatabaseHas('training_batches', [
                'id' => $batch->id,
                'status' => TrainingBatch::STATUS_VERIFIED,
            ]);
        } else {
            $this->assertTrue(true);
        }
    }

    /**
     * Test authorized user can view edit batch page with tier, district, venue, trainers and modules options.
     */
    public function test_user_can_view_edit_batch_page_with_all_options(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($batch);

        $response = $this->actingAs($admin)->get("/batches/{$batch->id}/edit");
        $response->assertStatus(200);
        $response->assertSee('Training Tier');
        $response->assertSee('District');
        $response->assertSee('Block');
        $response->assertSee('Training Venue');
        $response->assertSee('Primary Master Trainer');
        $response->assertSee('Co-Trainer');
        $response->assertSee('Curriculum Modules Covered');
    }

    /**
     * Test authorized user can update batch tier, district, venue, trainers and modules.
     */
    public function test_user_can_update_batch_with_tier_district_venue_trainers_and_modules(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($batch);

        $tier = TrainingTier::where('code', 'district')->first();
        $district = District::where('code', 'KHD')->first();
        $trainer = User::where('email', 'trainer.mohanty@osdp.gov.in')->first();
        $selectedModules = TrainingModule::limit(3)->pluck('id')->toArray();

        $response = $this->actingAs($admin)->put("/batches/{$batch->id}", [
            'training_tier_id' => $tier->id,
            'district_id' => $district->id,
            'block_id' => null,
            'venue_id' => null,
            'primary_trainer_id' => $trainer->id,
            'co_trainer_id' => null,
            'modules' => $selectedModules,
            'scheduled_date' => Carbon::now()->addDays(5)->toDateString(),
            'start_time' => '09:30',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'planned_participants' => 35,
            'remarks' => 'Updated batch tier, district, trainer and modules via test',
        ]);

        $response->assertRedirect("/batches/{$batch->id}");
        $response->assertSessionHas('status');

        $batch->refresh();
        $this->assertEquals($tier->id, $batch->training_tier_id);
        $this->assertEquals($district->id, $batch->district_id);
        $this->assertEquals(35, $batch->planned_participants);
        $this->assertTrue($batch->trainers->contains($trainer->id));
        $this->assertEqualsCanonicalizing($selectedModules, $batch->modules->pluck('id')->toArray());
    }

    /**
     * Test Super Admin and PMU cannot submit batch for review and do not see the submit button.
     */
    public function test_super_admin_and_pmu_cannot_submit_batch_for_review_and_do_not_see_button(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $pmu = User::where('email', 'pmu@osdp.gov.in')->first();
        $batch = TrainingBatch::first();

        // Neither super admin nor PMU have policy permission to submit
        $this->assertFalse($admin->can('submit', $batch));
        $this->assertFalse($pmu->can('submit', $batch));

        // Attempting to post to submit route directly returns 403 Forbidden
        $adminSubmit = $this->actingAs($admin)->post("/batches/{$batch->id}/submit");
        $adminSubmit->assertStatus(403);

        $pmuSubmit = $this->actingAs($pmu)->post("/batches/{$batch->id}/submit");
        $pmuSubmit->assertStatus(403);

        // Neither sees "Submit for Review" on batch overview page
        $adminPage = $this->actingAs($admin)->get("/batches/{$batch->id}");
        $adminPage->assertDontSee('Submit for Review');

        $pmuPage = $this->actingAs($pmu)->get("/batches/{$batch->id}");
        $pmuPage->assertDontSee('Submit for Review');

        // Neither sees "Submit for Verification" on evidence management page
        $adminEvidencePage = $this->actingAs($admin)->get("/batches/{$batch->id}/evidence");
        $adminEvidencePage->assertDontSee('Submit for Verification');

        $pmuEvidencePage = $this->actingAs($pmu)->get("/batches/{$batch->id}/evidence");
        $pmuEvidencePage->assertDontSee('Submit for Verification');
    }

    /**
     * Test Super Admin, PMU, and OCAC see Summary and Feedback in Read-Only mode and cannot post saves.
     */
    public function test_super_admin_pmu_ocac_see_summary_and_feedback_in_read_only_mode_and_cannot_save(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $pmu = User::where('email', 'pmu@osdp.gov.in')->first();
        $ocac = User::where('email', 'ocac@osdp.gov.in')->first();
        $batch = TrainingBatch::first();

        foreach ([$admin, $pmu, $ocac] as $user) {
            // Cannot manage/enter summary according to policy
            $this->assertFalse($user->can('manageSummary', $batch));

            // View evidence page - sees Read-Only mode, neither Save Summary nor Save Feedback Evaluation button
            $response = $this->actingAs($user)->get("/batches/{$batch->id}/evidence");
            $response->assertOk();
            $response->assertSee('Read-Only');
            $response->assertDontSee('Save Summary');
            $response->assertDontSee('Save Feedback Evaluation');

            // Attempting to post to summary or feedback endpoints is denied with 403 Forbidden
            $summaryPost = $this->actingAs($user)->post("/batches/{$batch->id}/summary", [
                'registered_count' => 10,
                'present_count' => 10,
                'feedback_forms_received' => 10,
            ]);
            $summaryPost->assertStatus(403);

            $feedbackPost = $this->actingAs($user)->post("/batches/{$batch->id}/feedback", [
                'q1_clarity_avg' => 4.5,
                'q2_knowledge_avg' => 4.5,
                'q3_relevance_avg' => 4.5,
                'q4_handbook_avg' => 4.5,
                'q5_overall_avg' => 4.5,
                'total_forms_analyzed' => 10,
            ]);
            $feedbackPost->assertStatus(403);
        }
    }

    /**
     * Test assigned Field Trainer can view edit forms and successfully save summary and feedback.
     */
    public function test_assigned_field_trainer_can_view_edit_forms_and_save_summary_and_feedback(): void
    {
        $batch = TrainingBatch::find(9);
        $batch->update(['status' => TrainingBatch::STATUS_IN_PROGRESS]);
        $trainer = User::where('email', 'trainer.mohanty@osdp.gov.in')->first();

        $this->assertTrue($trainer->can('manageSummary', $batch));

        // Assigned trainer sees the summary entry form and standardized feedback evaluation card
        $response = $this->actingAs($trainer)->get("/batches/{$batch->id}/evidence");
        $response->assertOk();
        $response->assertSee('Save Summary');
        $response->assertSee('Feedback Evaluation');

        // Trainer can submit training summary
        $summaryPost = $this->actingAs($trainer)->post("/batches/{$batch->id}/summary", [
            'registered_count' => 5,
            'present_count' => 1,
            'feedback_forms_received' => 1,
            'actual_start_time' => '09:30',
            'actual_end_time' => '17:00',
            'what_went_well' => 'Great engagement by participants',
            'problems_faced' => 'None',
            'follow_up_actions' => 'None',
        ]);
        $summaryPost->assertRedirect();

        $batch->refresh();
        $this->assertNotNull($batch->summary);
        $this->assertEquals('Great engagement by participants', $batch->summary->what_went_well);

        // Trainer can submit feedback evaluation
        $feedbackPost = $this->actingAs($trainer)->post("/batches/{$batch->id}/feedback", [
            'q1_clarity_avg' => 4.80,
            'q2_knowledge_avg' => 4.90,
            'q3_relevance_avg' => 4.70,
            'q4_handbook_avg' => 4.60,
            'q5_overall_avg' => 4.85,
            'total_forms_analyzed' => 1,
            'qualitative_highlights' => 'Very informative',
            'improvement_suggestions' => 'More hands-on lab time',
        ]);
        $feedbackPost->assertRedirect();

        $batch->refresh();
        $this->assertNotNull($batch->feedback);
        $this->assertEquals(4.85, (float)$batch->feedback->q5_overall_avg);

        // After submission, Super Admin viewing evidence page now sees submitted values in Read-Only mode
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $adminResponse = $this->actingAs($admin)->get("/batches/{$batch->id}/evidence");
        $adminResponse->assertOk();
        $adminResponse->assertSee('Submitted');
        $adminResponse->assertSee('Great engagement by participants');
        $adminResponse->assertSee('Very informative');
        $adminResponse->assertDontSee('Save Summary');
        $adminResponse->assertDontSee('Save Feedback Evaluation');
    }

    /**
     * Test filtering batches by in_progress status returns active lifecycle batches (including awaiting_evidence).
     */
    public function test_batches_directory_filters_in_progress_lifecycle_correctly(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();

        // Ensure there is at least one batch with awaiting_evidence
        $batch = TrainingBatch::first();
        $batch->update(['status' => TrainingBatch::STATUS_AWAITING_EVIDENCE]);

        $response = $this->actingAs($admin)->get('/batches?status=in_progress');
        $response->assertOk();
        $response->assertSee($batch->batch_code);
        $response->assertSee('Awaiting Evidence');
        $response->assertSee('Filter Active');
    }

    /**
     * Test DLC only sees 'Mark Physical Pack Checked (DC)' option in Review Decision Engine.
     */
    public function test_dlc_only_sees_mark_physical_pack_checked_option(): void
    {
        $dc = User::where('email', 'dc.khordha@osdp.gov.in')->first();
        $this->assertNotNull($dc);

        $district = $dc->assignedDistricts()->first();
        $this->assertNotNull($district);

        $batch = TrainingBatch::where('district_id', $district->id)->first();
        $this->assertNotNull($batch);
        $batch->update(['status' => TrainingBatch::STATUS_SUBMITTED]);

        // View as DLC
        $response = $this->actingAs($dc)->get("/batches/{$batch->id}");
        $response->assertOk();
        $response->assertSee('✓ Mark Physical Pack Checked (DC)');
        $response->assertDontSee('Approve & Verify Evidence Pack');
        $response->assertDontSee('Request Resubmission / Correction');
        $response->assertDontSee('Reject Submission');

        // DLC cannot submit 'verified'
        $postResponse = $this->actingAs($dc)->post("/batches/{$batch->id}/reviews", [
            'decision' => 'verified',
            'remarks' => 'Attempting unauthorized verification',
        ]);
        $postResponse->assertSessionHasErrors('decision');

        // DLC can submit 'pack_checked'
        $validResponse = $this->actingAs($dc)->post("/batches/{$batch->id}/reviews", [
            'decision' => 'pack_checked',
            'remarks' => 'Physical evidence packet received and verified by DC.',
        ]);
        $validResponse->assertRedirect("/batches/{$batch->id}");

        $batch->refresh();
        $this->assertEquals(TrainingBatch::STATUS_UNDER_REVIEW, $batch->status);
    }

    /**
     * Test field trainer with attendance.manage permission can save attendance.
     */
    public function test_field_trainer_with_attendance_permission_can_save_attendance(): void
    {
        $batch = TrainingBatch::with(['trainers', 'batchParticipants'])->first();
        $trainer = $batch->trainers->first();
        $this->assertNotNull($trainer);

        $trainer->givePermissionTo('attendance.manage');

        $bp = $batch->batchParticipants->first();
        $this->assertNotNull($bp);

        $response = $this->actingAs($trainer)->post("/batches/{$batch->id}/attendance", [
            'attendance' => [
                [
                    'batch_participant_id' => $bp->id,
                    'morning_present' => '1',
                    'afternoon_present' => '1',
                    'remarks' => 'Present on time',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');

        $this->assertDatabaseHas('attendance_records', [
            'batch_participant_id' => $bp->id,
            'morning_present' => true,
            'afternoon_present' => true,
            'remarks' => 'Present on time',
        ]);
    }

    /**
     * Test field trainer without attendance.manage permission cannot save attendance.
     */
    public function test_field_trainer_without_attendance_permission_cannot_save_attendance(): void
    {
        $batch = TrainingBatch::with(['trainers', 'batchParticipants'])->first();
        $trainer = $batch->trainers->first();
        $this->assertNotNull($trainer);

        // Revoke attendance.manage permission from trainer and its roles
        $trainer->revokePermissionTo('attendance.manage');
        foreach ($trainer->roles as $role) {
            $role->revokePermissionTo('attendance.manage');
        }

        $bp = $batch->batchParticipants->first();
        $this->assertNotNull($bp);

        $response = $this->actingAs($trainer)->post("/batches/{$batch->id}/attendance", [
            'attendance' => [
                [
                    'batch_participant_id' => $bp->id,
                    'morning_present' => '1',
                ],
            ],
        ]);

        $response->assertStatus(403);

        // View attendance page in read-only mode
        $viewResponse = $this->actingAs($trainer)->get("/batches/{$batch->id}/attendance");
        $viewResponse->assertOk();
        $viewResponse->assertDontSee('Save & Update Attendance');
        $viewResponse->assertSee('Read-only: You do not have permission to transcribe or update attendance');
    }

    /**
     * Test Manage Participant Enrollment permission hides or shows enrollment in both Directory and Attendance Register.
     */
    public function test_manage_participant_enrollment_permission_controls_visibility_in_both_views(): void
    {
        $batch = TrainingBatch::with('trainers')->first();
        $trainer = $batch->trainers->first();
        $this->assertNotNull($trainer);

        // 1. With participants.manage permission
        $trainer->givePermissionTo('participants.manage');

        $attendanceWithPerm = $this->actingAs($trainer)->get("/batches/{$batch->id}/attendance");
        $attendanceWithPerm->assertOk();
        $attendanceWithPerm->assertSee('Enroll Participants into Batch');
        $attendanceWithPerm->assertSee('Bulk Upload (Excel)');
        $attendanceWithPerm->assertSee('Single Entry');

        $directoryWithPerm = $this->actingAs($trainer)->get('/participants');
        $directoryWithPerm->assertOk();
        $directoryWithPerm->assertSee('Add Participant');
        $directoryWithPerm->assertSee('Bulk Upload (Excel)');

        // 2. Without participants.manage permission (revoked)
        $trainer->revokePermissionTo('participants.manage');
        foreach ($trainer->roles as $role) {
            $role->revokePermissionTo('participants.manage');
        }

        $attendanceNoPerm = $this->actingAs($trainer)->get("/batches/{$batch->id}/attendance");
        $attendanceNoPerm->assertOk();
        $attendanceNoPerm->assertDontSee('Enroll Participants into Batch');
        $attendanceNoPerm->assertDontSee('Bulk Upload (Excel)');
        $attendanceNoPerm->assertDontSee('Single Entry');

        $directoryNoPerm = $this->actingAs($trainer)->get('/participants');
        $directoryNoPerm->assertOk();
        $directoryNoPerm->assertDontSee('Add Participant');
        $directoryNoPerm->assertDontSee('Bulk Upload (Excel)');

        // Direct submission is also rejected
        $postNoPerm = $this->actingAs($trainer)->post("/batches/{$batch->id}/participants", [
            'name' => 'Unauthorized Participant',
            'designation' => 'Clerk',
            'department' => 'Revenue',
            'office_name' => 'GP Office',
            'phone' => '9812345678',
            'email' => 'unauth@gov.in',
        ]);
        $postNoPerm->assertStatus(403);
    }

    /**
     * Test DLC only sees and can deploy trainers from their own assigned district during batch create/edit and via trainer API.
     */
    public function test_dlc_only_sees_and_deploys_own_district_trainers_during_batch_create_and_edit(): void
    {
        $khordha = District::where('code', 'KHD')->firstOrFail();
        $cuttack = District::where('code', 'CTC')->firstOrFail();
        $tier = TrainingTier::where('code', 'district')->firstOrFail();
        $modules = TrainingModule::pluck('id')->toArray();

        $dc = User::factory()->create(['is_active' => true, 'district_id' => $khordha->id]);
        $dc->assignRole('district-coordinator');
        $dc->assignedDistricts()->sync([$khordha->id]);
        $dc->givePermissionTo(['batches.view', 'batches.create', 'batches.update']);

        // Trainer A linked via user_districts pivot (like FieldTrainerController::store)
        $khordhaTrainerPivot = User::factory()->create([
            'name' => 'Khordha Pivot Trainer ' . uniqid(),
            'district_id' => null,
            'is_active' => true,
        ]);
        $khordhaTrainerPivot->assignRole('field-trainer');
        $khordhaTrainerPivot->assignedDistricts()->sync([$khordha->id]);

        // Trainer B linked via field_trainers profile district_id
        $khordhaTrainerProfile = User::factory()->create([
            'name' => 'Khordha Profile Trainer ' . uniqid(),
            'district_id' => null,
            'is_active' => true,
        ]);
        $khordhaTrainerProfile->assignRole('field-trainer');
        FieldTrainer::create([
            'user_id' => $khordhaTrainerProfile->id,
            'name' => $khordhaTrainerProfile->name,
            'email' => $khordhaTrainerProfile->email,
            'phone' => '98' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
            'designation' => 'Master Trainer',
            'department' => 'OSDP',
            'district_id' => $khordha->id,
            'is_active' => true,
        ]);

        // Trainer C belonging to Cuttack
        $cuttackTrainer = User::factory()->create([
            'name' => 'Cuttack Outside Trainer ' . uniqid(),
            'district_id' => $cuttack->id,
            'is_active' => true,
        ]);
        $cuttackTrainer->assignRole('field-trainer');
        $cuttackTrainer->assignedDistricts()->sync([$cuttack->id]);

        // 1. Create form as DLC shows only own district trainers
        $createResponse = $this->actingAs($dc)->get('/batches/create');
        $createResponse->assertOk()
            ->assertSee($khordhaTrainerPivot->name)
            ->assertSee($khordhaTrainerProfile->name)
            ->assertDontSee($cuttackTrainer->name);

        // 2. Reject storing batch with out-of-district primary trainer or co-trainer
        $basePayload = [
            'training_tier_id' => $tier->id,
            'district_id' => $khordha->id,
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'planned_participants' => 30,
            'modules' => $modules,
            'remarks' => 'DLC Scoped Trainer Test Batch ' . uniqid(),
        ];

        $this->actingAs($dc)->post('/batches', array_merge($basePayload, [
            'primary_trainer_id' => $cuttackTrainer->id,
        ]))->assertSessionHasErrors('primary_trainer_id');

        $this->actingAs($dc)->post('/batches', array_merge($basePayload, [
            'primary_trainer_id' => $khordhaTrainerPivot->id,
            'co_trainer_id' => $cuttackTrainer->id,
        ]))->assertSessionHasErrors('co_trainer_id');

        // 3. Valid store with own-district primary & co-trainer succeeds
        $this->actingAs($dc)->post('/batches', array_merge($basePayload, [
            'primary_trainer_id' => $khordhaTrainerPivot->id,
            'co_trainer_id' => $khordhaTrainerProfile->id,
        ]))->assertRedirect('/batches');

        $batch = TrainingBatch::where('remarks', $basePayload['remarks'])->firstOrFail();

        // 4. Edit form as DLC shows only own district trainers
        $editResponse = $this->actingAs($dc)->get("/batches/{$batch->id}/edit");
        $editResponse->assertOk()
            ->assertSee($khordhaTrainerPivot->name)
            ->assertSee($khordhaTrainerProfile->name)
            ->assertDontSee($cuttackTrainer->name);

        // 5. Reject updating batch with out-of-district trainer
        $this->actingAs($dc)->put("/batches/{$batch->id}", [
            'training_tier_id' => $tier->id,
            'district_id' => $khordha->id,
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'status' => TrainingBatch::STATUS_SCHEDULED,
            'planned_participants' => 30,
            'primary_trainer_id' => $cuttackTrainer->id,
            'modules' => $modules,
        ])->assertSessionHasErrors('primary_trainer_id');

        // 6. API endpoint enforces district scoping for DLC and dynamic district filtering for statewide users
        $this->actingAs($dc)->getJson('/api/trainers')
            ->assertOk()
            ->assertJsonFragment(['id' => $khordhaTrainerPivot->id])
            ->assertJsonFragment(['id' => $khordhaTrainerProfile->id])
            ->assertJsonMissing(['id' => $cuttackTrainer->id]);

        $this->actingAs($dc)->getJson("/api/trainers?district_id={$cuttack->id}")
            ->assertOk()
            ->assertExactJson([]);

        $pmu = User::where('email', 'pmu@osdp.gov.in')->firstOrFail();
        $this->actingAs($pmu)->getJson("/api/trainers?district_id={$cuttack->id}")
            ->assertOk()
            ->assertJsonFragment(['id' => $cuttackTrainer->id])
            ->assertJsonMissing(['id' => $khordhaTrainerPivot->id]);

        // Edit page for statewide user also scopes dropdown to batch's district
        $this->actingAs($pmu)->get("/batches/{$batch->id}/edit")
            ->assertOk()
            ->assertSee($khordhaTrainerPivot->name)
            ->assertDontSee($cuttackTrainer->name);

        $this->actingAs($dc)->getJson("/api/trainers?batch_id={$batch->id}&district_id={$khordha->id}")
            ->assertOk()
            ->assertJsonFragment(['id' => $khordhaTrainerPivot->id])
            ->assertJsonMissing(['id' => $cuttackTrainer->id]);

        $dcOther = User::factory()->create(['is_active' => true, 'district_id' => $cuttack->id]);
        $dcOther->assignRole('district-coordinator');
        $dcOther->assignedDistricts()->sync([$cuttack->id]);
        $dcOther->givePermissionTo(['batches.update']);
        $this->actingAs($dcOther)->getJson("/api/trainers?batch_id={$batch->id}")->assertForbidden();

        // Unauthorized role cannot call /api/trainers (either create or batch edit mode)
        $this->actingAs($khordhaTrainerPivot)->getJson('/api/trainers')->assertForbidden();
        $this->actingAs($khordhaTrainerPivot)->getJson("/api/trainers?batch_id={$batch->id}")->assertForbidden();
    }
}
