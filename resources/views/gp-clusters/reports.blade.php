@extends('layouts.app', ['title' => 'GP Cluster Reports & Exports', 'headerTitle' => 'GP Cluster Reports'])

@section('content')
<div class="space-y-6">

    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">
                ANALYTICS &amp; MIS EXPORTS
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">GP Cluster Reports &amp; Exports</h1>
            <p class="text-xs text-slate-500 mt-1">
                Generate statewide, district-wise, block-wise, cluster-type, GP coverage, and formation progress reports with Excel, CSV, and print exports.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0 text-xs print:hidden">
            <a href="{{ route('gp-clusters.reports.export.excel', request()->query()) }}"
                class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-semibold shadow-2xs transition">
                Export Excel (.xlsx)
            </a>
            <a href="{{ route('gp-clusters.reports.export.csv', request()->query()) }}"
                class="px-4 py-2 rounded-xl bg-blue-50 hover:bg-blue-100 text-blue-700 font-semibold border border-blue-200 transition">
                Export CSV
            </a>
            <button type="button" onclick="window.print()"
                class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold transition cursor-pointer">
                Print Report
            </button>
        </div>
    </div>

    <div class="print:hidden">
        @include('gp-clusters._nav')
    </div>

    <!-- 7 Report Type Tabs -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-3 shadow-2xs flex flex-wrap gap-2 text-xs print:hidden">
        @foreach($reportTypes as $key => $label)
            <a href="{{ route('gp-clusters.reports', array_merge(request()->except('page'), ['type' => $key])) }}"
                class="px-3.5 py-2 rounded-xl font-semibold transition {{ $reportType === $key ? 'bg-slate-900 text-white shadow-2xs' : 'bg-slate-50 text-slate-600 hover:bg-slate-100 hover:text-slate-900 border border-slate-200/60' }}">
                {{ $label }}
            </a>
        @endforeach
    </div>

    <!-- Dynamic Scope Filters -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-2xs print:hidden"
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
        <form method="GET" action="{{ route('gp-clusters.reports') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 text-xs items-end">
            <input type="hidden" name="type" value="{{ $reportType }}">

            <div>
                <label class="block font-semibold text-slate-600 mb-1">District</label>
                <select name="district_id" x-model="districtId" @change="loadBlocks()"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Authorized Districts</option>
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}" {{ request('district_id') == $d->id ? 'selected' : '' }}>{{ $d->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-600 mb-1">Block (Where Applicable)</label>
                <select name="block_id" x-model="blockId"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    <option value="">All Blocks</option>
                    <template x-for="b in blocks" :key="b.id">
                        <option :value="String(b.id)" :selected="String(b.id) === String(blockId)" x-text="b.name"></option>
                    </template>
                </select>
            </div>

            <div>
                @if($reportType === 'gp_assignment_status')
                    <label class="block font-semibold text-slate-600 mb-1">GP Assignment Status</label>
                    <select name="assignment_status"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">All GPs</option>
                        <option value="assigned" {{ request('assignment_status') === 'assigned' ? 'selected' : '' }}>Assigned Only</option>
                        <option value="unassigned" {{ request('assignment_status') === 'unassigned' ? 'selected' : '' }}>Unassigned Only</option>
                    </select>
                @else
                    <label class="block font-semibold text-slate-600 mb-1">Cluster Status</label>
                    <select name="status"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                        <option value="">All Statuses</option>
                        <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                    </select>
                @endif
            </div>

            <div class="lg:col-span-2 flex items-center space-x-2">
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold transition cursor-pointer">
                    Generate Report
                </button>
                <a href="{{ route('gp-clusters.reports', ['type' => $reportType]) }}"
                    class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                    Reset Filters
                </a>
            </div>
        </form>
    </div>

    <!-- Report Summary Strip -->
    @if(!empty($report['meta']))
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 text-xs">
            @foreach($report['meta'] as $metaKey => $metaValue)
                <div class="bg-white rounded-2xl p-3.5 border border-slate-200/80 shadow-2xs">
                    <span class="text-slate-400 font-semibold block text-[11px]">{{ \Illuminate\Support\Str::headline($metaKey) }}</span>
                    <span class="text-lg font-extrabold text-slate-900 mt-0.5 block">
                        {{ is_numeric($metaValue) ? number_format($metaValue, str_contains($metaKey, 'pct') ? 2 : 0) . (str_contains($metaKey, 'pct') ? '%' : '') : $metaValue }}
                    </span>
                </div>
            @endforeach
        </div>
    @endif

    <!-- Report Data Table -->
    <div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-base font-extrabold text-slate-900">{{ $report['title'] }}</h2>
                <p class="text-[11px] text-slate-500">Generated at {{ now()->format('d M Y, h:i A') }}</p>
            </div>
            <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-700 text-xs font-bold self-start sm:self-auto">
                {{ number_format($report['rows']->count()) }} Rows
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100 text-xs">
                <thead class="bg-slate-50/90 text-slate-600 uppercase text-[11px]">
                    <tr>
                        @foreach($report['headers'] as $header)
                            <th class="px-4 py-3 text-left font-bold whitespace-nowrap">{{ $header }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($report['rows'] as $row)
                        <tr class="hover:bg-slate-50/60">
                            @foreach($row as $cell)
                                <td class="px-4 py-3 text-slate-700 align-top {{ $loop->first ? 'font-semibold text-slate-900' : '' }}">
                                    {{ $cell }}
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($report['headers']) }}" class="px-6 py-10 text-center text-slate-400">
                                No records found matching the selected report parameters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

</div>
@endsection
