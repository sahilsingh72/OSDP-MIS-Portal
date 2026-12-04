@extends('layouts.app', ['title' => 'GP Cluster List', 'headerTitle' => 'GP Clusters Directory'])

@section('content')
<div class="space-y-6">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                CLUSTER REGISTER
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">GP Clusters List</h1>
            <p class="text-xs text-slate-500 mt-1">Search, filter, inspect, activate/deactivate, or manage Gram Panchayat assignments across all clusters.</p>
        </div>

        <div class="flex items-center space-x-2 shrink-0 text-xs">
            <a href="{{ route('gp-clusters.reports.export.excel', array_merge(['type' => 'clusters_4gp'], request()->query())) }}"
                class="px-3.5 py-2 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-semibold border border-emerald-200 transition">
                Export Excel
            </a>
            @can('create', \App\Models\GpCluster::class)
            <a href="{{ route('gp-clusters.create') }}"
                class="px-4 py-2.5 rounded-2xl bg-blue-600 hover:bg-blue-700 text-white font-semibold shadow-md shadow-blue-600/20 transition">
                + Create Cluster
            </a>
            @endcan
        </div>
    </div>

    @include('gp-clusters._nav')

    <!-- Search & Filters -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-2xs"
         x-data="{
            districtId: '{{ request('district_id', '') }}',
            blockId: '{{ request('block_id', '') }}',
            blocks: {{ \Illuminate\Support\Js::from($blocks->map(fn($b) => ['id' => $b->id, 'name' => $b->name])->values()) }},
            async loadBlocks() {
                this.blockId = '';
                if (!this.districtId) { this.blocks = []; return; }
                const res = await fetch('/api/districts/' + this.districtId + '/blocks');
                this.blocks = await res.json();
            }
         }">
        <form method="GET" action="{{ route('gp-clusters.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 text-xs items-end">
            <div class="lg:col-span-2">
                <label class="block font-semibold text-slate-600 mb-1">Search Code / Name / GP</label>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="Search cluster code, name, or GP..."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">District</label>
                <select name="district_id" x-model="districtId" @change="loadBlocks()"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Districts</option>
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}" {{ request('district_id') == $d->id ? 'selected' : '' }}>{{ $d->name }}</option>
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
                <label class="block font-semibold text-slate-600 mb-1">Type &amp; Status</label>
                <div class="grid grid-cols-2 gap-1.5">
                    <select name="cluster_type" class="rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">All Types</option>
                        <option value="4_gp" {{ request('cluster_type') === '4_gp' ? 'selected' : '' }}>4-GP</option>
                        <option value="5_gp" {{ request('cluster_type') === '5_gp' ? 'selected' : '' }}>5-GP</option>
                    </select>
                    <select name="status" class="rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">All</option>
                        <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                    </select>
                </div>
            </div>

            <div class="flex items-center space-x-2">
                <button type="submit" class="flex-1 py-2.5 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold transition cursor-pointer">
                    Filter
                </button>
                @if(request()->hasAny(['search', 'district_id', 'block_id', 'cluster_type', 'status']))
                    <a href="{{ route('gp-clusters.index') }}" class="px-3 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 font-semibold transition">
                        Clear
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Clusters Table -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase font-semibold">
                    <tr>
                        <th class="px-4 py-3 text-center">Sl. No</th>
                        <th class="px-4 py-3">Cluster Code</th>
                        <th class="px-4 py-3">Cluster Name</th>
                        <th class="px-4 py-3">District</th>
                        <th class="px-4 py-3 text-center">No. of GPs</th>
                        <th class="px-4 py-3 text-center">Type</th>
                        <th class="px-4 py-3 text-center">Participants</th>
                        <th class="px-4 py-3">Assigned GP Names</th>
                        <th class="px-4 py-3 text-center">Status</th>
                        <th class="px-4 py-3">Created Date</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 text-slate-700">
                    @forelse($clusters as $idx => $cluster)
                    <tr class="hover:bg-slate-50/70 transition">
                        <td class="px-4 py-3 text-center text-slate-400 font-medium">{{ $clusters->firstItem() + $idx }}</td>
                        <td class="px-4 py-3 font-mono font-bold text-blue-600 whitespace-nowrap">
                            <a href="{{ route('gp-clusters.show', $cluster) }}" class="hover:underline">{{ $cluster->cluster_code }}</a>
                        </td>
                        <td class="px-4 py-3 font-bold text-slate-900">{{ $cluster->cluster_name }}</td>
                        <td class="px-4 py-3">
                            <div class="font-semibold text-slate-800">{{ $cluster->district?->name }}</div>
                            <div class="text-[10px] text-slate-400">{{ $cluster->primaryBlock?->name ?? 'Mixed Blocks' }}</div>
                        </td>
                        <td class="px-4 py-3 text-center font-bold">
                            <span class="{{ $cluster->active_members_count < $cluster->required_gp_count ? 'text-amber-600' : 'text-slate-900' }}">
                                {{ $cluster->active_members_count }}
                            </span> / {{ $cluster->required_gp_count }}
                        </td>
                        <td class="px-4 py-3 text-center whitespace-nowrap">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $cluster->cluster_type === '5_gp' ? 'bg-purple-50 text-purple-700 border border-purple-200' : 'bg-indigo-50 text-indigo-700 border border-indigo-200' }}">
                                {{ $cluster->cluster_type === '5_gp' ? '5 GP' : '4 GP' }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-center font-bold text-slate-800">
                            {{ $cluster->expected_participants }}
                        </td>
                        <td class="px-4 py-3 max-w-xs">
                            <div class="flex flex-wrap gap-1">
                                @forelse($cluster->activeMembers as $member)
                                    <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-medium border border-slate-200">
                                        {{ $member->gramPanchayat?->name }} ({{ $member->participant_allocation }})
                                    </span>
                                @empty
                                    <span class="text-slate-400 italic text-[11px]">No active GPs</span>
                                @endforelse
                            </div>
                        </td>
                        <td class="px-4 py-3 text-center">
                            @if($cluster->status === 'active')
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 uppercase">Active</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600 border border-slate-200 uppercase">Inactive</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-slate-500">{{ $cluster->created_at?->format('d M Y') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <div class="inline-flex items-center space-x-1">
                                <a href="{{ route('gp-clusters.show', $cluster) }}"
                                    class="px-2.5 py-1 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 font-semibold transition">
                                    View
                                </a>

                                @can('update', $cluster)
                                    <a href="{{ route('gp-clusters.edit', $cluster) }}"
                                        class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                                        Edit
                                    </a>

                                    <a href="{{ route('gp-clusters.show', $cluster) }}#manage-gps"
                                        class="px-2 py-1 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-semibold transition">
                                        Manage GPs
                                    </a>

                                    <form method="POST" action="{{ route('gp-clusters.toggle-status', $cluster) }}" class="inline">
                                        @csrf
                                        <button type="submit"
                                            onclick="return confirm('{{ $cluster->status === 'active' ? 'Deactivate' : 'Activate' }} cluster {{ $cluster->cluster_code }}?')"
                                            class="px-2 py-1 rounded-lg {{ $cluster->status === 'active' ? 'bg-amber-50 hover:bg-amber-100 text-amber-700' : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700' }} font-semibold transition cursor-pointer">
                                            {{ $cluster->status === 'active' ? 'Deactivate' : 'Activate' }}
                                        </button>
                                    </form>
                                @endcan

                                @can('delete', $cluster)
                                    @if(!$cluster->hasDependentTrainingRecords())
                                    <form method="POST" action="{{ route('gp-clusters.destroy', $cluster) }}" class="inline"
                                          onsubmit="return confirm('Safely delete cluster {{ $cluster->cluster_code }}? Its GPs will become unassigned.')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="p-1 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer" title="Delete Cluster">
                                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        </button>
                                    </form>
                                    @endif
                                @endcan
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="11" class="px-6 py-12 text-center text-slate-400">
                            No GP clusters match the selected criteria.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($clusters->hasPages())
        <div class="px-5 py-3 border-t border-slate-200">{{ $clusters->links() }}</div>
        @endif
    </div>

</div>
@endsection
