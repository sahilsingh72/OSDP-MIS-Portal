@extends('layouts.app', ['title' => 'System Settings', 'headerTitle' => 'System Configuration'])

@section('content')
<div class="max-w-3xl mx-auto space-y-6">

    <div>
        <h1 class="text-xl font-bold text-slate-900 tracking-tight">System Settings & Operational Parameters</h1>
        <p class="text-xs text-slate-500 mt-0.5">Configure 48-hour submission deadline SLAs, evidence file size thresholds, and extensions</p>
    </div>

    <form action="{{ route('settings.update') }}" method="POST" class="bg-white rounded-2xl border border-slate-200/80 shadow-sm p-6 sm:p-8 space-y-6 text-xs">
        @csrf

        @foreach($settings as $group => $groupSettings)
        <div class="space-y-4">
            <h2 class="text-sm font-bold text-slate-900 uppercase tracking-wider pb-2 border-b border-slate-200">
                {{ ucfirst($group) }} Configuration
            </h2>

            <div class="space-y-4">
                @foreach($groupSettings as $setting)
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 items-center">
                    <div>
                        <label class="block font-bold text-slate-800">{{ str_replace('_', ' ', ucfirst($setting->key)) }}</label>
                        <span class="text-[11px] text-slate-400 block">{{ $setting->description }}</span>
                    </div>
                    <div class="sm:col-span-2">
                        <input type="text" name="{{ $setting->key }}" value="{{ old($setting->key, $setting->value) }}"
                            class="w-full rounded-xl border border-slate-300 p-2.5 text-xs focus:border-blue-500 focus:outline-none">
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endforeach

        <div class="pt-4 border-t border-slate-200 flex justify-end">
            <button type="submit" class="px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold transition shadow-md shadow-blue-500/20">
                Save System Settings
            </button>
        </div>
    </form>

    <!-- Batch Participant Count by Training Tier Card -->
    <form action="{{ route('settings.tier-capacities.update') }}" method="POST" class="bg-white rounded-2xl border border-slate-200/80 shadow-sm p-6 sm:p-8 space-y-6 text-xs">
        @csrf

        <div class="space-y-1 pb-2 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-slate-900 uppercase tracking-wider">
                    Batch Participant Count by Training Tier
                </h2>
                <p class="text-[11px] text-slate-400">
                    Set the default total participant count per batch for each training tier. Used when scheduling new batches and in tier reports.
                </p>
            </div>
            <span class="self-start sm:self-auto px-2.5 py-1 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200 whitespace-nowrap">
                {{ $tiers->count() }} Training Tiers
            </span>
        </div>

        @if($tiers->isEmpty())
            <p class="text-slate-500 italic">No training tiers configured.</p>
        @else
            <div class="space-y-4">
                @foreach($tiers as $tier)
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-center p-3.5 rounded-xl border border-slate-200/80 bg-slate-50/50">
                    <div class="sm:col-span-2">
                        <div class="flex items-center gap-2">
                            <label for="tier_batch_size_{{ $tier->id }}" class="font-bold text-slate-800 text-xs">
                                {{ $tier->name }}
                            </label>
                            <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-slate-200/70 text-slate-600">
                                {{ $tier->target_duration_hours }} hrs
                            </span>
                            @if(!$tier->is_active)
                                <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-600 border border-rose-200">
                                    Inactive
                                </span>
                            @endif
                        </div>
                        @if($tier->description)
                            <span class="text-[11px] text-slate-400 block mt-0.5">{{ $tier->description }}</span>
                        @endif
                    </div>
                    <div>
                        <div class="flex items-center rounded-xl border border-slate-300 bg-white overflow-hidden focus-within:border-blue-500">
                            <input
                                id="tier_batch_size_{{ $tier->id }}"
                                type="number"
                                name="tier_batch_sizes[{{ $tier->id }}]"
                                min="1"
                                max="500"
                                required
                                value="{{ old('tier_batch_sizes.' . $tier->id, $tier->target_batch_size) }}"
                                class="w-full min-w-0 border-0 bg-transparent p-2.5 text-xs font-semibold text-slate-800 focus:outline-none focus:ring-0">
                            <span class="px-3 py-2.5 bg-slate-50 border-l border-slate-200 text-[11px] font-medium text-slate-500 whitespace-nowrap select-none">
                                participants
                            </span>
                        </div>
                        @error("tier_batch_sizes.{$tier->id}")
                            <p class="text-[11px] text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                @endforeach
            </div>

            <div class="pt-4 border-t border-slate-200 flex justify-end">
                <button type="submit" class="px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold transition shadow-md shadow-blue-500/20">
                    Save Batch Participant Counts
                </button>
            </div>
        @endif
    </form>

</div>
@endsection
