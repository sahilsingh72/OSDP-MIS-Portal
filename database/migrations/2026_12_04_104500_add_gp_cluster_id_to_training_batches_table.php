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
        Schema::table('training_batches', function (Blueprint $table) {
            $table->foreignId('gp_cluster_id')
                ->nullable()
                ->after('block_id')
                ->constrained('gp_clusters')
                ->nullOnDelete();

            $table->index('gp_cluster_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_batches', function (Blueprint $table) {
            $table->dropForeign(['gp_cluster_id']);
            $table->dropIndex(['gp_cluster_id']);
            $table->dropColumn('gp_cluster_id');
        });
    }
};
