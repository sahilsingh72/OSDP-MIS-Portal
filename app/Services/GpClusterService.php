<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterMember;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GpClusterService
{
    /**
     * Get authorized district IDs for the current user, or null for statewide access.
     *
     * @return array<int, int>|null
     */
    public function authorizedDistrictIds(User $user): ?array
    {
        if ($user->hasRole(['super-admin', 'pmu', 'ocac'])) {
            return null;
        }

        $ids = $user->assignedDistricts()->pluck('districts.id')->map(fn($v) => (int) $v)->toArray();
        if ($user->district_id && !in_array((int) $user->district_id, $ids, true)) {
            $ids[] = (int) $user->district_id;
        }

        return !empty($ids) ? $ids : [-1];
    }

    /**
     * Generate a deterministic unique cluster code within the district.
     */
    public function generateClusterCode(District $district, string $clusterType, ?int $offset = 0): string
    {
        $typeTag = $clusterType === GpCluster::TYPE_5GP ? '5G' : '4G';
        $distCode = strtoupper(trim($district->code ?: 'DST'));
        $prefix = "CLUS-{$distCode}-{$typeTag}-";

        $existingCount = GpCluster::withTrashed()
            ->where('district_id', $district->id)
            ->where('cluster_type', $clusterType)
            ->count();

        $seq = $existingCount + 1 + (int) $offset;
        do {
            $candidate = sprintf('%s%04d', $prefix, $seq);
            $seq++;
        } while (GpCluster::withTrashed()->where('cluster_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * Validate GP participant allocations based on cluster type and total capacity (16).
     *
     * @param array<int|string, int|string> $allocations Map of gp_id => participant count
     */
    public function validateParticipantAllocations(string $clusterType, array $allocations): void
    {
        $requiredGps = GpCluster::requiredGpsForType($clusterType);
        if (count($allocations) !== $requiredGps) {
            throw ValidationException::withMessages([
                'gram_panchayat_ids' => "Exactly {$requiredGps} Gram Panchayats are required for a "
                    . ($clusterType === GpCluster::TYPE_5GP ? '5-GP' : '4-GP') . ' cluster.',
            ]);
        }

        $totalParticipants = 0;
        foreach ($allocations as $gpId => $count) {
            $num = (int) $count;
            if ($num < 1 || $num > GpCluster::DEFAULT_PARTICIPANTS) {
                throw ValidationException::withMessages([
                    'allocations' => 'Participant allocation for each Gram Panchayat must be between 1 and 16.',
                ]);
            }

            if ($clusterType === GpCluster::TYPE_4GP && $num !== 4) {
                throw ValidationException::withMessages([
                    'allocations' => 'For a 4-GP cluster, each Gram Panchayat must send exactly 4 participants (4 x 4 = 16).',
                ]);
            }

            $totalParticipants += $num;
        }

        if ($totalParticipants !== GpCluster::DEFAULT_PARTICIPANTS) {
            throw ValidationException::withMessages([
                'allocations' => "Total expected participants across the cluster must equal 16 (currently {$totalParticipants}).",
            ]);
        }
    }

    /**
     * Check remaining cluster capacity against the district's configured target.
     */
    public function assertTargetNotExceeded(int $districtId, string $clusterType, int $addingCount = 1, ?int $ignoreClusterId = null): void
    {
        $target = GpClusterTarget::where('district_id', $districtId)->lockForUpdate()->first();
        if (!$target) {
            return;
        }

        $activeBase = GpCluster::where('district_id', $districtId)
            ->where('status', GpCluster::STATUS_ACTIVE)
            ->lockForUpdate();

        if ($ignoreClusterId !== null) {
            $activeBase->where('id', '!=', $ignoreClusterId);
        }

        $activeClusters = $activeBase->get(['id', 'cluster_type']);
        $activeTotal = $activeClusters->count();
        $activeOfType = $activeClusters->where('cluster_type', $clusterType)->count();

        $typeLabel = $clusterType === GpCluster::TYPE_5GP ? '5-GP' : '4-GP';
        $typeLimit = $clusterType === GpCluster::TYPE_5GP ? $target->target_5gp_clusters : $target->target_4gp_clusters;

        if (($activeOfType + $addingCount) > $typeLimit) {
            throw ValidationException::withMessages([
                'cluster_type' => "District target for {$typeLabel} clusters ({$typeLimit}) would be exceeded (currently {$activeOfType} active). Adjust targets in Cluster Configuration if needed.",
            ]);
        }

        if (($activeTotal + $addingCount) > $target->total_target_clusters) {
            throw ValidationException::withMessages([
                'district_id' => "Total district cluster target ({$target->total_target_clusters}) would be exceeded (currently {$activeTotal} active). Adjust targets in Cluster Configuration if needed.",
            ]);
        }
    }

    /**
     * Create a GP cluster and assign selected active GPs transactionally.
     *
     * @param array<string, mixed> $data
     * @param array<int, int> $gpIdsOrdered
     * @param array<int, int>|null $allocationsMap Map of gp_id => participants
     */
    public function createCluster(array $data, array $gpIdsOrdered, User $user, ?array $allocationsMap = null): GpCluster
    {
        $districtId = (int) $data['district_id'];
        $clusterType = $data['cluster_type'];
        $requiredCount = GpCluster::requiredGpsForType($clusterType);
        $status = $data['status'] ?? GpCluster::STATUS_ACTIVE;

        $uniqueGpIds = array_values(array_unique(array_map('intval', $gpIdsOrdered)));
        if (count($gpIdsOrdered) !== count($uniqueGpIds)) {
            throw ValidationException::withMessages([
                'gram_panchayat_ids' => 'Duplicate Gram Panchayats cannot be selected within the same cluster.',
            ]);
        }

        if (count($uniqueGpIds) !== $requiredCount) {
            throw ValidationException::withMessages([
                'gram_panchayat_ids' => "A " . ($clusterType === GpCluster::TYPE_5GP ? '5-GP' : '4-GP')
                    . " cluster requires exactly {$requiredCount} Gram Panchayats.",
            ]);
        }

        // Build default allocations if not supplied
        if ($allocationsMap === null) {
            $defaults = GpCluster::defaultAllocationForType($clusterType);
            $allocationsMap = [];
            foreach ($uniqueGpIds as $idx => $gpId) {
                $allocationsMap[$gpId] = $defaults[$idx] ?? 3;
            }
        }
        $this->validateParticipantAllocations($clusterType, $allocationsMap);

        try {
            return DB::transaction(function () use ($data, $districtId, $clusterType, $requiredCount, $status, $uniqueGpIds, $allocationsMap, $user) {
                $district = District::where('is_active', true)->find($districtId);
                if (!$district) {
                    throw ValidationException::withMessages([
                        'district_id' => 'Selected district does not exist or is inactive.',
                    ]);
                }

                if ($status === GpCluster::STATUS_ACTIVE) {
                    $this->assertTargetNotExceeded($districtId, $clusterType, 1);
                }

                // Lock and validate selected Gram Panchayats
                $gps = GramPanchayat::with('block')
                    ->whereIn('id', $uniqueGpIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($gps->count() !== $requiredCount) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_ids' => 'One or more selected Gram Panchayats were not found.',
                    ]);
                }

                foreach ($uniqueGpIds as $gpId) {
                    $gp = $gps->get($gpId);
                    if (!$gp->is_active) {
                        throw ValidationException::withMessages([
                            'gram_panchayat_ids' => "Gram Panchayat '{$gp->name}' is inactive and cannot be assigned.",
                        ]);
                    }
                    if ((int) $gp->effective_district_id !== $districtId) {
                        throw ValidationException::withMessages([
                            'gram_panchayat_ids' => "Gram Panchayat '{$gp->name}' does not belong to the selected district ({$district->name}).",
                        ]);
                    }
                }

                // Lock check for existing active GP assignments across all clusters
                if ($status === GpCluster::STATUS_ACTIVE) {
                    $alreadyAssigned = GpClusterMember::with('cluster', 'gramPanchayat')
                        ->whereIn('active_gram_panchayat_id', $uniqueGpIds)
                        ->lockForUpdate()
                        ->first();

                    if ($alreadyAssigned) {
                        $gpName = $alreadyAssigned->gramPanchayat?->name ?? "GP #{$alreadyAssigned->gram_panchayat_id}";
                        $cCode = $alreadyAssigned->cluster?->cluster_code ?? 'another active cluster';
                        throw ValidationException::withMessages([
                            'gram_panchayat_ids' => "Gram Panchayat '{$gpName}' is already assigned to active cluster {$cCode}.",
                        ]);
                    }
                }

                // Determine primary block (most frequent block among selected GPs) for filtering/reporting convenience
                $primaryBlockId = $this->resolvePrimaryBlockId($uniqueGpIds, $gps);
                $clusterCode = !empty($data['cluster_code'])
                    ? strtoupper(trim((string) $data['cluster_code']))
                    : $this->generateClusterCode($district, $clusterType);

                if (GpCluster::withTrashed()->where('cluster_code', $clusterCode)->exists()) {
                    $clusterCode = $this->generateClusterCode($district, $clusterType);
                }

                $cluster = GpCluster::create([
                    'cluster_code' => $clusterCode,
                    'cluster_name' => trim((string) $data['cluster_name']),
                    'district_id' => $districtId,
                    'primary_block_id' => $primaryBlockId,
                    'cluster_type' => $clusterType,
                    'required_gp_count' => $requiredCount,
                    'expected_participants' => GpCluster::DEFAULT_PARTICIPANTS,
                    'coordinator_user_id' => !empty($data['coordinator_user_id']) ? (int) $data['coordinator_user_id'] : null,
                    'generation_mode' => $data['generation_mode'] ?? GpCluster::MODE_MANUAL,
                    'status' => $status,
                    'description' => !empty($data['description']) ? trim((string) $data['description']) : null,
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ]);

                $now = now();
                $isActiveAssignment = ($status === GpCluster::STATUS_ACTIVE);

                foreach ($uniqueGpIds as $idx => $gpId) {
                    GpClusterMember::create([
                        'gp_cluster_id' => $cluster->id,
                        'gram_panchayat_id' => $gpId,
                        'active_gram_panchayat_id' => $isActiveAssignment ? $gpId : null,
                        'participant_allocation' => (int) $allocationsMap[$gpId],
                        'sequence_order' => $idx + 1,
                        'is_active_assignment' => $isActiveAssignment,
                        'assigned_by' => $user->id,
                        'assigned_at' => $now,
                    ]);
                }

                AuditLog::record('gp_cluster_created', $cluster, null, [
                    'cluster_code' => $cluster->cluster_code,
                    'cluster_name' => $cluster->cluster_name,
                    'district_id' => $cluster->district_id,
                    'cluster_type' => $cluster->cluster_type,
                    'status' => $cluster->status,
                    'gp_allocations' => $allocationsMap,
                ]);

                return $cluster->load(['district', 'primaryBlock', 'activeMembers.gramPanchayat.block']);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'gram_panchayat_ids' => 'Concurrent assignment conflict: one or more selected Gram Panchayats were just assigned to another active cluster.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Update editable metadata for a cluster (and handle status toggle cleanly).
     *
     * @param array<string, mixed> $data
     */
    public function updateCluster(GpCluster $cluster, array $data, User $user): GpCluster
    {
        $newStatus = $data['status'] ?? $cluster->status;
        $statusChanging = $newStatus !== $cluster->status;

        try {
            return DB::transaction(function () use ($cluster, $data, $newStatus, $statusChanging, $user) {
                $oldValues = $cluster->only(['cluster_name', 'coordinator_user_id', 'description', 'status']);

                if ($statusChanging) {
                    $this->applyStatusChange($cluster, $newStatus, $user);
                }

                $cluster->update([
                    'cluster_name' => trim((string) $data['cluster_name']),
                    'coordinator_user_id' => !empty($data['coordinator_user_id']) ? (int) $data['coordinator_user_id'] : null,
                    'description' => !empty($data['description']) ? trim((string) $data['description']) : null,
                    'updated_by' => $user->id,
                ]);

                AuditLog::record('gp_cluster_updated', $cluster, $oldValues, $cluster->only(['cluster_name', 'coordinator_user_id', 'description', 'status']));

                return $cluster->fresh();
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot activate cluster because one or more of its Gram Panchayats are already assigned to another active cluster.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Update individual GP participant allocations inside a cluster (must total 16).
     *
     * @param array<int|string, int|string> $allocationsByMemberId
     */
    public function updateParticipantAllocations(GpCluster $cluster, array $allocationsByMemberId, User $user): GpCluster
    {
        return DB::transaction(function () use ($cluster, $allocationsByMemberId, $user) {
            $members = $cluster->activeMembers()->lockForUpdate()->get();
            if ($members->count() !== $cluster->required_gp_count) {
                throw ValidationException::withMessages([
                    'allocations' => "Cluster must currently have all {$cluster->required_gp_count} active Gram Panchayats assigned before updating participant allocation.",
                ]);
            }

            $gpAllocMap = [];
            $oldMap = [];
            $newMap = [];

            foreach ($members as $member) {
                $val = $allocationsByMemberId[$member->id] ?? $allocationsByMemberId[$member->gram_panchayat_id] ?? null;
                if ($val === null) {
                    throw ValidationException::withMessages([
                        'allocations' => 'Participant allocation is required for every assigned Gram Panchayat.',
                    ]);
                }
                $gpAllocMap[$member->gram_panchayat_id] = (int) $val;
                $oldMap[$member->gram_panchayat_id] = $member->participant_allocation;
                $newMap[$member->gram_panchayat_id] = (int) $val;
            }

            $this->validateParticipantAllocations($cluster->cluster_type, $gpAllocMap);

            foreach ($members as $member) {
                $member->update([
                    'participant_allocation' => $gpAllocMap[$member->gram_panchayat_id],
                ]);
            }

            $cluster->update(['updated_by' => $user->id]);

            AuditLog::record('gp_cluster_allocation_updated', $cluster, $oldMap, $newMap);

            return $cluster->fresh(['activeMembers.gramPanchayat.block']);
        });
    }

    /**
     * Assign an unassigned GP into an open slot on a cluster.
     */
    public function assignGpToOpenSlot(GpCluster $cluster, int $newGpId, User $user, ?int $participantAllocation = null, ?string $notes = null): GpClusterMember
    {
        try {
            return DB::transaction(function () use ($cluster, $newGpId, $user, $participantAllocation, $notes) {
                $cluster = GpCluster::lockForUpdate()->findOrFail($cluster->id);

                if ($cluster->status !== GpCluster::STATUS_ACTIVE) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_id' => 'Only active clusters can receive new GP assignments.',
                    ]);
                }

                $activeMembers = $cluster->activeMembers()->lockForUpdate()->get();
                if ($activeMembers->count() >= $cluster->required_gp_count) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_id' => "Cluster already has {$cluster->required_gp_count} active Gram Panchayats. Use Replace GP instead.",
                    ]);
                }

                $newGp = GramPanchayat::with('block')->lockForUpdate()->find($newGpId);
                if (!$newGp || !$newGp->is_active) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_id' => 'Selected Gram Panchayat does not exist or is inactive.',
                    ]);
                }

                if ((int) $newGp->effective_district_id !== (int) $cluster->district_id) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_id' => "Gram Panchayat '{$newGp->name}' belongs to another district and cannot be assigned to {$cluster->cluster_code}.",
                    ]);
                }

                $conflict = GpClusterMember::with('cluster')
                    ->where('active_gram_panchayat_id', $newGpId)
                    ->lockForUpdate()
                    ->first();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'gram_panchayat_id' => "Gram Panchayat '{$newGp->name}' is already assigned to active cluster " . ($conflict->cluster?->cluster_code ?? '') . '.',
                    ]);
                }

                $usedParticipants = $activeMembers->sum('participant_allocation');
                $remainingSlots = $cluster->required_gp_count - $activeMembers->count();
                $defaultAlloc = $remainingSlots === 1
                    ? max(1, GpCluster::DEFAULT_PARTICIPANTS - $usedParticipants)
                    : ($cluster->cluster_type === GpCluster::TYPE_4GP ? 4 : 3);

                $allocation = $participantAllocation ?? $defaultAlloc;
                if ($cluster->cluster_type === GpCluster::TYPE_4GP && $allocation !== 4) {
                    throw ValidationException::withMessages([
                        'participant_allocation' => 'In a 4-GP cluster, each GP must have 4 participants.',
                    ]);
                }
                if ($remainingSlots === 1 && ($usedParticipants + $allocation) !== GpCluster::DEFAULT_PARTICIPANTS) {
                    throw ValidationException::withMessages([
                        'participant_allocation' => "Assigning the final GP must bring total participants to exactly 16 (remaining needed: " . (16 - $usedParticipants) . ").",
                    ]);
                }

                $nextOrder = ($activeMembers->max('sequence_order') ?? 0) + 1;

                $member = GpClusterMember::create([
                    'gp_cluster_id' => $cluster->id,
                    'gram_panchayat_id' => $newGpId,
                    'active_gram_panchayat_id' => $newGpId,
                    'participant_allocation' => $allocation,
                    'sequence_order' => $nextOrder,
                    'is_active_assignment' => true,
                    'assigned_by' => $user->id,
                    'assigned_at' => now(),
                    'notes' => $notes,
                ]);

                $this->refreshPrimaryBlock($cluster);

                AuditLog::record('gp_cluster_gp_assigned', $cluster, null, [
                    'gram_panchayat_id' => $newGp->id,
                    'gram_panchayat_name' => $newGp->name,
                    'participant_allocation' => $allocation,
                ]);

                return $member;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'gram_panchayat_id' => 'Concurrent assignment conflict: this Gram Panchayat is already assigned to an active cluster.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Remove an active GP from a cluster (preserves historical assignment record, never deletes master GP).
     */
    public function removeGp(GpCluster $cluster, int $gpId, User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($cluster, $gpId, $user, $reason) {
            if ($cluster->hasDependentTrainingRecords()) {
                throw ValidationException::withMessages([
                    'gram_panchayat_id' => 'Cannot remove a Gram Panchayat because dependent training batches already reference GPs in this cluster.',
                ]);
            }

            $member = $cluster->activeMembers()
                ->where('gram_panchayat_id', $gpId)
                ->with('gramPanchayat')
                ->lockForUpdate()
                ->first();

            if (!$member) {
                throw ValidationException::withMessages([
                    'gram_panchayat_id' => 'Selected Gram Panchayat is not actively assigned to this cluster.',
                ]);
            }

            $gpName = $member->gramPanchayat?->name ?? "GP #{$gpId}";
            $oldData = [
                'gram_panchayat_id' => $member->gram_panchayat_id,
                'gram_panchayat_name' => $gpName,
                'participant_allocation' => $member->participant_allocation,
            ];

            $member->update([
                'active_gram_panchayat_id' => null,
                'is_active_assignment' => false,
                'unassigned_by' => $user->id,
                'unassigned_at' => now(),
                'notes' => $reason ?: 'Removed from cluster',
            ]);

            $cluster->update(['updated_by' => $user->id]);
            $this->refreshPrimaryBlock($cluster);

            AuditLog::record('gp_cluster_gp_removed', $cluster, $oldData, [
                'reason' => $reason ?: 'Removed from cluster',
            ]);
        });
    }

    /**
     * Replace an existing active GP in a cluster with another unassigned active GP from the same district.
     */
    public function replaceGp(GpCluster $cluster, int $oldGpId, int $newGpId, User $user, ?string $reason = null): GpClusterMember
    {
        if ($oldGpId === $newGpId) {
            throw ValidationException::withMessages([
                'new_gram_panchayat_id' => 'Replacement Gram Panchayat must be different from the current Gram Panchayat.',
            ]);
        }

        try {
            return DB::transaction(function () use ($cluster, $oldGpId, $newGpId, $user, $reason) {
                $cluster = GpCluster::lockForUpdate()->findOrFail($cluster->id);

                if ($cluster->hasDependentTrainingRecords()) {
                    throw ValidationException::withMessages([
                        'new_gram_panchayat_id' => 'Cannot replace a Gram Panchayat because dependent training batches already reference GPs in this cluster.',
                    ]);
                }

                $oldMember = $cluster->activeMembers()
                    ->where('gram_panchayat_id', $oldGpId)
                    ->with('gramPanchayat')
                    ->lockForUpdate()
                    ->first();

                if (!$oldMember) {
                    throw ValidationException::withMessages([
                        'old_gram_panchayat_id' => 'Current Gram Panchayat was not found in this cluster.',
                    ]);
                }

                $newGp = GramPanchayat::with('block')->lockForUpdate()->find($newGpId);
                if (!$newGp || !$newGp->is_active) {
                    throw ValidationException::withMessages([
                        'new_gram_panchayat_id' => 'Replacement Gram Panchayat does not exist or is inactive.',
                    ]);
                }

                if ((int) $newGp->effective_district_id !== (int) $cluster->district_id) {
                    throw ValidationException::withMessages([
                        'new_gram_panchayat_id' => "Replacement GP '{$newGp->name}' does not belong to {$cluster->district?->name}.",
                    ]);
                }

                $conflict = GpClusterMember::with('cluster')
                    ->where('active_gram_panchayat_id', $newGpId)
                    ->lockForUpdate()
                    ->first();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'new_gram_panchayat_id' => "Replacement GP '{$newGp->name}' is already assigned to active cluster " . ($conflict->cluster?->cluster_code ?? '') . '.',
                    ]);
                }

                $now = now();
                $allocation = $oldMember->participant_allocation;
                $sequence = $oldMember->sequence_order;
                $oldGpName = $oldMember->gramPanchayat?->name ?? "GP #{$oldGpId}";

                $oldMember->update([
                    'active_gram_panchayat_id' => null,
                    'is_active_assignment' => false,
                    'unassigned_by' => $user->id,
                    'unassigned_at' => $now,
                    'notes' => $reason ?: "Replaced with {$newGp->name}",
                ]);

                $isActiveAssignment = ($cluster->status === GpCluster::STATUS_ACTIVE);
                $newMember = GpClusterMember::create([
                    'gp_cluster_id' => $cluster->id,
                    'gram_panchayat_id' => $newGp->id,
                    'active_gram_panchayat_id' => $isActiveAssignment ? $newGp->id : null,
                    'participant_allocation' => $allocation,
                    'sequence_order' => $sequence,
                    'is_active_assignment' => $isActiveAssignment,
                    'assigned_by' => $user->id,
                    'assigned_at' => $now,
                    'notes' => $reason ?: "Replaced {$oldGpName}",
                ]);

                $cluster->update(['updated_by' => $user->id]);
                $this->refreshPrimaryBlock($cluster);

                AuditLog::record(
                    'gp_cluster_gp_replaced',
                    $cluster,
                    ['gram_panchayat_id' => $oldGpId, 'gram_panchayat_name' => $oldGpName],
                    ['gram_panchayat_id' => $newGp->id, 'gram_panchayat_name' => $newGp->name, 'reason' => $reason]
                );

                return $newMember;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'new_gram_panchayat_id' => 'Concurrent assignment conflict: replacement GP is already assigned to an active cluster.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Activate or deactivate a cluster safely.
     */
    public function toggleStatus(GpCluster $cluster, User $user): GpCluster
    {
        $targetStatus = $cluster->status === GpCluster::STATUS_ACTIVE
            ? GpCluster::STATUS_INACTIVE
            : GpCluster::STATUS_ACTIVE;

        try {
            return DB::transaction(function () use ($cluster, $targetStatus, $user) {
                return $this->applyStatusChange($cluster, $targetStatus, $user);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot activate cluster because one or more of its GPs were assigned to another active cluster.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Safely delete a cluster if no dependent training records exist, releasing active GPs while preserving history.
     */
    public function deleteCluster(GpCluster $cluster, User $user): void
    {
        DB::transaction(function () use ($cluster, $user) {
            if ($cluster->hasDependentTrainingRecords()) {
                throw ValidationException::withMessages([
                    'cluster' => "Cannot delete cluster '{$cluster->cluster_code}' because dependent training batches already reference GPs in this cluster. Deactivate it instead.",
                ]);
            }

            $oldSnapshot = [
                'cluster_code' => $cluster->cluster_code,
                'cluster_name' => $cluster->cluster_name,
                'district_id' => $cluster->district_id,
                'status' => $cluster->status,
                'gp_ids' => $cluster->activeMembers()->pluck('gram_panchayat_id')->toArray(),
            ];

            $cluster->activeMembers()->update([
                'active_gram_panchayat_id' => null,
                'is_active_assignment' => false,
                'unassigned_by' => $user->id,
                'unassigned_at' => now(),
                'notes' => 'Released upon cluster deletion',
            ]);

            $cluster->update([
                'status' => GpCluster::STATUS_INACTIVE,
                'updated_by' => $user->id,
            ]);
            $cluster->delete();

            AuditLog::record('gp_cluster_deleted', $cluster, $oldSnapshot, null);
        });
    }

    /**
     * Apply status change inside an existing transaction.
     */
    protected function applyStatusChange(GpCluster $cluster, string $targetStatus, User $user): GpCluster
    {
        $oldStatus = $cluster->status;
        if ($oldStatus === $targetStatus) {
            return $cluster;
        }

        if ($targetStatus === GpCluster::STATUS_INACTIVE) {
            // Keep member rows linked to cluster as activeMembers? Wait: if cluster is inactive,
            // we set active_gram_panchayat_id = null so GPs are no longer locked in an active cluster,
            // while marking unassigned_at only when re-assigned or preserving latest cluster snapshot!
            // Here we clear active_gram_panchayat_id and set is_active_assignment = false so they can be reassigned cleanly.
            $cluster->activeMembers()->update([
                'active_gram_panchayat_id' => null,
                'is_active_assignment' => false,
                'unassigned_by' => $user->id,
                'unassigned_at' => now(),
                'notes' => 'Cluster deactivated',
            ]);

            $cluster->update([
                'status' => GpCluster::STATUS_INACTIVE,
                'updated_by' => $user->id,
            ]);

            AuditLog::record('gp_cluster_deactivated', $cluster, ['status' => $oldStatus], ['status' => $targetStatus]);

            return $cluster->fresh();
        }

        // Activating an inactive cluster: verify district target & re-claim most recent GP set if unassigned
        $this->assertTargetNotExceeded((int) $cluster->district_id, $cluster->cluster_type, 1, $cluster->id);

        $latestMembers = $cluster->members()
            ->with('gramPanchayat')
            ->latest('id')
            ->get()
            ->unique('gram_panchayat_id')
            ->take($cluster->required_gp_count)
            ->values();

        if ($latestMembers->count() === $cluster->required_gp_count) {
            $gpIds = $latestMembers->pluck('gram_panchayat_id')->toArray();

            $conflict = GpClusterMember::with('gramPanchayat', 'cluster')
                ->whereIn('active_gram_panchayat_id', $gpIds)
                ->where('gp_cluster_id', '!=', $cluster->id)
                ->lockForUpdate()
                ->first();

            if ($conflict) {
                $gpName = $conflict->gramPanchayat?->name ?? "GP #{$conflict->gram_panchayat_id}";
                throw ValidationException::withMessages([
                    'status' => "Cannot reactivate cluster: GP '{$gpName}' is now assigned to active cluster " . ($conflict->cluster?->cluster_code ?? '') . '.',
                ]);
            }

            foreach ($latestMembers as $m) {
                $m->update([
                    'active_gram_panchayat_id' => $m->gram_panchayat_id,
                    'is_active_assignment' => true,
                    'unassigned_by' => null,
                    'unassigned_at' => null,
                    'notes' => 'Cluster reactivated',
                ]);
            }
        }

        $cluster->update([
            'status' => GpCluster::STATUS_ACTIVE,
            'updated_by' => $user->id,
        ]);

        AuditLog::record('gp_cluster_activated', $cluster, ['status' => $oldStatus], ['status' => $targetStatus]);

        return $cluster->fresh();
    }

    /**
     * Return created GP clusters for a district formatted for batch scheduling selectors (view-only assigned GPs).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getClustersForDistrictSelection(int $districtId, ?int $includeClusterId = null): array
    {
        $clusters = GpCluster::with(['activeMembers.gramPanchayat.block'])
            ->where('district_id', $districtId)
            ->where(function ($q) use ($includeClusterId) {
                $q->where('status', GpCluster::STATUS_ACTIVE);
                if ($includeClusterId) {
                    $q->orWhere('id', $includeClusterId);
                }
            })
            ->orderBy('cluster_code')
            ->get();

        return $clusters->map(function (GpCluster $cluster) {
            return [
                'id' => $cluster->id,
                'cluster_code' => $cluster->cluster_code,
                'cluster_name' => $cluster->cluster_name,
                'cluster_type' => $cluster->cluster_type,
                'type_label' => $cluster->type_label,
                'status' => $cluster->status,
                'required_gp_count' => $cluster->required_gp_count,
                'expected_participants' => $cluster->expected_participants,
                'assigned_gps' => $cluster->activeMembers->map(fn (GpClusterMember $m) => [
                    'id' => $m->gram_panchayat_id,
                    'name' => $m->gramPanchayat?->name ?? 'GP #' . $m->gram_panchayat_id,
                    'code' => $m->gramPanchayat?->display_code ?? '-',
                    'block_name' => $m->gramPanchayat?->block?->name ?? '-',
                    'participant_allocation' => $m->participant_allocation,
                ])->values()->toArray(),
            ];
        })->values()->toArray();
    }

    protected function resolvePrimaryBlockId(array $gpIds, $gpsById): ?int
    {
        $blockCounts = [];
        foreach ($gpIds as $id) {
            $blockId = $gpsById->get($id)?->block_id;
            if ($blockId) {
                $blockCounts[$blockId] = ($blockCounts[$blockId] ?? 0) + 1;
            }
        }
        if (empty($blockCounts)) {
            return null;
        }
        arsort($blockCounts);
        return (int) array_key_first($blockCounts);
    }

    protected function refreshPrimaryBlock(GpCluster $cluster): void
    {
        $gps = $cluster->activeMembers()->with('gramPanchayat')->get()->pluck('gramPanchayat')->filter()->keyBy('id');
        if ($gps->isEmpty()) {
            return;
        }
        $blockId = $this->resolvePrimaryBlockId($gps->keys()->toArray(), $gps);
        if ($blockId !== $cluster->primary_block_id) {
            $cluster->update(['primary_block_id' => $blockId]);
        }
    }

    protected function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? '';
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' || $driverCode === 1062 || $driverCode === 19;
    }
}
