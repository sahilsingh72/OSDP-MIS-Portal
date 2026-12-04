<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class GpCluster extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPE_4GP = '4_gp';
    public const TYPE_5GP = '5_gp';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    public const MODE_MANUAL = 'manual';
    public const MODE_AUTO_BLOCK_GROUPED = 'auto_block_grouped';
    public const MODE_AUTO_SEQUENTIAL = 'auto_sequential';

    public const DEFAULT_PARTICIPANTS = 16;

    protected $table = 'gp_clusters';

    protected $fillable = [
        'cluster_code',
        'cluster_name',
        'district_id',
        'primary_block_id',
        'cluster_type',
        'required_gp_count',
        'expected_participants',
        'coordinator_user_id',
        'generation_mode',
        'status',
        'description',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'required_gp_count' => 'integer',
        'expected_participants' => 'integer',
    ];

    public static function requiredGpsForType(string $type): int
    {
        return $type === self::TYPE_5GP ? 5 : 4;
    }

    public static function defaultAllocationForType(string $type): array
    {
        return $type === self::TYPE_5GP ? [4, 3, 3, 3, 3] : [4, 4, 4, 4];
    }

    public function getTypeLabelAttribute(): string
    {
        return $this->cluster_type === self::TYPE_5GP ? '5-GP Cluster' : '4-GP Cluster';
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function primaryBlock(): BelongsTo
    {
        return $this->belongsTo(Block::class, 'primary_block_id');
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function members(): HasMany
    {
        return $this->hasMany(GpClusterMember::class, 'gp_cluster_id')->orderBy('sequence_order');
    }

    public function activeMembers(): HasMany
    {
        return $this->hasMany(GpClusterMember::class, 'gp_cluster_id')
            ->where('is_active_assignment', true)
            ->orderBy('sequence_order');
    }

    public function activeGramPanchayats(): BelongsToMany
    {
        return $this->belongsToMany(GramPanchayat::class, 'gp_cluster_members', 'gp_cluster_id', 'gram_panchayat_id')
            ->wherePivot('is_active_assignment', true)
            ->withPivot(['id', 'participant_allocation', 'sequence_order', 'assigned_at'])
            ->withTimestamps();
    }

    public function trainingBatches(): HasMany
    {
        return $this->hasMany(TrainingBatch::class, 'gp_cluster_id');
    }

    /**
     * Check whether any dependent GP-level training batches reference this cluster or its GPs.
     */
    public function hasDependentTrainingRecords(): bool
    {
        if (DB::table('training_batches')
            ->where('gp_cluster_id', $this->id)
            ->whereNull('deleted_at')
            ->exists()) {
            return true;
        }

        $gpIds = $this->members()->pluck('gram_panchayat_id')->unique()->toArray();
        if (empty($gpIds)) {
            return false;
        }

        return DB::table('batch_gram_panchayats')
            ->join('training_batches', 'batch_gram_panchayats.training_batch_id', '=', 'training_batches.id')
            ->whereNull('training_batches.deleted_at')
            ->where('training_batches.district_id', $this->district_id)
            ->whereIn('batch_gram_panchayats.gram_panchayat_id', $gpIds)
            ->exists();
    }

    /**
     * Scope clusters based on authenticated user's administrative jurisdiction.
     */
    public function scopeForUserScope(Builder $query, User $user): Builder
    {
        if ($user->hasRole(['super-admin', 'pmu', 'ocac'])) {
            return $query;
        }

        if ($user->hasRole(['district-coordinator', 'field-monitor'])) {
            $assignedIds = $user->assignedDistricts()->pluck('districts.id')->toArray();
            if ($user->district_id && !in_array((int) $user->district_id, $assignedIds, true)) {
                $assignedIds[] = (int) $user->district_id;
            }
            return $query->whereIn('district_id', !empty($assignedIds) ? $assignedIds : [-1]);
        }

        if ($user->hasRole('field-trainer')) {
            if ($user->block_id) {
                return $query->where(function ($q) use ($user) {
                    $q->where('primary_block_id', $user->block_id)
                      ->orWhereHas('activeMembers.gramPanchayat', fn($gp) => $gp->where('block_id', $user->block_id));
                });
            }

            $assignedIds = $user->assignedDistricts()->pluck('districts.id')->toArray();
            if ($user->district_id) {
                $assignedIds[] = (int) $user->district_id;
            }
            return $query->whereIn('district_id', !empty($assignedIds) ? array_unique($assignedIds) : [-1]);
        }

        return $query->whereRaw('1 = 0');
    }
}
