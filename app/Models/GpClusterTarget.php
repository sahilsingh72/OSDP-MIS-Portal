<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GpClusterTarget extends Model
{
    use HasFactory;

    protected $table = 'gp_cluster_targets';

    protected $fillable = [
        'district_id',
        'excel_district_name',
        'district_level_batches',
        'block_level_batches',
        'target_4gp_clusters',
        'target_5gp_clusters',
        'total_target_clusters',
        'notes',
        'updated_by',
    ];

    protected $casts = [
        'district_level_batches' => 'integer',
        'block_level_batches' => 'integer',
        'target_4gp_clusters' => 'integer',
        'target_5gp_clusters' => 'integer',
        'total_target_clusters' => 'integer',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Required GPs under this target configuration: (4 * 4GP) + (5 * 5GP).
     */
    public function getEstimatedRequiredGpsAttribute(): int
    {
        return ($this->target_4gp_clusters * 4) + ($this->target_5gp_clusters * 5);
    }
}
