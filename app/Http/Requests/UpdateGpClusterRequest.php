<?php

namespace App\Http\Requests;

use App\Models\GpCluster;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGpClusterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $cluster = $this->route('gpCluster');
        return $cluster instanceof GpCluster && $this->user()?->can('update', $cluster);
    }

    public function rules(): array
    {
        return [
            'cluster_name' => ['required', 'string', 'max:255'],
            'coordinator_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'description' => ['nullable', 'string', 'max:1500'],
            'status' => ['required', Rule::in([GpCluster::STATUS_ACTIVE, GpCluster::STATUS_INACTIVE])],
        ];
    }
}
