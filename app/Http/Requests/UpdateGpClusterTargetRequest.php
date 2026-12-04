<?php

namespace App\Http\Requests;

use App\Models\GpCluster;
use Illuminate\Foundation\Http\FormRequest;

class UpdateGpClusterTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('configureTargets', GpCluster::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'target_4gp_clusters' => ['required', 'integer', 'min:0', 'max:2000'],
            'target_5gp_clusters' => ['required', 'integer', 'min:0', 'max:1000'],
            'district_level_batches' => ['nullable', 'integer', 'min:0', 'max:100'],
            'block_level_batches' => ['nullable', 'integer', 'min:0', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
