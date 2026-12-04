@extends('layouts.app', ['title' => 'Auto Generate GP Clusters', 'headerTitle' => 'Automatic Cluster Generation'])

@section('content')
<div class="space-y-6"
    x-data="{
        districtId: '{{ old('district_id', $selectedDistrictId ?? '') }}',
        count4Gp: {{ (int) old('count_4gp', 1) }},
        count5Gp: {{ (int) old('count_5gp', 0) }},
        statsByDistrict: {{ \Illuminate\Support\Js::from($districtStats) }},
        get currentStats() {
            return this.statsByDistrict[this.districtId] || null;
        },
        get requiredGps() {
            return (Number(this.count4Gp || 0) * 4) + (Number(this.count5Gp || 0) * 5);
        }
    }">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">
                PROPOSED CLUSTER BUILDER
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">Automatic GP Cluster Generation</h1>
            <p class="text-xs text-slate-500 mt-1 max-w-2xl">
                Generate proposed 4-GP and 5-GP cluster groupings for unassigned active Gram Panchayats within a district. Always shows an editable preview before saving.
            </p>
        </div>

        <a href="{{ route('gp-clusters.create') }}"
            class="px-4 py-2.5 rounded-2xl bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs border border-slate-200 transition shrink-0">
            Manual Creation &rarr;
        </a>
    </div>

    @include('gp-clusters._nav')

    <!-- Honest GPS Coordinate Disclosure -->
    <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-xs text-amber-900 flex items-start space-x-3">
        <svg class="w-5 h-5 text-amber-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
        <div>
            <strong class="block">Important Grouping Disclosure (No GPS Coordinates in Master Registry):</strong>
            Because the master Gram Panchayat registry does not store latitude/longitude coordinates, proposed groupings use <strong>administrative Block membership</strong> and deterministic ordering rather than geographic GPS proximity. All generated results are clearly labeled as <strong>Proposed Groupings</strong> and require administrator review and explicit confirmation before saving.
        </div>
    </div>

    @if($errors->any())
    <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 space-y-1">
        @foreach($errors->all() as $err)
            <div>&bull; {{ $err }}</div>
        @endforeach
    </div>
    @endif

    <form method="POST" action="{{ route('gp-clusters.auto-generate.preview') }}" class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm space-y-6 text-xs">
        @csrf

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block font-semibold text-slate-700 mb-1">District <span class="text-rose-500">*</span></label>
                <select name="district_id" x-model="districtId" required
                    class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}">{{ $d->name }} ({{ $d->code }})</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Number of 4-GP Clusters</label>
                <input type="number" name="count_4gp" x-model.number="count4Gp" min="0" max="500" required
                    class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs font-bold focus:bg-white focus:border-blue-500 focus:outline-none">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Number of 5-GP Clusters</label>
                <input type="number" name="count_5gp" x-model.number="count5Gp" min="0" max="200" required
                    class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs font-bold focus:bg-white focus:border-blue-500 focus:outline-none">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Grouping Option <span class="text-rose-500">*</span></label>
                <select name="grouping_strategy" required
                    class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="auto_block_grouped">Block-wise Grouping (Same-Block First)</option>
                    <option value="auto_sequential">Sequential District/Block Order (For Manual Review)</option>
                </select>
            </div>
        </div>

        <!-- Live Requirement Calculator & Target Headroom -->
        <div x-show="currentStats" class="grid grid-cols-1 sm:grid-cols-4 gap-4 p-4 rounded-2xl bg-slate-50 border border-slate-200/80">
            <div>
                <span class="text-slate-400 font-semibold block">Required GPs Formula</span>
                <span class="text-base font-extrabold text-slate-900">
                    <span x-text="requiredGps">0</span> GPs
                </span>
                <span class="text-[11px] text-slate-500 block">
                    (4 &times; <span x-text="count4Gp">0</span>) + (5 &times; <span x-text="count5Gp">0</span>)
                </span>
            </div>

            <div>
                <span class="text-slate-400 font-semibold block">Unassigned Active GPs</span>
                <span class="text-base font-extrabold"
                      :class="currentStats && currentStats.unassigned_gps >= requiredGps ? 'text-emerald-600' : 'text-rose-600'"
                      x-text="currentStats ? currentStats.unassigned_gps : 0">0</span>
                <span class="text-[11px] text-slate-500 block">Available in selected district</span>
            </div>

            <div>
                <span class="text-slate-400 font-semibold block">Remaining 4-GP Target</span>
                <span class="text-base font-extrabold text-indigo-700"
                      x-text="currentStats ? currentStats.remaining_4gp : 0">0</span>
                <span class="text-[11px] text-slate-500 block">
                    Target: <span x-text="currentStats ? currentStats.target_4gp : 0">0</span>
                </span>
            </div>

            <div>
                <span class="text-slate-400 font-semibold block">Remaining 5-GP Target</span>
                <span class="text-base font-extrabold text-purple-700"
                      x-text="currentStats ? currentStats.remaining_5gp : 0">0</span>
                <span class="text-[11px] text-slate-500 block">
                    Target: <span x-text="currentStats ? currentStats.target_5gp : 0">0</span>
                </span>
            </div>
        </div>

        <!-- Default 5-GP Allocation Preset -->
        <div x-show="count5Gp > 0" class="p-4 rounded-2xl border border-indigo-100 bg-indigo-50/40 space-y-2" style="display: none;">
            <span class="font-bold text-indigo-900 block">Default Participant Split for Proposed 5-GP Clusters (Must Total 16)</span>
            <div class="grid grid-cols-5 gap-2 max-w-md">
                @foreach([4, 3, 3, 3, 3] as $idx => $defaultVal)
                <div>
                    <label class="text-[10px] text-slate-500 block">GP {{ $idx + 1 }}</label>
                    <input type="number" name="alloc_5gp[]" value="{{ old("alloc_5gp.{$idx}", $defaultVal) }}" min="1" max="16"
                        class="w-full rounded-lg border border-indigo-200 bg-white p-1.5 text-center font-bold">
                </div>
                @endforeach
            </div>
        </div>

        <div class="flex items-center justify-end space-x-3 pt-2 border-t border-slate-100">
            <button type="submit"
                :disabled="requiredGps <= 0"
                class="px-6 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white font-semibold shadow-md shadow-indigo-600/20 transition cursor-pointer">
                Generate Proposed Grouping Preview &rarr;
            </button>
        </div>
    </form>

</div>
@endsection
