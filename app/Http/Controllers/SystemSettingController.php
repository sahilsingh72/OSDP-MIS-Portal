<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\TrainingTier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SystemSettingController extends Controller
{
    /**
     * Display system settings form.
     */
    public function index(): View
    {
        $this->authorize('viewAny', SystemSetting::class);

        $settings = SystemSetting::all()->groupBy('group');
        $tiers = TrainingTier::orderBy('id')->get();

        return view('settings.index', compact('settings', 'tiers'));
    }

    /**
     * Update settings.
     */
    public function update(Request $request): RedirectResponse
    {
        $this->authorize('update', SystemSetting::class);

        $inputs = $request->except(['_token', '_method']);

        foreach ($inputs as $key => $value) {
            $setting = SystemSetting::where('key', $key)->first();
            if ($setting) {
                $setting->update(['value' => $value]);
            }
        }

        AuditLog::record('settings_updated', null, null, $inputs);

        return back()->with('status', 'System operational settings updated successfully.');
    }

    /**
     * Update total participant count per batch for each training tier.
     */
    public function updateTierCapacities(Request $request): RedirectResponse
    {
        $this->authorize('update', SystemSetting::class);

        $validated = $request->validate([
            'tier_batch_sizes' => ['required', 'array', 'min:1'],
            'tier_batch_sizes.*' => ['required', 'integer', 'min:1', 'max:500'],
        ], [
            'tier_batch_sizes.*.required' => 'Please enter a participant count for each tier.',
            'tier_batch_sizes.*.integer' => 'Participant count must be a whole number.',
            'tier_batch_sizes.*.min' => 'Participant count must be at least 1.',
            'tier_batch_sizes.*.max' => 'Participant count cannot exceed 500.',
        ]);

        $tiers = TrainingTier::whereIn('id', array_keys($validated['tier_batch_sizes']))
            ->get()
            ->keyBy('id');

        $oldValues = [];
        $newValues = [];

        DB::transaction(function () use ($tiers, $validated, &$oldValues, &$newValues) {
            foreach ($validated['tier_batch_sizes'] as $tierId => $batchSize) {
                $tier = $tiers->get((int) $tierId);
                if (!$tier) {
                    continue;
                }

                $newSize = (int) $batchSize;
                if ($tier->target_batch_size !== $newSize) {
                    $oldValues[$tier->code] = $tier->target_batch_size;
                    $newValues[$tier->code] = $newSize;
                    $tier->update(['target_batch_size' => $newSize]);
                }
            }
        });

        if (!empty($newValues)) {
            AuditLog::record('tier_batch_capacities_updated', null, $oldValues, $newValues);
        }

        return back()->with('status', 'Batch participant counts by training tier updated successfully.');
    }
}
