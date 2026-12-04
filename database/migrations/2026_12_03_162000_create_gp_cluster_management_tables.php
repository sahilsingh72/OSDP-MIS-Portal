<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. District-wise GP Cluster Configuration & Targets (imported from planning Excel, editable with audit trail)
        Schema::create('gp_cluster_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('district_id')->unique()->constrained('districts')->onDelete('cascade');
            $table->string('excel_district_name', 100)->nullable();
            $table->unsignedInteger('district_level_batches')->default(2);
            $table->unsignedInteger('block_level_batches')->default(0);
            $table->unsignedInteger('target_4gp_clusters')->default(0);
            $table->unsignedInteger('target_5gp_clusters')->default(0);
            $table->unsignedInteger('total_target_clusters')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('district_id');
        });

        // 2. GP Clusters Master Table
        Schema::create('gp_clusters', function (Blueprint $table) {
            $table->id();
            $table->string('cluster_code', 50)->unique();
            $table->string('cluster_name');
            $table->foreignId('district_id')->constrained('districts')->onDelete('restrict');
            $table->foreignId('primary_block_id')->nullable()->constrained('blocks')->nullOnDelete();
            $table->string('cluster_type', 10); // '4_gp' or '5_gp'
            $table->unsignedTinyInteger('required_gp_count'); // 4 or 5
            $table->unsignedTinyInteger('expected_participants')->default(16);
            $table->foreignId('coordinator_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('generation_mode', 30)->default('manual'); // manual, auto_block_grouped, auto_sequential
            $table->string('status', 20)->default('active'); // active, inactive
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('district_id');
            $table->index('primary_block_id');
            $table->index('status');
            $table->index('cluster_type');
            $table->index(['district_id', 'status', 'cluster_type'], 'idx_gp_cluster_dist_status_type');
        });

        // 3. GP Cluster Member Assignments & Participant Allocation
        Schema::create('gp_cluster_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gp_cluster_id')->constrained('gp_clusters')->onDelete('cascade');
            $table->foreignId('gram_panchayat_id')->constrained('gram_panchayats')->onDelete('restrict');
            // Set equal to gram_panchayat_id ONLY while assignment is active; NULL once unassigned/deactivated.
            // DB-level UNIQUE prevents race conditions where a GP gets assigned to two active clusters simultaneously.
            $table->unsignedBigInteger('active_gram_panchayat_id')->nullable()->unique('uq_gp_cluster_active_gp');
            $table->unsignedTinyInteger('participant_allocation')->default(4);
            $table->unsignedTinyInteger('sequence_order')->default(1);
            $table->boolean('is_active_assignment')->default(true)->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->foreignId('unassigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unassigned_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['gp_cluster_id', 'is_active_assignment'], 'idx_gp_member_cluster_active');
            $table->index('gram_panchayat_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gp_cluster_members');
        Schema::dropIfExists('gp_clusters');
        Schema::dropIfExists('gp_cluster_targets');
    }
};
