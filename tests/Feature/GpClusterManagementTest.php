<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Block;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterMember;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Models\TrainingBatch;
use App\Models\TrainingModule;
use App\Models\TrainingPlan;
use App\Models\TrainingTier;
use App\Models\User;
use App\Services\GpClusterReportService;
use App\Services\GpClusterTargetImportService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GpClusterManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $pmuUser;
    protected District $angul;
    protected District $khordha;
    protected District $deogarh;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (GpClusterTarget::count() === 0) {
            app(GpClusterTargetImportService::class)->importFromExcel(
                database_path('seeders/data/OSDP_District_wise_Training_Batches.xlsx')
            );
        }

        $this->angul = District::where('code', 'ANG')->firstOrFail();
        $this->khordha = District::where('code', 'KHD')->firstOrFail();
        $this->deogarh = District::where('code', 'DEG')->firstOrFail();

        $this->superAdmin = User::factory()->create(['is_active' => true]);
        $this->superAdmin->assignRole('super-admin');

        $this->pmuUser = User::factory()->create(['is_active' => true]);
        $this->pmuUser->assignRole('pmu');
    }

    protected function getUnassignedGps(District $district, int $count): \Illuminate\Support\Collection
    {
        $gps = GramPanchayat::forDistrict($district->id)
            ->where('gram_panchayats.is_active', true)
            ->whereDoesntHave('activeClusterAssignment')
            ->orderBy('gram_panchayats.block_id')
            ->orderBy('gram_panchayats.id')
            ->limit($count)
            ->get();

        $this->assertCount($count, $gps, "Expected at least {$count} unassigned GPs in {$district->name}");

        return $gps;
    }

    public function test_excel_targets_are_imported_with_exact_statewide_benchmarks(): void
    {
        $this->assertEquals(30, GpClusterTarget::count());
        $this->assertEquals(1581, (int) GpClusterTarget::sum('target_4gp_clusters'));
        $this->assertEquals(94, (int) GpClusterTarget::sum('target_5gp_clusters'));
        $this->assertEquals(1675, (int) GpClusterTarget::sum('total_target_clusters'));
        $this->assertEquals(60, (int) GpClusterTarget::sum('district_level_batches'));
        $this->assertEquals(314, (int) GpClusterTarget::sum('block_level_batches'));

        // Angul target from attached Excel (52 x 4-GP + 4 x 5-GP = 56)
        $angulTarget = GpClusterTarget::where('district_id', $this->angul->id)->firstOrFail();
        $this->assertEquals(52, $angulTarget->target_4gp_clusters);
        $this->assertEquals(4, $angulTarget->target_5gp_clusters);
        $this->assertEquals(56, $angulTarget->total_target_clusters);
    }

    public function test_create_4gp_cluster_even_across_blocks_generates_code_and_16_participants(): void
    {
        // Pick GPs potentially from multiple blocks within Khordha (cross-block allowed within same district)
        $gps = GramPanchayat::forDistrict($this->khordha->id)
            ->where('gram_panchayats.is_active', true)
            ->whereDoesntHave('activeClusterAssignment')
            ->orderBy('id')
            ->limit(4)
            ->get();
        $gpIds = $gps->pluck('id')->toArray();

        $response = $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Khordha Pilot 4-GP Cluster',
            'description' => 'Testing cross-block 4-GP formation',
            'status' => GpCluster::STATUS_ACTIVE,
            'gram_panchayat_ids' => $gpIds,
        ]);

        $response->assertRedirect();
        $cluster = GpCluster::where('cluster_name', 'Khordha Pilot 4-GP Cluster')->firstOrFail();

        $this->assertStringStartsWith('CLUS-KHD-4G-', $cluster->cluster_code);
        $this->assertEquals(4, $cluster->required_gp_count);
        $this->assertEquals(16, $cluster->expected_participants);
        $this->assertCount(4, $cluster->activeMembers);

        foreach ($cluster->activeMembers as $member) {
            $this->assertEquals(4, $member->participant_allocation);
            $this->assertEquals($member->gram_panchayat_id, $member->active_gram_panchayat_id);
        }

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'gp_cluster_created',
            'auditable_type' => GpCluster::class,
            'auditable_id' => $cluster->id,
        ]);
    }

    public function test_create_5gp_cluster_and_update_configurable_participant_allocation(): void
    {
        $gpIds = $this->getUnassignedGps($this->khordha, 5)->pluck('id')->toArray();

        $response = $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_5GP,
            'cluster_name' => 'Khordha 5-GP Cluster One',
            'status' => GpCluster::STATUS_ACTIVE,
            'gram_panchayat_ids' => $gpIds,
        ]);

        $response->assertRedirect();
        $cluster = GpCluster::where('cluster_name', 'Khordha 5-GP Cluster One')->firstOrFail();
        $this->assertStringStartsWith('CLUS-KHD-5G-', $cluster->cluster_code);
        $this->assertEquals(5, $cluster->activeMembers()->count());
        $this->assertEquals(16, (int) $cluster->activeMembers()->sum('participant_allocation'));

        // Default allocation [4,3,3,3,3]
        $members = $cluster->activeMembers()->orderBy('sequence_order')->get();
        $this->assertEquals([4, 3, 3, 3, 3], $members->pluck('participant_allocation')->toArray());

        // Custom valid allocation totaling 16: [5, 4, 3, 2, 2]
        $validMap = [
            $members[0]->id => 5,
            $members[1]->id => 4,
            $members[2]->id => 3,
            $members[3]->id => 2,
            $members[4]->id => 2,
        ];

        $this->actingAs($this->superAdmin)
            ->put(route('gp-clusters.allocations.update', $cluster), ['allocations' => $validMap])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertEquals([5, 4, 3, 2, 2], $cluster->activeMembers()->orderBy('sequence_order')->pluck('participant_allocation')->toArray());

        // Reject invalid sum (5+4+3+3+3 = 18 != 16)
        $invalidMap = [
            $members[0]->id => 5,
            $members[1]->id => 4,
            $members[2]->id => 3,
            $members[3]->id => 3,
            $members[4]->id => 3,
        ];

        $this->actingAs($this->superAdmin)
            ->put(route('gp-clusters.allocations.update', $cluster), ['allocations' => $invalidMap])
            ->assertSessionHasErrors(['allocations']);
    }

    public function test_validation_rejects_wrong_gp_count_duplicates_inactive_and_other_district_gps(): void
    {
        $khdGps = $this->getUnassignedGps($this->khordha, 5)->pluck('id')->toArray();
        $angGps = $this->getUnassignedGps($this->angul, 2)->pluck('id')->toArray();

        // 3 GPs for 4_gp
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_4GP,
                'cluster_name' => 'Invalid 3 GP',
                'gram_panchayat_ids' => array_slice($khdGps, 0, 3),
            ])
            ->assertSessionHasErrors(['gram_panchayat_ids']);

        // 4 GPs for 5_gp
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_5GP,
                'cluster_name' => 'Invalid 4 GP for 5GP',
                'gram_panchayat_ids' => array_slice($khdGps, 0, 4),
            ])
            ->assertSessionHasErrors(['gram_panchayat_ids']);

        // Duplicate GP in selection
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_4GP,
                'cluster_name' => 'Duplicate Selection',
                'gram_panchayat_ids' => [$khdGps[0], $khdGps[0], $khdGps[1], $khdGps[2]],
            ])
            ->assertSessionHasErrors(['gram_panchayat_ids']);

        // Cross-district GP (Khordha district + Angul GP)
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_4GP,
                'cluster_name' => 'Cross District Failure',
                'gram_panchayat_ids' => [$khdGps[0], $khdGps[1], $khdGps[2], $angGps[0]],
            ])
            ->assertSessionHasErrors(['gram_panchayat_ids']);

        // Inactive GP cannot be assigned
        GramPanchayat::where('id', $khdGps[3])->update(['is_active' => false]);
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_4GP,
                'cluster_name' => 'Inactive GP Failure',
                'gram_panchayat_ids' => [$khdGps[0], $khdGps[1], $khdGps[2], $khdGps[3]],
            ])
            ->assertSessionHasErrors(['gram_panchayat_ids']);
    }

    public function test_prevent_duplicate_active_gp_across_clusters_and_db_unique_constraint(): void
    {
        $gpIds = $this->getUnassignedGps($this->khordha, 7)->pluck('id')->toArray();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'First Active Cluster',
            'status' => GpCluster::STATUS_ACTIVE,
            'gram_panchayat_ids' => array_slice($gpIds, 0, 4),
        ])->assertRedirect();

        $cluster1 = GpCluster::where('cluster_name', 'First Active Cluster')->firstOrFail();

        // Attempt creating second cluster reusing $gpIds[0]
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Conflicting Cluster',
            'status' => GpCluster::STATUS_ACTIVE,
            'gram_panchayat_ids' => [$gpIds[0], $gpIds[4], $gpIds[5], $gpIds[6]],
        ])->assertSessionHasErrors(['gram_panchayat_ids']);

        $this->assertDatabaseMissing('gp_clusters', ['cluster_name' => 'Conflicting Cluster']);

        // Direct DB constraint check on uq_gp_cluster_active_gp
        $cluster2 = GpCluster::create([
            'cluster_code' => 'CLUS-TEST-UNIQUE',
            'cluster_name' => 'DB Constraint Test',
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'required_gp_count' => 4,
            'expected_participants' => 16,
            'generation_mode' => GpCluster::MODE_MANUAL,
            'status' => GpCluster::STATUS_ACTIVE,
        ]);

        $threwUniqueException = false;
        try {
            GpClusterMember::create([
                'gp_cluster_id' => $cluster2->id,
                'gram_panchayat_id' => $gpIds[0],
                'active_gram_panchayat_id' => $gpIds[0],
                'participant_allocation' => 4,
                'sequence_order' => 1,
                'is_active_assignment' => true,
            ]);
        } catch (QueryException $e) {
            $threwUniqueException = true;
        }

        $this->assertTrue($threwUniqueException, 'Expected DB unique constraint uq_gp_cluster_active_gp to reject duplicate active GP assignment.');
        $this->assertNotNull($cluster1->fresh());
    }

    public function test_prevent_exceeding_district_target_and_audit_target_configuration(): void
    {
        $target = GpClusterTarget::where('district_id', $this->deogarh->id)->firstOrFail();

        // Set Deogarh target to 1 x 4-GP and 0 x 5-GP via Config UI endpoint
        $this->actingAs($this->superAdmin)
            ->put(route('gp-clusters.config.update', $target), [
                'target_4gp_clusters' => 1,
                'target_5gp_clusters' => 0,
                'notes' => 'Adjusted for official verification',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertEquals(1, $target->fresh()->total_target_clusters);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'gp_cluster_target_updated',
            'auditable_id' => $target->id,
        ]);

        $dgrGps = $this->getUnassignedGps($this->deogarh, 8)->pluck('id')->toArray();

        // First cluster succeeds (1/1)
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->deogarh->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Deogarh Allowed 1',
            'gram_panchayat_ids' => array_slice($dgrGps, 0, 4),
        ])->assertRedirect();

        // Second cluster exceeds configured 4-GP limit
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->deogarh->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Deogarh Overflow 2',
            'gram_panchayat_ids' => array_slice($dgrGps, 4, 4),
        ])->assertSessionHasErrors(['cluster_type']);

        // Attempting to reduce target below existing active cluster count (0 < 1) must be blocked
        $this->actingAs($this->superAdmin)
            ->put(route('gp-clusters.config.update', $target), [
                'target_4gp_clusters' => 0,
                'target_5gp_clusters' => 0,
            ])
            ->assertSessionHasErrors(['target']);
    }

    public function test_remove_replace_gp_preserves_master_and_history_with_audit_trail(): void
    {
        $gps = $this->getUnassignedGps($this->khordha, 6)->pluck('id')->toArray();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'History Preserve Cluster',
            'gram_panchayat_ids' => array_slice($gps, 0, 4),
        ])->assertRedirect();

        $cluster = GpCluster::where('cluster_name', 'History Preserve Cluster')->firstOrFail();

        // Remove GP #1
        $this->actingAs($this->superAdmin)
            ->delete(route('gp-clusters.gps.remove', [$cluster, $gps[0]]), ['reason' => 'Re-aligning boundary'])
            ->assertSessionHasNoErrors();

        // Master GP must still exist & be active
        $this->assertDatabaseHas('gram_panchayats', ['id' => $gps[0], 'is_active' => true]);

        // Historical assignment row preserved with active_gram_panchayat_id = null
        $this->assertDatabaseHas('gp_cluster_members', [
            'gp_cluster_id' => $cluster->id,
            'gram_panchayat_id' => $gps[0],
            'active_gram_panchayat_id' => null,
            'is_active_assignment' => 0,
        ]);

        // Assign GP #5 into the open slot via GP Assignments controller endpoint
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.assignments.store'), [
                'gram_panchayat_id' => $gps[4],
                'gp_cluster_id' => $cluster->id,
                'action_mode' => 'fill_slot',
                'reason' => 'Filling open slot cleanly',
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(4, $cluster->activeMembers()->count());

        // Replace GP #2 with GP #6
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.gps.replace', $cluster), [
                'old_gram_panchayat_id' => $gps[1],
                'new_gram_panchayat_id' => $gps[5],
                'reason' => 'Proximity swap',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('gp_cluster_members', [
            'gp_cluster_id' => $cluster->id,
            'gram_panchayat_id' => $gps[1],
            'is_active_assignment' => 0,
        ]);
        $this->assertDatabaseHas('gp_cluster_members', [
            'gp_cluster_id' => $cluster->id,
            'gram_panchayat_id' => $gps[5],
            'active_gram_panchayat_id' => $gps[5],
            'is_active_assignment' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'gp_cluster_gp_replaced',
            'auditable_id' => $cluster->id,
        ]);
    }

    public function test_dependent_training_batch_blocks_deletion_removal_and_replacement(): void
    {
        $gps = $this->getUnassignedGps($this->khordha, 5)->pluck('id')->toArray();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Protected Cluster',
            'gram_panchayat_ids' => array_slice($gps, 0, 4),
        ])->assertRedirect();

        $cluster = GpCluster::where('cluster_name', 'Protected Cluster')->firstOrFail();

        $plan = TrainingPlan::first() ?? TrainingPlan::create([
            'title' => 'Test Plan',
            'financial_year' => '2026-2027',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(6)->toDateString(),
        ]);
        $tier = TrainingTier::first();
        $this->assertNotNull($tier);

        $batch = TrainingBatch::create([
            'batch_code' => 'BATCH-GP-SAFE-999',
            'training_plan_id' => $plan->id,
            'training_tier_id' => $tier->id,
            'district_id' => $this->khordha->id,
            'scheduled_date' => now()->addDays(5)->toDateString(),
            'status' => 'scheduled',
            'planned_participants' => 16,
            'created_by' => $this->superAdmin->id,
        ]);

        DB::table('batch_gram_panchayats')->insert([
            'training_batch_id' => $batch->id,
            'gram_panchayat_id' => $gps[0],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($cluster->fresh()->hasDependentTrainingRecords());

        // Block delete
        $this->actingAs($this->superAdmin)
            ->delete(route('gp-clusters.destroy', $cluster))
            ->assertSessionHasErrors(['cluster']);
        $this->assertDatabaseHas('gp_clusters', ['id' => $cluster->id, 'deleted_at' => null]);

        // Block GP remove
        $this->actingAs($this->superAdmin)
            ->delete(route('gp-clusters.gps.remove', [$cluster, $gps[0]]))
            ->assertSessionHasErrors(['gram_panchayat_id']);

        // Block GP replace
        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.gps.replace', $cluster), [
                'old_gram_panchayat_id' => $gps[0],
                'new_gram_panchayat_id' => $gps[4],
            ])
            ->assertSessionHasErrors(['new_gram_panchayat_id']);
    }

    public function test_dashboard_and_assignment_kpis_reflect_dynamic_cluster_changes(): void
    {
        $gpIds = $this->getUnassignedGps($this->khordha, 4)->pluck('id')->toArray();

        $beforeAssigned = GpClusterMember::whereNotNull('active_gram_panchayat_id')->count();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Dashboard Dynamic KPI Cluster',
            'gram_panchayat_ids' => $gpIds,
        ])->assertRedirect();

        $afterAssigned = GpClusterMember::whereNotNull('active_gram_panchayat_id')->count();
        $this->assertEquals($beforeAssigned + 4, $afterAssigned);

        $this->actingAs($this->superAdmin)
            ->get(route('gp-clusters.dashboard', ['district_id' => $this->khordha->id]))
            ->assertStatus(200)
            ->assertSee('GP Cluster')
            ->assertSee($this->khordha->name);

        $this->actingAs($this->superAdmin)
            ->get(route('gp-clusters.assignments', ['district_id' => $this->khordha->id, 'assignment_status' => 'assigned']))
            ->assertStatus(200)
            ->assertSee('Dashboard Dynamic KPI Cluster');
    }

    public function test_role_based_access_control_and_district_scoping(): void
    {
        $dcRole = Role::findByName('district-coordinator');
        $dcRole->givePermissionTo(['gp-clusters.view', 'gp-clusters.manage']);
        if ($dcRole->hasPermissionTo('gp-clusters.configure')) {
            $dcRole->revokePermissionTo('gp-clusters.configure');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $dcKhordha = User::factory()->create([
            'is_active' => true,
            'district_id' => $this->khordha->id,
        ]);
        $dcKhordha->assignRole('district-coordinator');
        $dcKhordha->assignedDistricts()->sync([$this->khordha->id]);

        $ocacUser = User::factory()->create(['is_active' => true]);
        $ocacUser->assignRole('ocac');

        $trainerUser = User::factory()->create([
            'is_active' => true,
            'district_id' => $this->khordha->id,
        ]);
        $trainerUser->assignRole('field-trainer');

        // Create an Angul cluster via Super Admin
        $angGps = $this->getUnassignedGps($this->angul, 4)->pluck('id')->toArray();
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->angul->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Angul Scoped Cluster',
            'gram_panchayat_ids' => $angGps,
        ])->assertRedirect();
        $angCluster = GpCluster::where('cluster_name', 'Angul Scoped Cluster')->firstOrFail();

        // Khordha DC CAN create in Khordha
        $khdGps = $this->getUnassignedGps($this->khordha, 4)->pluck('id')->toArray();
        $this->actingAs($dcKhordha)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'DC Allowed Cluster',
            'gram_panchayat_ids' => $khdGps,
        ])->assertRedirect();

        // Khordha DC CANNOT create in Angul, CANNOT view Angul cluster, CANNOT access config
        $angGps2 = $this->getUnassignedGps($this->angul, 4)->pluck('id')->toArray();
        $this->actingAs($dcKhordha)->post(route('gp-clusters.store'), [
            'district_id' => $this->angul->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'DC Forbidden District',
            'gram_panchayat_ids' => $angGps2,
        ])->assertStatus(403);

        $this->actingAs($dcKhordha)->get(route('gp-clusters.show', $angCluster))->assertStatus(403);
        $this->actingAs($dcKhordha)->get(route('gp-clusters.config'))->assertStatus(403);

        // OCAC & Field Trainer can view Dashboard/List, CANNOT create or configure
        foreach ([$ocacUser, $trainerUser] as $readOnlyUser) {
            $this->actingAs($readOnlyUser)->get(route('gp-clusters.dashboard'))->assertStatus(200);
            $this->actingAs($readOnlyUser)->get(route('gp-clusters.create'))->assertStatus(403);
            $this->actingAs($readOnlyUser)->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_4GP,
                'cluster_name' => 'Blocked ReadOnly Create',
                'gram_panchayat_ids' => $angGps2,
            ])->assertStatus(403);
            $this->actingAs($readOnlyUser)->get(route('gp-clusters.config'))->assertStatus(403);
        }

        // PMU CAN access configuration & clusters
        $this->actingAs($this->pmuUser)->get(route('gp-clusters.config'))->assertStatus(200);
    }

    public function test_auto_generation_preview_is_non_persistent_and_confirm_saves_transactionally(): void
    {
        $beforeClusters = GpCluster::where('district_id', $this->khordha->id)->count();
        $beforeMembers = GpClusterMember::count();

        $this->actingAs($this->superAdmin)
            ->get(route('gp-clusters.auto-generate'))
            ->assertStatus(200)
            ->assertSee('GPS');

        // Preview 2 x 4-GP + 1 x 5-GP = 13 GPs
        $previewResponse = $this->actingAs($this->superAdmin)->post(route('gp-clusters.auto-generate.preview'), [
            'district_id' => $this->khordha->id,
            'count_4gp' => 2,
            'count_5gp' => 1,
            'grouping_strategy' => GpCluster::MODE_AUTO_BLOCK_GROUPED,
            'alloc_5gp' => [4, 3, 3, 3, 3],
        ]);

        $previewResponse->assertStatus(200)
            ->assertViewHas('preview')
            ->assertSee('PROPOSED GROUPING PREVIEW (NOT YET SAVED)');

        // Confirm zero database writes occurred during preview
        $this->assertEquals($beforeClusters, GpCluster::where('district_id', $this->khordha->id)->count());
        $this->assertEquals($beforeMembers, GpClusterMember::count());

        // Inspect proposed clusters and modify a cluster name before confirming
        $preview = $previewResponse->viewData('preview');
        $this->assertEquals(13, $preview['required_gps']);
        $this->assertCount(3, $preview['clusters']);

        $payloadClusters = [];
        foreach ($preview['clusters'] as $i => $c) {
            $payloadClusters[] = [
                'cluster_code' => $c['cluster_code'],
                'cluster_name' => $i === 0 ? 'Edited Auto Proposed Cluster Alpha' : $c['cluster_name'],
                'cluster_type' => $c['cluster_type'],
                'gps' => array_map(fn($g) => [
                    'gram_panchayat_id' => $g['gram_panchayat_id'],
                    'participant_allocation' => $g['participant_allocation'],
                ], $c['gps']),
            ];
        }

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.auto-generate.confirm'), [
            'district_id' => $this->khordha->id,
            'grouping_strategy' => GpCluster::MODE_AUTO_BLOCK_GROUPED,
            'clusters' => $payloadClusters,
        ])->assertRedirect();

        $this->assertEquals($beforeClusters + 3, GpCluster::where('district_id', $this->khordha->id)->count());
        $this->assertEquals($beforeMembers + 13, GpClusterMember::count());
        $this->assertDatabaseHas('gp_clusters', [
            'district_id' => $this->khordha->id,
            'cluster_name' => 'Edited Auto Proposed Cluster Alpha',
            'generation_mode' => GpCluster::MODE_AUTO_BLOCK_GROUPED,
        ]);

        // Preview requesting absurd target exceeding district quota must fail validation cleanly
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.auto-generate.preview'), [
            'district_id' => $this->khordha->id,
            'count_4gp' => 450,
            'count_5gp' => 0,
            'grouping_strategy' => GpCluster::MODE_AUTO_BLOCK_GROUPED,
        ])->assertSessionHasErrors(['count_4gp']);
    }

    public function test_all_seven_reports_and_excel_csv_exports_work(): void
    {
        $gpIds = $this->getUnassignedGps($this->khordha, 4)->pluck('id')->toArray();
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Report Export Sample Cluster',
            'gram_panchayat_ids' => $gpIds,
        ])->assertRedirect();

        foreach (array_keys(GpClusterReportService::REPORT_TYPES) as $reportKey) {
            $this->actingAs($this->superAdmin)
                ->get(route('gp-clusters.reports', ['type' => $reportKey, 'district_id' => $this->khordha->id]))
                ->assertStatus(200);
        }

        $excelResponse = $this->actingAs($this->superAdmin)
            ->get(route('gp-clusters.reports.export.excel', ['type' => 'district_wise']));
        $excelResponse->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $excelResponse->headers->get('content-type')
        );

        $csvResponse = $this->actingAs($this->superAdmin)
            ->get(route('gp-clusters.reports.export.csv', ['type' => 'clusters_4gp']));
        $csvResponse->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('content-type'));
    }

    public function test_all_gp_cluster_ui_pages_update_toggle_and_safe_delete_work(): void
    {
        $gpIds = $this->getUnassignedGps($this->khordha, 5)->pluck('id')->toArray();

        $this->actingAs($this->superAdmin)
            ->post(route('gp-clusters.store'), [
                'district_id' => $this->khordha->id,
                'cluster_type' => GpCluster::TYPE_5GP,
                'cluster_name' => 'UI Render Check 5-GP Cluster',
                'gram_panchayat_ids' => $gpIds,
            ])->assertRedirect();

        $cluster = GpCluster::where('cluster_name', 'UI Render Check 5-GP Cluster')->firstOrFail();

        // Render all core module pages
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.dashboard'))->assertStatus(200);
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.create'))
            ->assertStatus(200)
            ->assertDontSee('Cluster Coordinator (Optional)');
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.index'))->assertStatus(200)->assertSee($cluster->cluster_code);
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.show', $cluster))->assertStatus(200)->assertSee('Save Allocations');
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.edit', $cluster))->assertStatus(200);
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.assignments'))->assertStatus(200);
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.config'))->assertStatus(200);
        $this->actingAs($this->superAdmin)->get(route('gp-clusters.api.district-gps', $this->khordha))->assertStatus(200)->assertJsonStructure(['district', 'suggested_codes', 'stats', 'blocks', 'gps']);

        // Edit metadata
        $this->actingAs($this->superAdmin)->put(route('gp-clusters.update', $cluster), [
            'cluster_name' => 'UI Render Updated Cluster',
            'status' => GpCluster::STATUS_ACTIVE,
            'description' => 'Updated operational notes',
        ])->assertRedirect(route('gp-clusters.show', $cluster));

        $this->assertDatabaseHas('gp_clusters', ['id' => $cluster->id, 'cluster_name' => 'UI Render Updated Cluster']);

        // Deactivate -> frees active GP slot, then reactivate
        $this->actingAs($this->superAdmin)->post(route('gp-clusters.toggle-status', $cluster))->assertRedirect();
        $this->assertEquals(GpCluster::STATUS_INACTIVE, $cluster->fresh()->status);
        $this->assertEquals(0, $cluster->members()->whereNotNull('active_gram_panchayat_id')->count());

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.toggle-status', $cluster))->assertRedirect();
        $this->assertEquals(GpCluster::STATUS_ACTIVE, $cluster->fresh()->status);
        $this->assertEquals(5, $cluster->members()->whereNotNull('active_gram_panchayat_id')->count());

        // Safe delete when no dependent batches exist
        $this->actingAs($this->superAdmin)->delete(route('gp-clusters.destroy', $cluster))
            ->assertRedirect(route('gp-clusters.index'));

        $this->assertSoftDeleted('gp_clusters', ['id' => $cluster->id]);
        $this->assertEquals(0, GpClusterMember::where('gp_cluster_id', $cluster->id)->whereNotNull('active_gram_panchayat_id')->count());
    }

    public function test_batch_create_and_edit_with_gp_tier_uses_created_clusters_without_block_and_shows_view_only_gps(): void
    {
        $gpTier = TrainingTier::where('code', 'gram_panchayat')->firstOrFail();
        $blockTier = TrainingTier::where('code', 'block')->firstOrFail();
        $trainer = User::role('field-trainer')->where('is_active', true)->firstOrFail();
        $modules = TrainingModule::pluck('id')->toArray();
        $khdBlock = Block::where('district_id', $this->khordha->id)->where('is_active', true)->firstOrFail();

        // 1. Create batch UI contains gp_cluster_id selector and empty alert markup, and does NOT render editable cluster_gps[] checkboxes
        $createView = $this->actingAs($this->superAdmin)->get(route('batches.create'));
        $createView->assertStatus(200)
            ->assertSee('id="gp_cluster_id"', false)
            ->assertSee('No GP Cluster Created Yet')
            ->assertDontSee('name="cluster_gps[]"', false);

        // 2. Submitting GP tier batch in a district with NO created clusters fails with "create a GP Cluster first" message
        $this->actingAs($this->superAdmin)->post(route('batches.store'), [
            'training_tier_id' => $gpTier->id,
            'district_id' => $this->angul->id,
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'planned_participants' => 16,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
        ])->assertSessionHasErrors(['gp_cluster_id']);

        // 3. Create 2 GP clusters in Khordha
        $khdGps = $this->getUnassignedGps($this->khordha, 8);
        $clusterAGpIds = $khdGps->slice(0, 4)->pluck('id')->values()->toArray();
        $clusterBGpIds = $khdGps->slice(4, 4)->pluck('id')->values()->toArray();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Batch Linked Cluster A',
            'gram_panchayat_ids' => $clusterAGpIds,
        ])->assertRedirect();

        $this->actingAs($this->superAdmin)->post(route('gp-clusters.store'), [
            'district_id' => $this->khordha->id,
            'cluster_type' => GpCluster::TYPE_4GP,
            'cluster_name' => 'Batch Linked Cluster B',
            'gram_panchayat_ids' => $clusterBGpIds,
        ])->assertRedirect();

        $clusterA = GpCluster::where('cluster_name', 'Batch Linked Cluster A')->firstOrFail();
        $clusterB = GpCluster::where('cluster_name', 'Batch Linked Cluster B')->firstOrFail();

        // API returns created clusters with read-only assigned GPs
        $apiResp = $this->actingAs($this->superAdmin)
            ->get(route('api.districts.gp-clusters', $this->khordha))
            ->assertStatus(200);
        $apiData = $apiResp->json();
        $this->assertGreaterThanOrEqual(2, count($apiData));
        $apiClusterA = collect($apiData)->firstWhere('id', $clusterA->id);
        $this->assertCount(4, $apiClusterA['assigned_gps']);

        // 4. Reject cross-district cluster selection (Angul district + Khordha Cluster A)
        $this->actingAs($this->superAdmin)->post(route('batches.store'), [
            'training_tier_id' => $gpTier->id,
            'district_id' => $this->angul->id,
            'gp_cluster_id' => $clusterA->id,
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'planned_participants' => 16,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
        ])->assertSessionHasErrors(['gp_cluster_id']);

        // 5. Create GP-tier batch with Cluster A (even if stale block_id is sent, server strips block_id to null)
        $this->actingAs($this->superAdmin)->post(route('batches.store'), [
            'training_tier_id' => $gpTier->id,
            'district_id' => $this->khordha->id,
            'block_id' => $khdBlock->id,
            'gp_cluster_id' => $clusterA->id,
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'planned_participants' => 16,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
            'remarks' => 'GP Tier Cluster Batch Verification',
        ])->assertRedirect(route('batches.index'));

        $batch = TrainingBatch::where('remarks', 'GP Tier Cluster Batch Verification')->firstOrFail();
        $this->assertEquals($clusterA->id, $batch->gp_cluster_id);
        $this->assertNull($batch->block_id);
        $this->assertEqualsCanonicalizing($clusterAGpIds, $batch->clusterGps()->pluck('gram_panchayats.id')->toArray());

        // 6. Batch show page renders Cluster A and its assigned GPs read-only
        $this->actingAs($this->superAdmin)->get(route('batches.show', $batch))
            ->assertStatus(200)
            ->assertSee($clusterA->cluster_code)
            ->assertSee('View Only');

        // 7. Edit batch page hides Block selection, disables block_id, and preselects Cluster A with no GP checkboxes
        $editView = $this->actingAs($this->superAdmin)->get(route('batches.edit', $batch));
        $editView->assertStatus(200)
            ->assertSee('id="block_field_container" class="hidden"', false)
            ->assertSee('id="block_id" name="block_id" disabled', false)
            ->assertSee($clusterA->cluster_code)
            ->assertDontSee('name="cluster_gps[]"', false);

        // 8. Update batch to Cluster B
        $this->actingAs($this->superAdmin)->put(route('batches.update', $batch), [
            'training_tier_id' => $gpTier->id,
            'district_id' => $this->khordha->id,
            'gp_cluster_id' => $clusterB->id,
            'scheduled_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'planned_participants' => 16,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
        ])->assertRedirect(route('batches.show', $batch));

        $batch->refresh();
        $this->assertEquals($clusterB->id, $batch->gp_cluster_id);
        $this->assertNull($batch->block_id);
        $this->assertEqualsCanonicalizing($clusterBGpIds, $batch->clusterGps()->pluck('gram_panchayats.id')->toArray());
        $this->assertTrue($clusterB->fresh()->hasDependentTrainingRecords());

        // 9. Switching back to Block tier clears gp_cluster_id and detaches cluster GPs
        $this->actingAs($this->superAdmin)->put(route('batches.update', $batch), [
            'training_tier_id' => $blockTier->id,
            'district_id' => $this->khordha->id,
            'block_id' => $khdBlock->id,
            'scheduled_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '17:00',
            'status' => 'scheduled',
            'planned_participants' => 25,
            'primary_trainer_id' => $trainer->id,
            'modules' => $modules,
        ])->assertRedirect(route('batches.show', $batch));

        $batch->refresh();
        $this->assertNull($batch->gp_cluster_id);
        $this->assertEquals($khdBlock->id, $batch->block_id);
        $this->assertCount(0, $batch->clusterGps);
    }

    public function test_district_scoped_user_with_configure_permission_only_sees_and_edits_own_district_configuration(): void
    {
        $dcRole = Role::findByName('district-coordinator');
        if (!$dcRole->hasPermissionTo('gp-clusters.configure')) {
            $dcRole->givePermissionTo('gp-clusters.configure');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        $dcKhordha = User::factory()->create([
            'is_active' => true,
            'district_id' => $this->khordha->id,
        ]);
        $dcKhordha->assignRole('district-coordinator');
        $dcKhordha->assignedDistricts()->sync([$this->khordha->id]);

        $khordhaTarget = GpClusterTarget::where('district_id', $this->khordha->id)->firstOrFail();
        $angulTarget = GpClusterTarget::where('district_id', $this->angul->id)->firstOrFail();

        // Configuration page shows only Khordha (never Angul / Balangir / statewide Excel sync)
        $response = $this->actingAs($dcKhordha)->get(route('gp-clusters.config'));
        $response->assertStatus(200)
            ->assertSee($this->khordha->name)
            ->assertDontSee($this->angul->name)
            ->assertDontSee('Balangir')
            ->assertDontSee('Import / Sync Excel');

        // Can update own district target
        $this->actingAs($dcKhordha)
            ->put(route('gp-clusters.config.update', $khordhaTarget), [
                'target_4gp_clusters' => $khordhaTarget->target_4gp_clusters,
                'target_5gp_clusters' => $khordhaTarget->target_5gp_clusters,
                'notes' => 'Own district note updated by DC',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('gp_cluster_targets', [
            'id' => $khordhaTarget->id,
            'notes' => 'Own district note updated by DC',
        ]);

        // Blocked 403 from updating another district's target or running statewide Excel import
        $this->actingAs($dcKhordha)
            ->put(route('gp-clusters.config.update', $angulTarget), [
                'target_4gp_clusters' => 10,
                'target_5gp_clusters' => 1,
            ])
            ->assertStatus(403);

        $this->actingAs($dcKhordha)
            ->post(route('gp-clusters.config.import'))
            ->assertStatus(403);
    }
}
