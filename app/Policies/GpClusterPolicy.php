<?php

namespace App\Policies;

use App\Models\GpCluster;
use App\Models\User;

class GpClusterPolicy
{
    /**
     * Determine whether the user can view any GP cluster pages.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('gp-clusters.view') || $user->hasRole(['super-admin', 'pmu', 'ocac']);
    }

    /**
     * Determine whether the user can view a specific GP cluster.
     */
    public function view(User $user, GpCluster $gpCluster): bool
    {
        if (!$this->viewAny($user)) {
            return false;
        }

        if ($user->hasRole(['super-admin', 'pmu', 'ocac'])) {
            return true;
        }

        if ($user->hasRole(['district-coordinator', 'field-monitor'])) {
            return $this->userHasDistrict($user, $gpCluster->district_id);
        }

        if ($user->hasRole('field-trainer')) {
            if ($user->block_id) {
                return (int) $gpCluster->primary_block_id === (int) $user->block_id
                    || $gpCluster->activeMembers()
                        ->whereHas('gramPanchayat', fn($q) => $q->where('block_id', $user->block_id))
                        ->exists();
            }

            return $this->userHasDistrict($user, $gpCluster->district_id);
        }

        return false;
    }

    /**
     * Determine whether the user can access GP cluster creation screens.
     */
    public function create(User $user): bool
    {
        if (!$user->can('gp-clusters.manage') && !$user->hasRole(['super-admin', 'pmu'])) {
            return false;
        }

        if ($user->hasRole(['super-admin', 'pmu'])) {
            return true;
        }

        if ($user->hasRole('district-coordinator')) {
            return $user->assignedDistricts()->exists() || !is_null($user->district_id);
        }

        return false;
    }

    /**
     * Determine whether the user can create or modify GP clusters inside a given district.
     */
    public function manageInDistrict(User $user, int $districtId): bool
    {
        if (!$user->can('gp-clusters.manage') && !$user->hasRole(['super-admin', 'pmu'])) {
            return false;
        }

        if ($user->hasRole(['super-admin', 'pmu'])) {
            return true;
        }

        if ($user->hasRole('district-coordinator')) {
            return $this->userHasDistrict($user, $districtId);
        }

        return false;
    }

    /**
     * Determine whether the user can update a specific GP cluster.
     */
    public function update(User $user, GpCluster $gpCluster): bool
    {
        return $this->manageInDistrict($user, (int) $gpCluster->district_id);
    }

    /**
     * Determine whether the user can delete a specific GP cluster.
     */
    public function delete(User $user, GpCluster $gpCluster): bool
    {
        return $this->manageInDistrict($user, (int) $gpCluster->district_id);
    }

    /**
     * Determine whether the user can configure state/district-wise cluster targets.
     */
    public function configureTargets(User $user): bool
    {
        return $user->can('gp-clusters.configure') || $user->hasRole(['super-admin', 'pmu']);
    }

    /**
     * Determine whether the user can update a specific district's cluster target configuration.
     */
    public function configureDistrictTarget(User $user, \App\Models\GpClusterTarget $target): bool
    {
        if (!$this->configureTargets($user)) {
            return false;
        }

        if ($user->hasRole(['super-admin', 'pmu'])) {
            return true;
        }

        return $this->userHasDistrict($user, (int) $target->district_id);
    }

    /**
     * Determine whether the user can import/overwrite statewide Excel targets for all districts.
     */
    public function importExcelTargets(User $user): bool
    {
        return $this->configureTargets($user) && $user->hasRole(['super-admin', 'pmu']);
    }

    protected function userHasDistrict(User $user, int $districtId): bool
    {
        return $user->isAssignedToDistrict($districtId) || (int) $user->district_id === $districtId;
    }
}
