<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GpClusterMember extends Model
{
    use HasFactory;

    protected $table = 'gp_cluster_members';

    protected $fillable = [
        'gp_cluster_id',
        'gram_panchayat_id',
        'active_gram_panchayat_id',
        'participant_allocation',
        'sequence_order',
        'is_active_assignment',
        'assigned_by',
        'assigned_at',
        'unassigned_by',
        'unassigned_at',
        'notes',
    ];

    protected $casts = [
        'participant_allocation' => 'integer',
        'sequence_order' => 'integer',
        'is_active_assignment' => 'boolean',
        'assigned_at' => 'datetime',
        'unassigned_at' => 'datetime',
    ];

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(GpCluster::class, 'gp_cluster_id');
    }

    public function gramPanchayat(): BelongsTo
    {
        return $this->belongsTo(GramPanchayat::class, 'gram_panchayat_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function unassignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unassigned_by');
    }
}
