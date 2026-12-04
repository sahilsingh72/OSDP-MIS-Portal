<?php

namespace App\Services;

use App\Models\District;
use App\Models\GpCluster;
use App\Models\GpClusterTarget;
use App\Models\GramPanchayat;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GpClusterAutoGeneratorService
{
    public function __construct(protected GpClusterService $clusterService) {}

    /**
     * Generate a non-persistent proposed grouping preview of 4-GP and 5-GP clusters for a district.
     * Note: Because the master registry does not contain GPS coordinates, grouping uses administrative
     * block membership (or sequential block ordering) and explicitly flags cross-block remainder clusters.
     *
     * @param array<int, int>|null $allocation5Gp
     * @return array{district: District, strategy: string, required_gps: int, available_unassigned_gps: int, target_info: array, clusters: array, pool_gps: array}
     */
    public function generatePreview(
        District $district,
        int $count4Gp,
        int $count5Gp,
        string $strategy,
        User $user,
        ?array $allocation5Gp = null
    ): array {
        if ($count4Gp < 0 || $count5Gp < 0 || ($count4Gp + $count5Gp) < 1) {
            throw ValidationException::withMessages([
                'count_4gp' => 'Specify at least one 4-GP or 5-GP cluster to generate.',
            ]);
        }

        $alloc5 = $allocation5Gp ?? GpCluster::defaultAllocationForType(GpCluster::TYPE_5GP);
        $this->clusterService->validateParticipantAllocations(GpCluster::TYPE_5GP, $alloc5);

        $requiredGps = (4 * $count4Gp) + (5 * $count5Gp);

        // Validate against configured targets (non-locking preview check)
        $target = GpClusterTarget::where('district_id', $district->id)->first();
        $activeClusters = GpCluster::where('district_id', $district->id)
            ->where('status', GpCluster::STATUS_ACTIVE)
            ->get(['id', 'cluster_type']);

        $active4 = $activeClusters->where('cluster_type', GpCluster::TYPE_4GP)->count();
        $active5 = $activeClusters->where('cluster_type', GpCluster::TYPE_5GP)->count();
        $activeTotal = $activeClusters->count();

        if ($target) {
            if (($active4 + $count4Gp) > $target->target_4gp_clusters) {
                throw ValidationException::withMessages([
                    'count_4gp' => "Cannot generate {$count4Gp} 4-GP clusters: district target is {$target->target_4gp_clusters} ({$active4} active, "
                        . max(0, $target->target_4gp_clusters - $active4) . " remaining).",
                ]);
            }
            if (($active5 + $count5Gp) > $target->target_5gp_clusters) {
                throw ValidationException::withMessages([
                    'count_5gp' => "Cannot generate {$count5Gp} 5-GP clusters: district target is {$target->target_5gp_clusters} ({$active5} active, "
                        . max(0, $target->target_5gp_clusters - $active5) . " remaining).",
                ]);
            }
            if (($activeTotal + $count4Gp + $count5Gp) > $target->total_target_clusters) {
                throw ValidationException::withMessages([
                    'count_4gp' => "Requested clusters exceed total remaining district cluster target ({$target->total_target_clusters}).",
                ]);
            }
        }

        // Fetch active unassigned GPs belonging to this district
        $unassignedGps = GramPanchayat::forDistrict($district->id)
            ->where('gram_panchayats.is_active', true)
            ->whereDoesntHave('activeClusterAssignment')
            ->with('block')
            ->join('blocks', 'gram_panchayats.block_id', '=', 'blocks.id')
            ->orderBy('blocks.name')
            ->orderBy('gram_panchayats.name')
            ->select('gram_panchayats.*')
            ->get();

        $availableCount = $unassignedGps->count();
        if ($availableCount < $requiredGps) {
            throw ValidationException::withMessages([
                'count_4gp' => "Insufficient unassigned active Gram Panchayats in {$district->name}. Needed {$requiredGps} GPs ((4 x {$count4Gp}) + (5 x {$count5Gp})), but only {$availableCount} unassigned GPs are available.",
            ]);
        }

        // Build requested sizes queue: form 5-GP clusters first or 4-GP clusters first cleanly within blocks
        $sizesQueue = [];
        for ($i = 0; $i < $count5Gp; $i++) {
            $sizesQueue[] = 5;
        }
        for ($i = 0; $i < $count4Gp; $i++) {
            $sizesQueue[] = 4;
        }

        $grouped = $strategy === GpCluster::MODE_AUTO_BLOCK_GROUPED
            ? $this->groupBlockWise($unassignedGps, $count4Gp, $count5Gp)
            : $this->groupSequential($unassignedGps, $sizesQueue);

        // Format proposed clusters with unique preview codes & participant splits
        $offset4 = 0;
        $offset5 = 0;
        $proposedClusters = [];

        foreach ($grouped as $index => $group) {
            $size = count($group['gps']);
            $type = $size === 5 ? GpCluster::TYPE_5GP : GpCluster::TYPE_4GP;

            if ($type === GpCluster::TYPE_5GP) {
                $code = $this->clusterService->generateClusterCode($district, $type, $offset5);
                $offset5++;
                $allocs = array_values($alloc5);
            } else {
                $code = $this->clusterService->generateClusterCode($district, $type, $offset4);
                $offset4++;
                $allocs = [4, 4, 4, 4];
            }

            $blockNames = collect($group['gps'])->map(fn(GramPanchayat $g) => $g->block?->name ?? 'Unknown')->unique()->values()->toArray();
            $primaryBlockName = $blockNames[0] ?? $district->name;
            $isCrossBlock = count($blockNames) > 1;

            $gpEntries = [];
            foreach ($group['gps'] as $gIdx => $gp) {
                $gpEntries[] = [
                    'gram_panchayat_id' => $gp->id,
                    'name' => $gp->name,
                    'code' => $gp->display_code,
                    'block_id' => $gp->block_id,
                    'block_name' => $gp->block?->name ?? 'Unknown Block',
                    'participant_allocation' => $allocs[$gIdx],
                ];
            }

            $proposedClusters[] = [
                'index' => $index + 1,
                'cluster_code' => $code,
                'cluster_name' => "{$primaryBlockName} " . ($type === GpCluster::TYPE_5GP ? '5-GP' : '4-GP') . ' Cluster ' . ($index + 1),
                'cluster_type' => $type,
                'required_gp_count' => $size,
                'expected_participants' => GpCluster::DEFAULT_PARTICIPANTS,
                'is_cross_block' => $isCrossBlock,
                'block_names' => $blockNames,
                'grouping_note' => $isCrossBlock
                    ? 'Cross-block remainder grouping (' . implode(', ', $blockNames) . ')'
                    : "Same-block grouping ({$primaryBlockName})",
                'gps' => $gpEntries,
            ];
        }

        $poolGps = $unassignedGps->map(fn(GramPanchayat $gp) => [
            'id' => $gp->id,
            'name' => $gp->name,
            'code' => $gp->display_code,
            'block_id' => $gp->block_id,
            'block_name' => $gp->block?->name ?? 'Unknown Block',
        ])->values()->toArray();

        return [
            'district' => $district,
            'strategy' => $strategy,
            'required_gps' => $requiredGps,
            'available_unassigned_gps' => $availableCount,
            'target_info' => [
                'target_4gp' => $target?->target_4gp_clusters,
                'target_5gp' => $target?->target_5gp_clusters,
                'target_total' => $target?->total_target_clusters,
                'active_4gp' => $active4,
                'active_5gp' => $active5,
                'active_total' => $activeTotal,
            ],
            'clusters' => $proposedClusters,
            'pool_gps' => $poolGps,
        ];
    }

    /**
     * Confirm and transactionally persist an edited/approved auto-generation preview.
     *
     * @param array<int, array<string, mixed>> $clustersPayload
     * @return Collection<int, GpCluster>
     */
    public function confirmAndSave(int $districtId, array $clustersPayload, string $strategy, User $user): Collection
    {
        if (empty($clustersPayload)) {
            throw ValidationException::withMessages([
                'clusters' => 'No clusters were provided for confirmation.',
            ]);
        }

        // Pre-validate uniqueness of all GP IDs across all proposed clusters in this batch
        $allGpIds = [];
        $count4 = 0;
        $count5 = 0;

        foreach ($clustersPayload as $idx => $c) {
            $type = $c['cluster_type'] ?? '';
            if (!in_array($type, [GpCluster::TYPE_4GP, GpCluster::TYPE_5GP], true)) {
                throw ValidationException::withMessages([
                    "clusters.{$idx}.cluster_type" => 'Invalid cluster type.',
                ]);
            }

            if ($type === GpCluster::TYPE_5GP) {
                $count5++;
            } else {
                $count4++;
            }

            $gps = $c['gps'] ?? [];
            $expectedGps = GpCluster::requiredGpsForType($type);
            if (count($gps) !== $expectedGps) {
                throw ValidationException::withMessages([
                    "clusters.{$idx}.gps" => "Cluster #" . ($idx + 1) . " must contain exactly {$expectedGps} Gram Panchayats.",
                ]);
            }

            foreach ($gps as $gRow) {
                $gpId = (int) ($gRow['gram_panchayat_id'] ?? 0);
                if ($gpId <= 0) {
                    throw ValidationException::withMessages([
                        "clusters.{$idx}.gps" => 'Every slot in a proposed cluster must have a valid Gram Panchayat selected.',
                    ]);
                }
                if (in_array($gpId, $allGpIds, true)) {
                    throw ValidationException::withMessages([
                        "clusters.{$idx}.gps" => "Duplicate Gram Panchayat ID #{$gpId} found across multiple proposed clusters.",
                    ]);
                }
                $allGpIds[] = $gpId;
            }
        }

        return DB::transaction(function () use ($districtId, $clustersPayload, $count4, $count5, $strategy, $user) {
            // Check target limits for entire batch upfront inside transaction lock
            if ($count4 > 0) {
                $this->clusterService->assertTargetNotExceeded($districtId, GpCluster::TYPE_4GP, $count4);
            }
            if ($count5 > 0) {
                $this->clusterService->assertTargetNotExceeded($districtId, GpCluster::TYPE_5GP, $count5);
            }

            $created = collect();
            foreach ($clustersPayload as $item) {
                $type = $item['cluster_type'];
                $gpIds = [];
                $allocMap = [];

                foreach ($item['gps'] as $gRow) {
                    $gpId = (int) $gRow['gram_panchayat_id'];
                    $gpIds[] = $gpId;
                    $allocMap[$gpId] = (int) ($gRow['participant_allocation'] ?? ($type === GpCluster::TYPE_4GP ? 4 : 3));
                }

                $cluster = $this->clusterService->createCluster([
                    'district_id' => $districtId,
                    'cluster_code' => $item['cluster_code'] ?? null,
                    'cluster_name' => $item['cluster_name'],
                    'cluster_type' => $type,
                    'coordinator_user_id' => $item['coordinator_user_id'] ?? null,
                    'generation_mode' => $strategy,
                    'status' => GpCluster::STATUS_ACTIVE,
                    'description' => $item['description'] ?? 'Generated via proposed cluster preview',
                ], $gpIds, $user, $allocMap);

                $created->push($cluster);
            }

            return $created;
        });
    }

    /**
     * Group unassigned GPs prioritizing same-block groupings first, then combining remaining GPs across blocks.
     *
     * @return array<int, array{gps: array<int, GramPanchayat>}>
     */
    protected function groupBlockWise(Collection $unassignedGps, int $count4Gp, int $count5Gp): array
    {
        $byBlock = $unassignedGps->groupBy('block_id')->map(fn(Collection $items) => $items->values())->all();
        $groups = [];
        $rem4 = $count4Gp;
        $rem5 = $count5Gp;

        // Pass 1: Form homogeneous same-block 5-GP clusters where a block has >= 5 unassigned GPs
        foreach ($byBlock as $blockId => $pool) {
            while ($rem5 > 0 && $pool->count() >= 5) {
                $groups[] = ['gps' => $pool->splice(0, 5)->all()];
                $rem5--;
            }
            $byBlock[$blockId] = $pool;
        }

        // Pass 2: Form homogeneous same-block 4-GP clusters where a block has >= 4 unassigned GPs
        foreach ($byBlock as $blockId => $pool) {
            while ($rem4 > 0 && $pool->count() >= 4) {
                $groups[] = ['gps' => $pool->splice(0, 4)->all()];
                $rem4--;
            }
            $byBlock[$blockId] = $pool;
        }

        // Pass 3: Combine leftover GPs across adjacent/ordered blocks in the district
        $leftovers = collect();
        foreach ($byBlock as $pool) {
            $leftovers = $leftovers->concat($pool);
        }

        while ($rem5 > 0 && $leftovers->count() >= 5) {
            $groups[] = ['gps' => $leftovers->splice(0, 5)->all()];
            $rem5--;
        }

        while ($rem4 > 0 && $leftovers->count() >= 4) {
            $groups[] = ['gps' => $leftovers->splice(0, 4)->all()];
            $rem4--;
        }

        return $groups;
    }

    /**
     * Sequential grouping ordered strictly by Block Name -> GP Name.
     *
     * @param array<int, int> $sizesQueue
     * @return array<int, array{gps: array<int, GramPanchayat>}>
     */
    protected function groupSequential(Collection $unassignedGps, array $sizesQueue): array
    {
        $pool = $unassignedGps->values();
        $groups = [];

        foreach ($sizesQueue as $size) {
            if ($pool->count() < $size) {
                break;
            }
            $groups[] = ['gps' => $pool->splice(0, $size)->all()];
        }

        return $groups;
    }
}
