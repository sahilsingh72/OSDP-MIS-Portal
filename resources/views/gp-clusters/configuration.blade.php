@extends('layouts.app', ['title' => 'GP Cluster Configuration', 'headerTitle' => 'District Cluster Targets'])

@section('content')
<div class="space-y-6">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">
                {{ !empty($isDistrictScoped) ? 'DISTRICT TARGET CONFIGURATION' : 'EXCEL TARGET CONFIGURATION' }}
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">
                @if(!empty($isDistrictScoped) && $scopedDistrictNames->isNotEmpty())
                    GP Cluster Configuration &mdash; {{ $scopedDistrictNames->implode(', ') }}
                @else
                    District-wise GP Cluster Configuration
                @endif
            </h1>
            <p class="text-xs text-slate-500 mt-1 max-w-3xl">
                @if(!empty($isDistrictScoped))
                    Configure required 4-GP and 5-GP cluster targets for your assigned district (seeded from <code>OSDP_District_wise_Training_Batches.xlsx</code>). Targets are validated against official Gram Panchayat master counts.
                @else
                    Configure required 4-GP and 5-GP cluster targets per district (seeded from <code>OSDP_District_wise_Training_Batches.xlsx</code>). Targets are approximate and validated against actual official Gram Panchayat counts.
                @endif
            </p>
        </div>

        @can('importExcelTargets', \App\Models\GpCluster::class)
        <!-- Import / Sync Excel Form (Statewide Administrators Only) -->
        <form action="{{ route('gp-clusters.config.import') }}" method="POST" enctype="multipart/form-data"
              class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 shrink-0 text-xs">
            @csrf
            <input type="file" name="excel_file" accept=".xlsx,.xls"
                class="text-[11px] file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:font-semibold file:bg-slate-100 file:text-slate-700 hover:file:bg-slate-200 border border-slate-200 rounded-xl p-1 bg-slate-50">
            <button type="submit"
                onclick="return confirm('Import/sync district targets from Excel? Custom modifications will be overwritten by workbook values.')"
                class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold transition cursor-pointer whitespace-nowrap">
                Import / Sync Excel
            </button>
        </form>
        @endcan
    </div>

    @include('gp-clusters._nav')

    <!-- Benchmark Summary -->
    <div class="grid grid-cols-2 sm:grid-cols-3 {{ !empty($isDistrictScoped) ? 'lg:grid-cols-5' : 'lg:grid-cols-6' }} gap-4 text-xs">
        @if(empty($isDistrictScoped))
        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Directorate Level</span>
            <span class="text-xl font-extrabold text-slate-900">{{ number_format($totals['directorate_batches']) }}</span>
            <span class="text-[10px] text-slate-400 block">Statewide batches</span>
        </div>
        @endif
        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">District + Block</span>
            <span class="text-xl font-extrabold text-slate-900">{{ number_format($totals['district_batches'] + $totals['block_batches']) }}</span>
            <span class="text-[10px] text-slate-400 block">{{ $totals['district_batches'] }} Dist + {{ $totals['block_batches'] }} Block</span>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-indigo-200/80 shadow-2xs">
            <span class="text-indigo-600 font-semibold block">Target 4-GP Clusters</span>
            <span class="text-xl font-extrabold text-indigo-700">{{ number_format($totals['target_4gp']) }}</span>
            <span class="text-[10px] text-slate-400 block">16 participants each</span>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-purple-200/80 shadow-2xs">
            <span class="text-purple-600 font-semibold block">Target 5-GP Clusters</span>
            <span class="text-xl font-extrabold text-purple-700">{{ number_format($totals['target_5gp']) }}</span>
            <span class="text-[10px] text-slate-400 block">16 participants each</span>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-blue-200/80 bg-blue-50/20 shadow-2xs">
            <span class="text-blue-600 font-semibold block">Total GP Clusters Target</span>
            <span class="text-xl font-extrabold text-blue-700">{{ number_format($totals['target_total']) }}</span>
            <span class="text-[10px] text-slate-400 block">Est. GPs: {{ number_format($totals['estimated_gps']) }}</span>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-emerald-200/80 bg-emerald-50/20 shadow-2xs">
            <span class="text-emerald-700 font-semibold block">Actual DB Active GPs</span>
            <span class="text-xl font-extrabold text-emerald-700">{{ number_format($totals['actual_gps']) }}</span>
            <span class="text-[10px] text-slate-500 block">Grand Batches: {{ number_format($totals['directorate_batches'] + $totals['district_batches'] + $totals['block_batches'] + $totals['target_total']) }}</span>
        </div>
    </div>

    <!-- District-wise Configuration Table -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">District-wise 4-GP &amp; 5-GP Target Matrix</h2>
            <p class="text-xs text-slate-500">Adjust cluster targets where official GP master counts require rebalancing. All edits are audit-logged.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase font-semibold">
                    <tr>
                        <th class="px-4 py-3">District</th>
                        <th class="px-4 py-3 text-center">Official DB GPs</th>
                        <th class="px-4 py-3 text-center">Created (4G / 5G)</th>
                        <th class="px-4 py-3 text-center">Required 4-GP</th>
                        <th class="px-4 py-3 text-center">Required 5-GP</th>
                        <th class="px-4 py-3 text-center">Total Target</th>
                        <th class="px-4 py-3 text-center">Est. GPs Needed vs DB</th>
                        <th class="px-4 py-3">Notes / Justification</th>
                        <th class="px-4 py-3 text-right">Save</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 text-slate-700">
                    @forelse($rows as $row)
                    @php
                        $t = $row['target'];
                        $diff = $row['gp_difference'];
                    @endphp
                    <tr class="hover:bg-slate-50/60 transition">
                        <form method="POST" action="{{ route('gp-clusters.config.update', $t) }}">
                            @csrf
                            @method('PUT')
                            <td class="px-4 py-3">
                                <div class="font-bold text-slate-900">{{ $row['district']?->name }}</div>
                                @if($t->excel_district_name && strcasecmp($t->excel_district_name, $row['district']?->name ?? '') !== 0)
                                    <div class="text-[10px] text-slate-400">Excel: {{ $t->excel_district_name }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="font-bold text-slate-800">{{ $row['actual_gps'] }}</span>
                                <span class="text-[10px] text-slate-400 block">{{ $row['assigned_gps'] }} assigned</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="font-bold text-emerald-700">{{ $row['created_total'] }}</span>
                                <span class="text-[10px] text-slate-400 block">{{ $row['created_4gp'] }} / {{ $row['created_5gp'] }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <input type="number" name="target_4gp_clusters" min="0" value="{{ $t->target_4gp_clusters }}" required
                                    class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-center font-bold text-slate-900 focus:border-blue-500 focus:outline-none">
                            </td>
                            <td class="px-4 py-3 text-center">
                                <input type="number" name="target_5gp_clusters" min="0" value="{{ $t->target_5gp_clusters }}" required
                                    class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-center font-bold text-slate-900 focus:border-blue-500 focus:outline-none">
                            </td>
                            <td class="px-4 py-3 text-center font-extrabold text-blue-700">
                                {{ $t->total_target_clusters }}
                            </td>
                            <td class="px-4 py-3 text-center whitespace-nowrap">
                                <div class="font-semibold text-slate-800">{{ $row['estimated_required_gps'] }} GPs</div>
                                @if($diff === 0)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Exact Match</span>
                                @elseif($diff > 0)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">+{{ $diff }} DB Buffer</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">{{ abs($diff) }} Short vs DB</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <input type="text" name="notes" value="{{ $t->notes }}" placeholder="Reason / note"
                                    class="w-full min-w-[160px] rounded-lg border border-slate-200 px-2.5 py-1 text-xs focus:border-blue-500 focus:outline-none">
                            </td>
                            <td class="px-4 py-3 text-right">
                                <button type="submit"
                                    class="px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-semibold transition cursor-pointer">
                                    Update
                                </button>
                            </td>
                        </form>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="9" class="px-6 py-8 text-center text-slate-400">
                            No district cluster target configuration is assigned to your account.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Configuration Modification Audit Trail -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">Target Configuration Audit Trail</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase font-semibold">
                    <tr>
                        <th class="px-5 py-3">Timestamp</th>
                        <th class="px-5 py-3">User</th>
                        <th class="px-5 py-3">Action</th>
                        <th class="px-5 py-3">Previous Values</th>
                        <th class="px-5 py-3">Updated Values</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 text-slate-700">
                    @forelse($auditLogs as $log)
                    <tr>
                        <td class="px-5 py-3 whitespace-nowrap text-slate-500">{{ $log->created_at?->format('d M Y H:i') }}</td>
                        <td class="px-5 py-3 font-semibold text-slate-800">{{ $log->user?->name ?? 'System' }}</td>
                        <td class="px-5 py-3">
                            <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[10px]">{{ $log->event }}</span>
                        </td>
                        <td class="px-5 py-3 text-[11px] font-mono text-slate-500">{{ $log->old_values ? json_encode($log->old_values) : '—' }}</td>
                        <td class="px-5 py-3 text-[11px] font-mono text-slate-700">{{ $log->new_values ? json_encode($log->new_values) : '—' }}</td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="5" class="px-5 py-8 text-center text-slate-400">No configuration modifications recorded yet.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

</div>
@endsection
