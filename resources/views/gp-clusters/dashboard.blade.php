@extends('layouts.app', ['title' => 'GP Cluster Dashboard', 'headerTitle' => 'GP Cluster Management'])

@section('content')
<div class="space-y-6">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div class="space-y-1">
            <div class="flex items-center space-x-2">
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">
                    OSDP 2.0 GP CLUSTERING
                </span>
                <span class="text-xs text-slate-400">4-GP &amp; 5-GP Batch Formation (16 Participants / Cluster)</span>
            </div>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight">GP Cluster Management Dashboard</h1>
            <p class="text-xs text-slate-500 max-w-2xl">
                Monitor district-wise 4-GP and 5-GP cluster formation targets, official Gram Panchayat assignment progress, and cluster readiness across Odisha.
            </p>
        </div>

        @can('create', \App\Models\GpCluster::class)
        <div class="flex items-center space-x-2 shrink-0">
            <a href="{{ route('gp-clusters.auto-generate') }}"
                class="px-4 py-2.5 rounded-2xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-semibold text-xs border border-indigo-200 transition">
                Auto Generate
            </a>
            <a href="{{ route('gp-clusters.create') }}"
                class="px-5 py-2.5 rounded-2xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-700 hover:to-indigo-700 text-white font-semibold text-xs shadow-md shadow-blue-500/20 transition">
                + Create Cluster
            </a>
        </div>
        @endcan
    </div>

    @include('gp-clusters._nav')

    <!-- Dashboard Filter Bar -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-2xs"
         x-data="{
            districtId: '{{ $filterDistrictId ?? '' }}',
            blockId: '{{ $filterBlockId ?? '' }}',
            blocks: {{ \Illuminate\Support\Js::from($blocks->map(fn($b) => ['id' => $b->id, 'name' => $b->name])->values()) }},
            async loadBlocks() {
                this.blockId = '';
                if (!this.districtId) { this.blocks = []; return; }
                const res = await fetch('/api/districts/' + this.districtId + '/blocks');
                this.blocks = await res.json();
            }
         }">
        <form method="GET" action="{{ route('gp-clusters.dashboard') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 text-xs items-end">
            <div>
                <label class="block font-semibold text-slate-600 mb-1">District</label>
                <select name="district_id" x-model="districtId" @change="loadBlocks()"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Authorized Districts</option>
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}" {{ $filterDistrictId == $d->id ? 'selected' : '' }}>{{ $d->name }}</option>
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
                <label class="block font-semibold text-slate-600 mb-1">Cluster Type</label>
                <select name="cluster_type" class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Types (4-GP &amp; 5-GP)</option>
                    <option value="4_gp" {{ $filterType === '4_gp' ? 'selected' : '' }}>4-GP Cluster</option>
                    <option value="5_gp" {{ $filterType === '5_gp' ? 'selected' : '' }}>5-GP Cluster</option>
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">Cluster Status</label>
                <select name="status" class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">Active (Default)</option>
                    <option value="active" {{ $filterStatus === 'active' ? 'selected' : '' }}>Active Only</option>
                    <option value="inactive" {{ $filterStatus === 'inactive' ? 'selected' : '' }}>Inactive Only</option>
                </select>
            </div>

            <div class="flex items-center space-x-2">
                <button type="submit" class="flex-1 py-2.5 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold transition cursor-pointer">
                    Apply Filters
                </button>
                @if(request()->hasAny(['district_id', 'block_id', 'cluster_type', 'status']))
                    <a href="{{ route('gp-clusters.dashboard') }}" class="px-3 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 font-semibold transition">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- 10 KPI Summary Cards -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider">Total Districts</span>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($kpis['total_districts']) }}</div>
            <span class="text-[11px] text-slate-500">Active administrative districts</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider">Total Blocks</span>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($kpis['total_blocks']) }}</div>
            <span class="text-[11px] text-slate-500">From master block registry</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider">Total Gram Panchayats</span>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($kpis['total_gps']) }}</div>
            <span class="text-[11px] text-slate-500">Official active GPs in scope</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-blue-200/80 bg-blue-50/20 shadow-2xs">
            <span class="text-[11px] font-bold text-blue-600 uppercase tracking-wider">Required GP Clusters</span>
            <div class="text-2xl font-extrabold text-blue-700 mt-1">{{ number_format($kpis['total_required_clusters']) }}</div>
            <span class="text-[11px] text-slate-500">{{ number_format($kpis['target_4gp']) }} 4-GP + {{ number_format($kpis['target_5gp']) }} 5-GP</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-emerald-200/80 bg-emerald-50/20 shadow-2xs">
            <span class="text-[11px] font-bold text-emerald-700 uppercase tracking-wider">Created Clusters</span>
            <div class="text-2xl font-extrabold text-emerald-700 mt-1">{{ number_format($kpis['created_clusters']) }}</div>
            <span class="text-[11px] text-emerald-600 font-semibold">{{ $kpis['overall_progress_pct'] }}% of target</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-amber-200/80 bg-amber-50/20 shadow-2xs">
            <span class="text-[11px] font-bold text-amber-700 uppercase tracking-wider">Pending Clusters</span>
            <div class="text-2xl font-extrabold text-amber-700 mt-1">{{ number_format($kpis['pending_clusters']) }}</div>
            <span class="text-[11px] text-slate-500">Remaining to form</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-emerald-600 uppercase tracking-wider">Assigned GPs</span>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($kpis['assigned_gps']) }}</div>
            <span class="text-[11px] text-slate-500">Locked to active clusters</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-rose-600 uppercase tracking-wider">Unassigned GPs</span>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($kpis['unassigned_gps']) }}</div>
            <span class="text-[11px] text-slate-500">Available for cluster assignment</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-indigo-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-indigo-600 uppercase tracking-wider">4-GP Clusters</span>
            <div class="text-2xl font-extrabold text-indigo-700 mt-1">{{ number_format($kpis['clusters_4gp']) }}</div>
            <span class="text-[11px] text-slate-500">4 GPs &times; 4 = 16 participants</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-purple-200/80 shadow-2xs">
            <span class="text-[11px] font-bold text-purple-600 uppercase tracking-wider">5-GP Clusters</span>
            <div class="text-2xl font-extrabold text-purple-700 mt-1">{{ number_format($kpis['clusters_5gp']) }}</div>
            <span class="text-[11px] text-slate-500">5 GPs totaling 16 participants</span>
        </div>
    </div>

    <!-- Analytics Charts -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm">
            <div class="flex items-center justify-between mb-3">
                <div>
                    <h2 class="text-sm font-bold text-slate-900">District-wise Cluster Formation Progress</h2>
                    <p class="text-xs text-slate-500">Created vs Pending GP Clusters against configured district targets</p>
                </div>
            </div>
            <div class="h-72 relative">
                <canvas id="districtClusterChart"></canvas>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex flex-col justify-between">
            <div>
                <h2 class="text-sm font-bold text-slate-900">GP Assignment &amp; Cluster Split</h2>
                <p class="text-xs text-slate-500">Official GPs assigned vs unassigned</p>
            </div>
            <div class="h-56 relative my-2">
                <canvas id="gpCoverageChart"></canvas>
            </div>
            <div class="grid grid-cols-2 gap-2 text-center text-xs pt-2 border-t border-slate-100">
                <div class="p-2 rounded-xl bg-emerald-50 border border-emerald-100">
                    <span class="text-slate-500 block text-[10px]">Assigned GPs</span>
                    <strong class="text-emerald-700">{{ number_format($kpis['assigned_gps']) }}</strong>
                </div>
                <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                    <span class="text-slate-500 block text-[10px]">Unassigned GPs</span>
                    <strong class="text-slate-700">{{ number_format($kpis['unassigned_gps']) }}</strong>
                </div>
            </div>
        </div>
    </div>

    <!-- District-wise Progress Summary Table -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-slate-900">District-wise Cluster Progress Summary</h2>
                <p class="text-xs text-slate-500">Live progress computed from configured targets and official Gram Panchayat records</p>
            </div>
            <a href="{{ route('gp-clusters.reports', ['type' => 'district_wise']) }}" class="text-xs font-semibold text-blue-600 hover:underline">
                View Detailed Reports &rarr;
            </a>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase font-semibold">
                    <tr>
                        <th class="px-5 py-3">District</th>
                        <th class="px-5 py-3 text-center">Official GPs</th>
                        <th class="px-5 py-3 text-center">Target Clusters (4G + 5G)</th>
                        <th class="px-5 py-3 text-center">Created</th>
                        <th class="px-5 py-3 text-center">Pending</th>
                        <th class="px-5 py-3 text-center">Assigned / Unassigned GPs</th>
                        <th class="px-5 py-3">Progress</th>
                        <th class="px-5 py-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 text-slate-700">
                    @foreach($districtStats as $row)
                    <tr class="hover:bg-slate-50/80 transition">
                        <td class="px-5 py-3 font-bold text-slate-900">
                            {{ $row['district_name'] }}
                            @if($row['excel_district_name'] && strcasecmp($row['excel_district_name'], $row['district_name']) !== 0)
                                <span class="text-[10px] font-normal text-slate-400 block">({{ $row['excel_district_name'] }})</span>
                            @endif
                        </td>
                        <td class="px-5 py-3 text-center font-semibold">{{ number_format($row['total_gps']) }}</td>
                        <td class="px-5 py-3 text-center">
                            <span class="font-bold text-slate-900">{{ number_format($row['target_total']) }}</span>
                            <span class="text-[10px] text-slate-400 block">{{ $row['target_4gp'] }} &times; 4GP + {{ $row['target_5gp'] }} &times; 5GP</span>
                        </td>
                        <td class="px-5 py-3 text-center font-bold text-emerald-600">{{ number_format($row['created_total']) }}</td>
                        <td class="px-5 py-3 text-center font-bold text-amber-600">{{ number_format($row['pending_total']) }}</td>
                        <td class="px-5 py-3 text-center">
                            <span class="text-emerald-700 font-semibold">{{ $row['assigned_gps'] }}</span> /
                            <span class="text-slate-500">{{ $row['unassigned_gps'] }}</span>
                        </td>
                        <td class="px-5 py-3 min-w-[140px]">
                            <div class="flex items-center space-x-2">
                                <div class="flex-1 bg-slate-100 rounded-full h-2 overflow-hidden">
                                    <div class="bg-blue-600 h-2 rounded-full" style="width: {{ min(100, $row['progress_pct']) }}%"></div>
                                </div>
                                <span class="font-bold text-[11px] text-slate-800 w-12 text-right">{{ number_format($row['progress_pct'], 2) }}%</span>
                            </div>
                        </td>
                        <td class="px-5 py-3 text-right whitespace-nowrap">
                            <a href="{{ route('gp-clusters.index', ['district_id' => $row['district_id']]) }}" class="text-blue-600 hover:text-blue-800 font-semibold">
                                View Clusters
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const chartData = @json($chartData);

    const ctxDist = document.getElementById('districtClusterChart');
    if (ctxDist && window.Chart) {
        new window.Chart(ctxDist, {
            type: 'bar',
            data: {
                labels: chartData.labels,
                datasets: [
                    {
                        label: 'Created Clusters',
                        data: chartData.created,
                        backgroundColor: '#10b981',
                        borderRadius: 4,
                    },
                    {
                        label: 'Pending Clusters',
                        data: chartData.pending,
                        backgroundColor: '#e2e8f0',
                        borderRadius: 4,
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: { stacked: true, ticks: { font: { size: 10 }, maxRotation: 45, minRotation: 45 } },
                    y: { stacked: true, beginAtZero: true }
                },
                plugins: {
                    legend: { position: 'top', labels: { boxWidth: 12, font: { size: 11 } } }
                }
            }
        });
    }

    const ctxCov = document.getElementById('gpCoverageChart');
    if (ctxCov && window.Chart) {
        new window.Chart(ctxCov, {
            type: 'doughnut',
            data: {
                labels: ['Assigned GPs', 'Unassigned GPs'],
                datasets: [{
                    data: [chartData.assigned_gps, chartData.unassigned_gps],
                    backgroundColor: ['#10b981', '#cbd5e1'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '68%',
                plugins: {
                    legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } }
                }
            }
        });
    }
});
</script>
@endpush
@endsection
