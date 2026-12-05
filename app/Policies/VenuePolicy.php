<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Venue;

class VenuePolicy
{
    /**
     * Determine whether the user can view any venues.
     */
    public function viewAny(User $user): bool
    {
        return $user->canAny(['master-data.view', 'master-data.manage', 'venues.create', 'venues.edit']);
    }

    /**
     * Determine whether the user can view the venue.
     */
    public function view(User $user, Venue $venue): bool
    {
        return $user->canAny(['master-data.view', 'master-data.manage', 'venues.create', 'venues.edit']);
    }

    /**
     * Determine whether the user can create venues.
     */
    public function create(User $user): bool
    {
        return $user->can('venues.create');
    }

    /**
     * Determine whether the user can update the venue (district-scoped for district roles).
     */
    public function update(User $user, Venue $venue): bool
    {
        if (!$user->can('venues.edit')) {
            return false;
        }

        $scopedIds = $user->accessibleDistrictIds();

        return $scopedIds === null || in_array((int) $venue->district_id, $scopedIds, true);
    }

    /**
     * Determine whether the user can delete the venue (district-scoped for district roles).
     */
    public function delete(User $user, Venue $venue): bool
    {
        if (!$user->can('master-data.manage')) {
            return false;
        }

        $scopedIds = $user->accessibleDistrictIds();

        return $scopedIds === null || in_array((int) $venue->district_id, $scopedIds, true);
    }
}
