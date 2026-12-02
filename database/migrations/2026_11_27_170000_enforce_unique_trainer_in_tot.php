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
        Schema::table('tot_batch_trainers', function (Blueprint $table) {
            $table->unique('field_trainer_id', 'unique_single_tot_batch_per_trainer');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tot_batch_trainers', function (Blueprint $table) {
            $table->dropUnique('unique_single_tot_batch_per_trainer');
        });
    }
};
