<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GramPanchayat extends Model
{
    use HasFactory;

    protected $fillable = [
        'district_id',
        'block_id',
        'name',
        'code',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function block(): BelongsTo
    {
        return $this->belongsTo(Block::class);
    }

    public function clusterAssignments(): HasMany
    {
        return $this->hasMany(GpClusterMember::class, 'gram_panchayat_id');
    }

    public function activeClusterAssignment(): HasOne
    {
        return $this->hasOne(GpClusterMember::class, 'active_gram_panchayat_id', 'id');
    }

    public function clusters(): BelongsToMany
    {
        return $this->belongsToMany(GpCluster::class, 'gp_cluster_members', 'gram_panchayat_id', 'gp_cluster_id')
            ->withPivot(['id', 'participant_allocation', 'is_active_assignment', 'assigned_at', 'unassigned_at'])
            ->withTimestamps();
    }

    /**
     * Filter GPs belonging to a district, using gram_panchayats.district_id when present
     * and falling back to block.district_id for consistency.
     */
    public function scopeForDistrict(Builder $query, int $districtId): Builder
    {
        return $query->where(function ($q) use ($districtId) {
            $q->where('gram_panchayats.district_id', $districtId)
              ->orWhere(function ($sub) use ($districtId) {
                  $sub->whereNull('gram_panchayats.district_id')
                      ->whereHas('block', fn($b) => $b->where('district_id', $districtId));
              });
        });
    }

    /**
     * Effective district ID (prefers district_id column if set, else block->district_id).
     */
    public function getEffectiveDistrictIdAttribute(): ?int
    {
        return $this->district_id ?? $this->block?->district_id;
    }

    /**
     * Display-friendly GP code fallback if DB code column is null.
     */
    public function getDisplayCodeAttribute(): string
    {
        return $this->code ?: ('GP-' . str_pad((string) $this->id, 6, '0', STR_PAD_LEFT));
    }
}
