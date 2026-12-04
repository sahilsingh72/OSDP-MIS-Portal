<?php

namespace App\Http\Requests;

use App\Models\GpCluster;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGpClusterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (!$user) {
            return false;
        }

        $districtId = (int) $this->input('district_id', 0);
        return $districtId > 0
            ? $user->can('manageInDistrict', [GpCluster::class, $districtId])
            : $user->can('create', GpCluster::class);
    }

    public function rules(): array
    {
        return [
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'cluster_type' => ['required', Rule::in([GpCluster::TYPE_4GP, GpCluster::TYPE_5GP])],
            'cluster_name' => ['required', 'string', 'max:255'],
            'coordinator_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'description' => ['nullable', 'string', 'max:1500'],
            'status' => ['nullable', Rule::in([GpCluster::STATUS_ACTIVE, GpCluster::STATUS_INACTIVE])],
            'gram_panchayat_ids' => ['required', 'array'],
            'gram_panchayat_ids.*' => ['integer', 'exists:gram_panchayats,id'],
            'allocations' => ['nullable', 'array'],
            'allocations.*' => ['integer', 'min:1', 'max:16'],
        ];
    }

    public function messages(): array
    {
        return [
            'district_id.required' => 'Please select a District.',
            'cluster_type.required' => 'Please choose a Cluster Type (4-GP or 5-GP).',
            'cluster_name.required' => 'Cluster Name is mandatory.',
            'gram_panchayat_ids.required' => 'Please select the required number of Gram Panchayats for this cluster.',
        ];
    }
}
