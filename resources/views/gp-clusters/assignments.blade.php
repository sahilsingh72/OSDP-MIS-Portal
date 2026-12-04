@extends('layouts.app', ['title' => 'GP Assignment Management', 'headerTitle' => 'GP Assignment Management'])

@section('content')
<div class="space-y-6"
     x-data="{
        districtId: '{{ $filterDistrictId > 0 ? $filterDistrictId : '' }}',
        blockId: '{{ $filterBlockId ?? '' }}',
        blocks: {{ \Illuminate\Support\Js::from($blocks->map(fn($b) => ['id' => $b->id, 'name' => $b->name])->values()) }},
        targetClusters: {{ \Illuminate\Support\Js::from($targetClusters) }},
        modalOpen: false,
        modalGp: null,
        actionMode: 'fill_slot',
        selectedClusterId: '',
        replaceGpId: '',
        async loadBlocks() {
            this.blockId = '';
            if (!this.districtId) { this.blocks = []; return; }
            const res = await fetch('/api/districts/' + this.districtId + '/blocks');
            this.blocks = await res.json();
        },
        openAssignModal(gp) {
            this.modalGp = gp;
            const districtClusters = this.districtClustersForModal();
            const openSlotCluster = districtClusters.find(c => c.has_open_slot);
            if (openSlotCluster) {
                this.actionMode = 'fill_slot';
                this.selectedClusterId = String(openSlotCluster.id);
            } else if (districtClusters.length > 0) {
                this.actionMode = 'replace';
                this.selectedClusterId = String(districtClusters[0].id);
            } else {
                this.actionMode = 'fill_slot';
                this.selectedClusterId = '';
            }
            this.replaceGpId = '';
            this.modalOpen = true;
        },
        districtClustersForModal() {
            if (!this.modalGp) return [];
            return this.targetClusters.filter(c => Number(c.district_id) === Number(this.modalGp.district_id));
        },
        filteredClustersForMode() {
            const list = this.districtClustersForModal();
            if (this.actionMode === 'fill_slot') {
                return list.filter(c => c.has_open_slot);
            }
            return list.filter(c => c.members && c.members.length > 0);
        },
        currentClusterMembers() {
            const c = this.targetClusters.find(item => String(item.id) === String(this.selectedClusterId));
            return c ? c.members : [];
        }
     }">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                GRAM PANCHAYAT ASSIGNMENT TRACKER
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">GP Assignment Management</h1>
            <p class="text-xs text-slate-500 mt-1">
                Inspect assigned vs unassigned Gram Panchayats across official Odisha master records, verify 1-to-1 cluster integrity, or assign GPs directly.
            </p>
        </div>

        @if($canManageAny)
        <div class="flex items-center space-x-2 shrink-0 text-xs">
            <a href="{{ route('gp-clusters.create') }}"
                class="px-4 py-2.5 rounded-2xl bg-blue-600 hover:bg-blue-700 text-white font-semibold shadow-md shadow-blue-600/20 transition">
                + Form New Cluster
            </a>
        </div>
        @endif
    </div>

    @include('gp-clusters._nav')

    @if($errors->any())
        <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800 space-y-1">
            <div class="font-bold">Assignment could not be processed:</div>
            <ul class="list-disc pl-5 space-y-0.5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <!-- 5 KPI Cards -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 text-xs">
        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Total Active GPs</span>
            <span class="text-xl font-extrabold text-slate-900">{{ number_format($metrics['total_gps']) }}</span>
            <span class="text-[10px] text-slate-400 block mt-0.5">In selected scope</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-emerald-200/80 shadow-2xs">
            <span class="text-emerald-600 font-semibold block">Assigned GPs</span>
            <span class="text-xl font-extrabold text-emerald-700">{{ number_format($metrics['assigned_gps']) }}</span>
            <span class="text-[10px] text-slate-400 block mt-0.5">Active cluster members</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-amber-200/80 shadow-2xs">
            <span class="text-amber-600 font-semibold block">Unassigned GPs</span>
            <span class="text-xl font-extrabold text-amber-700">{{ number_format($metrics['unassigned_gps']) }}</span>
            <span class="text-[10px] text-slate-400 block mt-0.5">Available for clustering</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-blue-200/80 shadow-2xs">
            <span class="text-blue-600 font-semibold block">In 4-GP Clusters</span>
            <span class="text-xl font-extrabold text-blue-700">{{ number_format($metrics['gps_in_4gp']) }}</span>
            <span class="text-[10px] text-slate-400 block mt-0.5">4 participants each</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-indigo-200/80 shadow-2xs">
            <span class="text-indigo-600 font-semibold block">In 5-GP Clusters</span>
            <span class="text-xl font-extrabold text-indigo-700">{{ number_format($metrics['gps_in_5gp']) }}</span>
            <span class="text-[10px] text-slate-400 block mt-0.5">Configurable 16-pt split</span>
        </div>
    </div>

    <!-- Filters -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('gp-clusters.assignments') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 text-xs items-end">
            <div class="lg:col-span-2">
                <label class="block font-semibold text-slate-600 mb-1">Search GP / Code / Block</label>
                <input type="text" name="search" value="{{ $search }}" placeholder="Search GP name, code, or block..."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">District</label>
                <select name="district_id" x-model="districtId" @change="loadBlocks()"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    @if($districts->count() > 1)
                        <option value="">All Districts</option>
                    @endif
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}" {{ (string) $filterDistrictId === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">Block</label>
                <select name="block_id" x-model="blockId"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Blocks</option>
                    <template x-for="b in blocks" :key="b.id">
                        <option :value="String(b.id)" :selected="String(b.id) === String(blockId)" x-text="b.name"></option>
                    </template>
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">Assignment Status</label>
                <select name="assignment_status"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="" {{ !$assignmentStatus ? 'selected' : '' }}>All GPs</option>
                    <option value="unassigned" {{ $assignmentStatus === 'unassigned' ? 'selected' : '' }}>Unassigned Only</option>
                    <option value="assigned" {{ $assignmentStatus === 'assigned' ? 'selected' : '' }}>Assigned Only</option>
                </select>
            </div>

            <div class="flex items-center space-x-2">
                <button type="submit" class="w-full px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold transition cursor-pointer">
                    Apply
                </button>
                <a href="{{ route('gp-clusters.assignments') }}" class="px-3 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                    Reset
                </a>
            </div>
        </form>
    </div>

    <!-- GP Listing Table -->
    <div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between text-xs">
            <span class="font-bold text-slate-800">Showing {{ $gramPanchayats->firstItem() ?? 0 }}&ndash;{{ $gramPanchayats->lastItem() ?? 0 }} of {{ number_format($gramPanchayats->total()) }} Gram Panchayats</span>
            <span class="text-slate-400">One GP may belong to at most one active cluster</span>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100 text-xs">
                <thead class="bg-slate-50/80 text-slate-500 uppercase text-[11px]">
                    <tr>
                        <th class="px-5 py-3 text-left font-bold">Sl.</th>
                        <th class="px-5 py-3 text-left font-bold">Gram Panchayat</th>
                        <th class="px-5 py-3 text-left font-bold">GP Code</th>
                        <th class="px-5 py-3 text-left font-bold">Block</th>
                        <th class="px-5 py-3 text-left font-bold">District</th>
                        <th class="px-5 py-3 text-left font-bold">Status</th>
                        <th class="px-5 py-3 text-left font-bold">Assigned Cluster</th>
                        <th class="px-5 py-3 text-right font-bold">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($gramPanchayats as $idx => $gp)
                        @php $activeAssign = $gp->activeClusterAssignment; @endphp
                        <tr class="hover:bg-slate-50/60">
                            <td class="px-5 py-3.5 text-slate-500">{{ $gramPanchayats->firstItem() + $idx }}</td>
                            <td class="px-5 py-3.5 font-bold text-slate-900">{{ $gp->name }}</td>
                            <td class="px-5 py-3.5 font-mono text-[11px] text-slate-600">{{ $gp->display_code }}</td>
                            <td class="px-5 py-3.5 text-slate-700">{{ $gp->block?->name ?? '-' }}</td>
                            <td class="px-5 py-3.5 text-slate-600">{{ $gp->district?->name ?? '-' }}</td>
                            <td class="px-5 py-3.5">
                                @if($activeAssign && $activeAssign->cluster)
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        Assigned
                                    </span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                        Unassigned
                                    </span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5">
                                @if($activeAssign && $activeAssign->cluster)
                                    <a href="{{ route('gp-clusters.show', $activeAssign->cluster) }}" class="font-mono font-bold text-blue-700 hover:underline">
                                        {{ $activeAssign->cluster->cluster_code }}
                                    </a>
                                    <span class="text-slate-600">&mdash; {{ $activeAssign->cluster->cluster_name }}</span>
                                    <div class="text-[10px] text-slate-400">
                                        {{ $activeAssign->cluster->type_label }} &bull; {{ $activeAssign->participant_allocation }} participants
                                    </div>
                                @else
                                    <span class="text-slate-400">-</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                @if($activeAssign && $activeAssign->cluster)
                                    <a href="{{ route('gp-clusters.show', $activeAssign->cluster) }}"
                                        class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                                        View Cluster
                                    </a>
                                @elseif($canManageAny)
                                    @php
                                        $gpPayload = [
                                            'id' => $gp->id,
                                            'name' => $gp->name,
                                            'display_code' => $gp->display_code,
                                            'district_id' => $gp->district_id,
                                            'district_name' => $gp->district?->name,
                                            'block_name' => $gp->block?->name,
                                        ];
                                    @endphp
                                    <button type="button"
                                        @click="openAssignModal({{ \Illuminate\Support\Js::from($gpPayload) }})"
                                        class="px-3 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 font-semibold border border-blue-200 transition cursor-pointer">
                                        Assign to Cluster
                                    </button>
                                @else
                                    <span class="text-slate-400">View only</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-5 py-10 text-center text-slate-400">
                                No Gram Panchayats matched your selected filters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($gramPanchayats->hasPages())
            <div class="px-6 py-4 border-t border-slate-100">
                {{ $gramPanchayats->links() }}
            </div>
        @endif
    </div>

    <!-- Assign / Replace GP Modal -->
    @if($canManageAny)
    <div x-show="modalOpen" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
        <div @click.away="modalOpen = false"
             class="bg-white rounded-3xl border border-slate-200 max-w-lg w-full p-6 shadow-xl space-y-4 text-xs">
            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-base font-extrabold text-slate-900">Assign Gram Panchayat to Cluster</h3>
                    <p class="text-slate-500 mt-0.5" x-show="modalGp">
                        <span class="font-bold text-slate-800" x-text="modalGp?.name"></span>
                        (<span class="font-mono" x-text="modalGp?.display_code"></span>)
                        &mdash; Block: <span x-text="modalGp?.block_name"></span>,
                        District: <span x-text="modalGp?.district_name"></span>
                    </p>
                </div>
                <button type="button" @click="modalOpen = false" class="text-slate-400 hover:text-slate-700 text-lg leading-none cursor-pointer">&times;</button>
            </div>

            <template x-if="districtClustersForModal().length === 0">
                <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 space-y-2">
                    <div class="font-bold">No active clusters found in this district yet.</div>
                    <p>Create a new cluster first to assign this Gram Panchayat.</p>
                    <a href="{{ route('gp-clusters.create') }}" class="inline-block px-3 py-1.5 rounded-lg bg-blue-600 text-white font-semibold">
                        + Create Cluster
                    </a>
                </div>
            </template>

            <form action="{{ route('gp-clusters.assignments.store') }}" method="POST" class="space-y-4" x-show="districtClustersForModal().length > 0">
                @csrf
                <input type="hidden" name="gram_panchayat_id" :value="modalGp?.id">

                <div>
                    <label class="block font-semibold text-slate-700 mb-1.5">Assignment Action</label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border cursor-pointer"
                               :class="actionMode === 'fill_slot' ? 'border-blue-500 bg-blue-50 text-blue-800' : 'border-slate-200'">
                            <input type="radio" name="action_mode" value="fill_slot" x-model="actionMode"
                                   @change="selectedClusterId = (filteredClustersForMode()[0]?.id ? String(filteredClustersForMode()[0].id) : ''); replaceGpId = '';">
                            <span class="font-semibold">Fill Open Slot</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border cursor-pointer"
                               :class="actionMode === 'replace' ? 'border-indigo-500 bg-indigo-50 text-indigo-800' : 'border-slate-200'">
                            <input type="radio" name="action_mode" value="replace" x-model="actionMode"
                                   @change="selectedClusterId = (filteredClustersForMode()[0]?.id ? String(filteredClustersForMode()[0].id) : ''); replaceGpId = '';">
                            <span class="font-semibold">Replace Existing GP</span>
                        </label>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Target Cluster (Same District) <span class="text-rose-500">*</span></label>
                    <select name="gp_cluster_id" x-model="selectedClusterId" @change="replaceGpId = ''" required
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">-- Select cluster --</option>
                        <template x-for="c in filteredClustersForMode()" :key="c.id">
                            <option :value="String(c.id)"
                                x-text="c.cluster_code + ' - ' + c.cluster_name + ' (' + c.active_count + '/' + c.required_gp_count + ' GPs)'"></option>
                        </template>
                    </select>
                    <p class="text-[11px] text-amber-700 mt-1" x-show="actionMode === 'fill_slot' && filteredClustersForMode().length === 0">
                        All existing active clusters in this district are already full. Switch to "Replace Existing GP" or create a new cluster.
                    </p>
                </div>

                <div x-show="actionMode === 'replace'">
                    <label class="block font-semibold text-slate-700 mb-1">GP to Replace <span class="text-rose-500">*</span></label>
                    <select name="replace_gp_id" x-model="replaceGpId" :required="actionMode === 'replace'"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">-- Select GP currently inside cluster --</option>
                        <template x-for="m in currentClusterMembers()" :key="m.gp_id">
                            <option :value="String(m.gp_id)" x-text="m.gp_name + ' (' + m.participants + ' participants)'"></option>
                        </template>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Audit Note / Reason</label>
                    <input type="text" name="reason" placeholder="Optional reason for assignment/replacement..."
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                </div>

                <div class="flex items-center justify-end gap-2 pt-2">
                    <button type="button" @click="modalOpen = false"
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold cursor-pointer">
                        Cancel
                    </button>
                    <button type="submit" :disabled="!selectedClusterId || (actionMode === 'replace' && !replaceGpId)"
                        class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 disabled:bg-slate-300 disabled:cursor-not-allowed text-white font-semibold cursor-pointer">
                        Confirm Assignment
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

</div>
@endsection
