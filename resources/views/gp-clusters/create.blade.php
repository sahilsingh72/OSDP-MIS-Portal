@extends('layouts.app', ['title' => 'Create GP Cluster', 'headerTitle' => 'Cluster Creation'])

@section('content')
<div class="space-y-6"
    x-data="clusterCreator({
        initialDistrictId: '{{ old('district_id', $defaultDistrictId ?? '') }}',
        initialType: '{{ old('cluster_type', '4_gp') }}',
        initialSelectedGps: {{ \Illuminate\Support\Js::from(array_map('intval', old('gram_panchayat_ids', []))) }},
        initialAllocations: {{ \Illuminate\Support\Js::from(old('allocations', [])) }}
    })">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                STEP-BY-STEP CLUSTER FORMATION
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">Create GP Cluster</h1>
            <p class="text-xs text-slate-500 mt-1">
                Group 4 or 5 active Gram Panchayats within the same district into one 16-participant OSDP 2.0 training batch.
            </p>
        </div>

        <a href="{{ route('gp-clusters.auto-generate') }}"
            class="px-4 py-2.5 rounded-2xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-semibold text-xs border border-indigo-200 transition shrink-0">
            Switch to Auto Generator &rarr;
        </a>
    </div>

    @include('gp-clusters._nav')

    @if($errors->any())
    <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 space-y-1">
        <div class="font-bold">Please fix the following validation errors:</div>
        @foreach($errors->all() as $err)
            <div>&bull; {{ $err }}</div>
        @endforeach
    </div>
    @endif

    <form method="POST" action="{{ route('gp-clusters.store') }}" class="space-y-6 text-xs">
        @csrf

        <!-- Step 1 & Step 2: District & Cluster Type -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- Step 1 -->
            <div class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm space-y-4">
                <div class="flex items-center space-x-2 pb-2 border-b border-slate-100">
                    <span class="w-6 h-6 rounded-full bg-blue-600 text-white font-bold flex items-center justify-center text-[11px]">1</span>
                    <h2 class="text-sm font-bold text-slate-900">Step 1: Select District</h2>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">District <span class="text-rose-500">*</span></label>
                    <select name="district_id" x-model="districtId" @change="loadDistrictData()" required
                        class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">-- Select Active District --</option>
                        @foreach($districts as $d)
                            <option value="{{ $d->id }}">{{ $d->name }} ({{ $d->code }})</option>
                        @endforeach
                    </select>
                </div>

                <div x-show="loadingGps" class="text-blue-600 font-semibold flex items-center space-x-2" style="display: none;">
                    <svg class="animate-spin h-4 w-4 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                    <span>Loading district Gram Panchayats &amp; target headroom...</span>
                </div>

                <div x-show="districtStats && !loadingGps" class="grid grid-cols-3 gap-2 pt-1 text-center" style="display: none;">
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[10px] text-slate-500 block">Unassigned GPs</span>
                        <strong class="text-sm text-emerald-700" x-text="districtStats ? districtStats.unassigned_gps : 0">0</strong>
                    </div>
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[10px] text-slate-500 block">4-GP Progress</span>
                        <strong class="text-sm text-indigo-700" x-text="districtStats ? (districtStats.active_4gp + ' / ' + (districtStats.target_4gp ?? '—')) : '—'"></strong>
                    </div>
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[10px] text-slate-500 block">5-GP Progress</span>
                        <strong class="text-sm text-purple-700" x-text="districtStats ? (districtStats.active_5gp + ' / ' + (districtStats.target_5gp ?? '—')) : '—'"></strong>
                    </div>
                </div>
            </div>

            <!-- Step 2 -->
            <div class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm space-y-4">
                <div class="flex items-center space-x-2 pb-2 border-b border-slate-100">
                    <span class="w-6 h-6 rounded-full bg-blue-600 text-white font-bold flex items-center justify-center text-[11px]">2</span>
                    <h2 class="text-sm font-bold text-slate-900">Step 2: Select Cluster Type</h2>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="p-4 rounded-2xl border-2 cursor-pointer transition flex items-start space-x-3"
                        :class="clusterType === '4_gp' ? 'border-blue-600 bg-blue-50/50' : 'border-slate-200 hover:border-slate-300'">
                        <input type="radio" name="cluster_type" value="4_gp" x-model="clusterType" @change="onTypeChanged()" class="mt-0.5 text-blue-600">
                        <div>
                            <div class="font-bold text-slate-900 text-sm">Cluster of 4 GPs</div>
                            <div class="text-[11px] text-slate-500 mt-0.5">4 Gram Panchayats &times; 4 participants each = <strong>16 participants</strong></div>
                        </div>
                    </label>

                    <label class="p-4 rounded-2xl border-2 cursor-pointer transition flex items-start space-x-3"
                        :class="clusterType === '5_gp' ? 'border-indigo-600 bg-indigo-50/50' : 'border-slate-200 hover:border-slate-300'">
                        <input type="radio" name="cluster_type" value="5_gp" x-model="clusterType" @change="onTypeChanged()" class="mt-0.5 text-indigo-600">
                        <div>
                            <div class="font-bold text-slate-900 text-sm">Cluster of 5 GPs</div>
                            <div class="text-[11px] text-slate-500 mt-0.5">5 Gram Panchayats totaling <strong>16 participants</strong> (e.g. 4, 3, 3, 3, 3)</div>
                        </div>
                    </label>
                </div>
            </div>
        </div>

        <!-- Step 3: Cluster Details -->
        <div class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm space-y-4">
            <div class="flex items-center space-x-2 pb-2 border-b border-slate-100">
                <span class="w-6 h-6 rounded-full bg-blue-600 text-white font-bold flex items-center justify-center text-[11px]">3</span>
                <h2 class="text-sm font-bold text-slate-900">Step 3: Cluster Details</h2>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Cluster Name <span class="text-rose-500">*</span></label>
                    <input type="text" name="cluster_name" value="{{ old('cluster_name') }}" required
                        placeholder="e.g. Angul Sadar North Cluster 1"
                        class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Cluster Code (Auto Generated)</label>
                    <input type="text" :value="suggestedCode" readonly
                        class="w-full rounded-xl border border-slate-200 bg-slate-100 p-2.5 text-xs font-mono font-bold text-slate-700 cursor-not-allowed">
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Number of GPs Required</label>
                    <input type="text" :value="requiredGps + ' Gram Panchayats'" readonly
                        class="w-full rounded-xl border border-slate-200 bg-slate-100 p-2.5 text-xs font-bold text-slate-700 cursor-not-allowed">
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Expected Participants</label>
                    <input type="text" value="16 Participants" readonly
                        class="w-full rounded-xl border border-slate-200 bg-slate-100 p-2.5 text-xs font-bold text-slate-700 cursor-not-allowed">
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Cluster Coordinator (Optional)</label>
                    <select name="coordinator_user_id" class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">-- Optional Coordinator --</option>
                        @foreach($coordinators as $coord)
                            <option value="{{ $coord->id }}" {{ old('coordinator_user_id') == $coord->id ? 'selected' : '' }}>
                                {{ $coord->name }}{{ $coord->designation ? ' (' . $coord->designation . ')' : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Status</label>
                    <select name="status" class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="active" {{ old('status', 'active') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ old('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                    </select>
                </div>

                <div class="sm:col-span-2">
                    <label class="block font-semibold text-slate-700 mb-1">Description / Grouping Notes</label>
                    <input type="text" name="description" value="{{ old('description') }}"
                        placeholder="Optional geographical proximity / cluster grouping notes"
                        class="w-full rounded-xl border border-slate-300 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>
        </div>

        <!-- Step 4: Assign Gram Panchayats -->
        <div class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-slate-100">
                <div class="flex items-center space-x-2">
                    <span class="w-6 h-6 rounded-full bg-blue-600 text-white font-bold flex items-center justify-center text-[11px]">4</span>
                    <div>
                        <h2 class="text-sm font-bold text-slate-900">Step 4: Assign Gram Panchayats</h2>
                        <p class="text-[11px] text-slate-500">Select exactly <strong x-text="requiredGps">4</strong> unassigned active GPs from the selected district (cross-block allowed).</p>
                    </div>
                </div>

                <div class="flex items-center space-x-2">
                    <span class="px-3 py-1.5 rounded-xl font-extrabold text-xs border"
                        :class="selectedGpIds.length === requiredGps ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'">
                        Selected: <span x-text="selectedGpIds.length">0</span> / <span x-text="requiredGps">4</span> GPs
                    </span>
                </div>
            </div>

            <!-- GP Search & Filter Toolbar -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <input type="text" x-model="gpSearch" placeholder="Search GP name or code..."
                    class="rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-2 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">

                <select x-model="blockFilter" class="rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-2 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Blocks in District</option>
                    <template x-for="blk in blocks" :key="blk.id">
                        <option :value="String(blk.id)" x-text="blk.name"></option>
                    </template>
                </select>

                <select x-model="availabilityFilter" class="rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-2 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="available">Available (Unassigned Only)</option>
                    <option value="all">Show All District GPs</option>
                    <option value="assigned">Assigned Only</option>
                </select>
            </div>

            <!-- GP Selection Table -->
            <div class="max-h-80 overflow-y-auto rounded-xl border border-slate-200">
                <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                    <thead class="bg-slate-50 text-slate-600 uppercase font-semibold sticky top-0">
                        <tr>
                            <th class="px-4 py-2.5 w-12 text-center">Select</th>
                            <th class="px-4 py-2.5">GP Name</th>
                            <th class="px-4 py-2.5">GP Code</th>
                            <th class="px-4 py-2.5">Block Name</th>
                            <th class="px-4 py-2.5">District Name</th>
                            <th class="px-4 py-2.5 text-center">Assignment Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="gp in filteredGps" :key="gp.id">
                            <tr class="transition"
                                :class="gp.is_assigned ? 'bg-slate-50/70 opacity-60' : (isGpSelected(gp.id) ? 'bg-blue-50/60' : 'hover:bg-slate-50')">
                                <td class="px-4 py-2.5 text-center">
                                    <input type="checkbox"
                                        :checked="isGpSelected(gp.id)"
                                        :disabled="gp.is_assigned || (!isGpSelected(gp.id) && selectedGpIds.length >= requiredGps)"
                                        @change="toggleGp(gp.id)"
                                        class="w-4 h-4 rounded text-blue-600 border-slate-300 focus:ring-blue-500 cursor-pointer disabled:cursor-not-allowed">
                                </td>
                                <td class="px-4 py-2.5 font-bold text-slate-900" x-text="gp.name"></td>
                                <td class="px-4 py-2.5 font-mono text-slate-500" x-text="gp.code"></td>
                                <td class="px-4 py-2.5 text-slate-700" x-text="gp.block_name"></td>
                                <td class="px-4 py-2.5 text-slate-600" x-text="gp.district_name"></td>
                                <td class="px-4 py-2.5 text-center">
                                    <span x-show="!gp.is_assigned" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        Available
                                    </span>
                                    <span x-show="gp.is_assigned" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-200 text-slate-700">
                                        Assigned (<span x-text="gp.assigned_cluster_code"></span>)
                                    </span>
                                </td>
                            </tr>
                        </template>

                        <tr x-show="filteredGps.length === 0">
                            <td colspan="6" class="px-4 py-8 text-center text-slate-400">
                                <span x-show="!districtId">Select a district in Step 1 to load Gram Panchayats.</span>
                                <span x-show="districtId && !loadingGps">No Gram Panchayats match your current filters.</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Selected GPs & Configurable Participant Allocation Summary -->
            <div x-show="selectedGpObjects.length > 0" class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3" style="display: none;">
                <div class="flex items-center justify-between">
                    <span class="font-bold text-slate-800">Selected Gram Panchayats &amp; Participant Allocation</span>
                    <span class="px-2.5 py-1 rounded-lg font-bold"
                        :class="totalParticipants === 16 ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'">
                        Total Participants: <span x-text="totalParticipants">0</span> / 16
                    </span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                    <template x-for="(gp, index) in selectedGpObjects" :key="gp.id">
                        <div class="bg-white rounded-xl p-3 border border-slate-200 space-y-2">
                            <input type="hidden" name="gram_panchayat_ids[]" :value="gp.id">
                            <div class="flex items-start justify-between gap-1">
                                <div class="min-w-0">
                                    <div class="font-bold text-slate-900 truncate" x-text="gp.name"></div>
                                    <div class="text-[10px] text-slate-500 truncate" x-text="gp.block_name"></div>
                                </div>
                                <button type="button" @click="toggleGp(gp.id)" class="text-slate-400 hover:text-rose-600 cursor-pointer" title="Remove">
                                    &times;
                                </button>
                            </div>
                            <div>
                                <label class="block text-[10px] font-semibold text-slate-500 mb-0.5">Participants</label>
                                <input type="number"
                                    :name="'allocations[' + gp.id + ']'"
                                    x-model.number="allocations[gp.id]"
                                    min="1" max="16"
                                    :readonly="clusterType === '4_gp'"
                                    class="w-full rounded-lg border border-slate-200 px-2 py-1 text-xs font-bold text-center"
                                    :class="clusterType === '4_gp' ? 'bg-slate-100 text-slate-600' : 'bg-white text-slate-900'">
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Save Action -->
            <div class="pt-3 border-t border-slate-200 flex items-center justify-between">
                <a href="{{ route('gp-clusters.index') }}" class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                    Cancel
                </a>

                <button type="submit"
                    :disabled="!canSubmit"
                    class="px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed text-white font-semibold shadow-md shadow-blue-600/20 transition cursor-pointer">
                    Save GP Cluster &amp; Lock Assignments
                </button>
            </div>
        </div>
    </form>

</div>

<script>
function clusterCreator(config) {
    return {
        districtId: config.initialDistrictId,
        clusterType: config.initialType || '4_gp',
        loadingGps: false,
        gps: [],
        blocks: [],
        districtStats: null,
        suggestedCodes: { '4_gp': 'CLUS-AUTO', '5_gp': 'CLUS-AUTO' },
        gpSearch: '',
        blockFilter: '',
        availabilityFilter: 'available',
        selectedGpIds: Array.isArray(config.initialSelectedGps) ? config.initialSelectedGps.map(Number) : [],
        allocations: config.initialAllocations || {},

        init() {
            if (this.districtId) {
                this.loadDistrictData(true);
            }
        },

        get requiredGps() {
            return this.clusterType === '5_gp' ? 5 : 4;
        },

        get suggestedCode() {
            return this.suggestedCodes[this.clusterType] || 'CLUS-AUTO';
        },

        get filteredGps() {
            const q = this.gpSearch.trim().toLowerCase();
            return this.gps.filter(g => {
                if (this.blockFilter && String(g.block_id) !== String(this.blockFilter)) return false;
                if (this.availabilityFilter === 'available' && g.is_assigned) return false;
                if (this.availabilityFilter === 'assigned' && !g.is_assigned) return false;
                if (q !== '') {
                    return g.name.toLowerCase().includes(q)
                        || g.code.toLowerCase().includes(q)
                        || g.block_name.toLowerCase().includes(q);
                }
                return true;
            });
        },

        get selectedGpObjects() {
            return this.selectedGpIds
                .map(id => this.gps.find(g => Number(g.id) === Number(id)))
                .filter(Boolean);
        },

        get totalParticipants() {
            return this.selectedGpIds.reduce((sum, id) => sum + Number(this.allocations[id] || 0), 0);
        },

        get canSubmit() {
            return Boolean(this.districtId)
                && this.selectedGpIds.length === this.requiredGps
                && this.totalParticipants === 16;
        },

        isGpSelected(id) {
            return this.selectedGpIds.includes(Number(id));
        },

        toggleGp(id) {
            const numId = Number(id);
            if (this.isGpSelected(numId)) {
                this.selectedGpIds = this.selectedGpIds.filter(i => i !== numId);
                delete this.allocations[numId];
            } else {
                if (this.selectedGpIds.length >= this.requiredGps) return;
                this.selectedGpIds.push(numId);
            }
            this.recalculateDefaultAllocations();
        },

        onTypeChanged() {
            if (this.selectedGpIds.length > this.requiredGps) {
                this.selectedGpIds = this.selectedGpIds.slice(0, this.requiredGps);
            }
            this.recalculateDefaultAllocations();
        },

        recalculateDefaultAllocations() {
            if (this.clusterType === '4_gp') {
                this.selectedGpIds.forEach(id => { this.allocations[id] = 4; });
                return;
            }
            // For 5-GP default cleanly to [4, 3, 3, 3, 3] whenever allocations haven't been customized yet
            const defaults = [4, 3, 3, 3, 3];
            this.selectedGpIds.forEach((id, idx) => {
                this.allocations[id] = defaults[idx] || 3;
            });
        },

        async loadDistrictData(preserveSelection = false) {
            if (!preserveSelection) {
                this.selectedGpIds = [];
                this.allocations = {};
            }
            this.blockFilter = '';
            if (!this.districtId) {
                this.gps = [];
                this.blocks = [];
                this.districtStats = null;
                return;
            }

            this.loadingGps = true;
            try {
                const res = await fetch('/gp-clusters/api/districts/' + this.districtId + '/gps');
                const data = await res.json();
                this.gps = data.gps || [];
                this.blocks = data.blocks || [];
                this.districtStats = data.stats || null;
                this.suggestedCodes = data.suggested_codes || this.suggestedCodes;
            } finally {
                this.loadingGps = false;
            }
        }
    };
}
</script>
@endsection
