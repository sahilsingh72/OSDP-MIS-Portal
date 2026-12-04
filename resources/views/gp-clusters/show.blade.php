@extends('layouts.app', ['title' => $gpCluster->cluster_code . ' - Cluster Details', 'headerTitle' => 'GP Cluster Details'])

@section('content')
<div class="space-y-6"
     x-data="{
        replaceModalOpen: false,
        oldGpId: '',
        oldGpName: '',
        gpSearch: '',
        openReplaceModal(gpId, gpName) {
            this.oldGpId = String(gpId);
            this.oldGpName = gpName;
            this.gpSearch = '';
            this.replaceModalOpen = true;
        }
     }">

    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $gpCluster->cluster_type === \App\Models\GpCluster::TYPE_4GP ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-indigo-50 text-indigo-700 border border-indigo-200' }}">
                    {{ $gpCluster->type_label }}
                </span>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $gpCluster->status === 'active' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-600 border border-slate-200' }}">
                    {{ ucfirst($gpCluster->status) }}
                </span>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-700">
                    Formation: {{ str_replace('_', ' ', ucfirst($gpCluster->generation_mode)) }}
                </span>
                @if($hasDependentBatches)
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                        Active Training Batch Linked
                    </span>
                @endif
            </div>

            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-2">
                {{ $gpCluster->cluster_code }} &mdash; {{ $gpCluster->cluster_name }}
            </h1>
            <p class="text-xs text-slate-500 mt-1">
                District: <span class="font-semibold text-slate-700">{{ $gpCluster->district?->name ?? '-' }}</span>
                &bull; Primary Block: <span class="font-semibold text-slate-700">{{ $gpCluster->primaryBlock?->name ?? 'Cross-Block' }}</span>
                &bull; Coordinator: <span class="font-semibold text-slate-700">{{ $gpCluster->coordinator?->name ?? 'Not Assigned' }}</span>
                &bull; Created {{ $gpCluster->created_at?->format('d M Y, h:i A') }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0 text-xs">
            <a href="{{ route('gp-clusters.index') }}"
                class="px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                &larr; Cluster List
            </a>

            @if($canManage)
                <a href="{{ route('gp-clusters.edit', $gpCluster) }}"
                    class="px-3.5 py-2 rounded-xl bg-blue-50 hover:bg-blue-100 text-blue-700 font-semibold border border-blue-200 transition">
                    Edit Details
                </a>

                <form action="{{ route('gp-clusters.toggle-status', $gpCluster) }}" method="POST" class="inline">
                    @csrf
                    <button type="submit"
                        class="px-3.5 py-2 rounded-xl {{ $gpCluster->status === 'active' ? 'bg-amber-50 hover:bg-amber-100 text-amber-700 border border-amber-200' : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200' }} font-semibold transition cursor-pointer">
                        {{ $gpCluster->status === 'active' ? 'Deactivate' : 'Activate' }}
                    </button>
                </form>

                @can('delete', $gpCluster)
                    @if($hasDependentBatches)
                        <button type="button" disabled title="Cannot delete while active GP-level training batches reference GPs in this cluster"
                            class="px-3.5 py-2 rounded-xl bg-slate-100 text-slate-400 font-semibold border border-slate-200 cursor-not-allowed">
                            Delete Blocked
                        </button>
                    @else
                        <form action="{{ route('gp-clusters.destroy', $gpCluster) }}" method="POST" class="inline"
                              onsubmit="return confirm('Delete cluster {{ $gpCluster->cluster_code }}? Assigned Gram Panchayats will return to the unassigned pool while historical logs remain preserved.');">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                class="px-3.5 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 font-semibold border border-rose-200 transition cursor-pointer">
                                Delete Cluster
                            </button>
                        </form>
                    @endif
                @endcan
            @endif
        </div>
    </div>

    @include('gp-clusters._nav')

    @if($errors->any())
        <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800 space-y-1">
            <div class="font-bold">Action could not be completed:</div>
            <ul class="list-disc pl-5 space-y-0.5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($hasDependentBatches)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900">
            <span class="font-bold">Training Batch Integrity Protection:</span>
            One or more Gram Panchayats in this cluster are currently linked to active GP-level Training Batches (<code>batch_gram_panchayats</code>).
            Cluster deletion and GP removal/replacement are restricted until dependent batches are reassigned or removed.
        </div>
    @endif

    <!-- Cluster Summary Cards -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs">
        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Cluster Code</span>
            <span class="text-lg font-extrabold text-slate-900 font-mono">{{ $gpCluster->cluster_code }}</span>
            <span class="text-[11px] text-slate-500 block mt-0.5">{{ $gpCluster->district?->name }}</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Assigned GPs</span>
            <span class="text-lg font-extrabold {{ $gpCluster->activeMembers->count() === $gpCluster->required_gp_count ? 'text-emerald-700' : 'text-amber-700' }}">
                {{ $gpCluster->activeMembers->count() }} / {{ $gpCluster->required_gp_count }}
            </span>
            <span class="text-[11px] text-slate-500 block mt-0.5">{{ $gpCluster->type_label }}</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Participant Capacity</span>
            <span class="text-lg font-extrabold text-blue-700">{{ $gpCluster->activeMembers->sum('participant_allocation') }} / {{ $gpCluster->expected_participants }}</span>
            <span class="text-[11px] text-slate-500 block mt-0.5">Standard 16 per training batch</span>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
            <span class="text-slate-400 font-semibold block">Blocks Spanned</span>
            @php $spannedBlocks = $gpCluster->activeMembers->pluck('gramPanchayat.block.name')->filter()->unique(); @endphp
            <span class="text-lg font-extrabold text-slate-900">{{ $spannedBlocks->count() }}</span>
            <span class="text-[11px] text-slate-500 block mt-0.5 truncate" title="{{ $spannedBlocks->implode(', ') }}">
                {{ $spannedBlocks->isNotEmpty() ? $spannedBlocks->implode(', ') : 'None assigned' }}
            </span>
        </div>
    </div>

    @if($gpCluster->description)
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 text-xs text-slate-600 shadow-2xs">
            <span class="font-bold text-slate-800">Cluster Description / Notes:</span>
            <p class="mt-1 whitespace-pre-line">{{ $gpCluster->description }}</p>
        </div>
    @endif

    <!-- Open Slot Banner & Quick Assign Form -->
    @if($gpCluster->activeMembers->count() < $gpCluster->required_gp_count)
        <div class="bg-amber-50/90 rounded-3xl border border-amber-200 p-5 space-y-3 text-xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-amber-900">
                        Incomplete Cluster ({{ $gpCluster->activeMembers->count() }} of {{ $gpCluster->required_gp_count }} GPs assigned)
                    </h2>
                    <p class="text-amber-800 mt-0.5">
                        Assign an available Gram Panchayat from {{ $gpCluster->district?->name }} to fill the open slot and maintain the 16-participant batch capacity.
                    </p>
                </div>
            </div>

            @if($canManage)
                @if($unassignedDistrictGps->isEmpty())
                    <p class="text-amber-900 font-semibold">No unassigned active Gram Panchayats are currently available in {{ $gpCluster->district?->name }}.</p>
                @else
                    <form action="{{ route('gp-clusters.gps.assign', $gpCluster) }}" method="POST" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end pt-1">
                        @csrf
                        <div class="sm:col-span-5">
                            <label class="block font-semibold text-amber-900 mb-1">Select Unassigned GP ({{ $gpCluster->district?->name }})</label>
                            <select name="gram_panchayat_id" required
                                class="w-full rounded-xl border border-amber-300 bg-white p-2.5 text-xs focus:border-blue-500 focus:outline-none">
                                <option value="">-- Choose Gram Panchayat --</option>
                                @foreach($unassignedDistrictGps as $gp)
                                    <option value="{{ $gp->id }}">{{ $gp->name }} ({{ $gp->display_code }}) &mdash; Block: {{ $gp->block?->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block font-semibold text-amber-900 mb-1">Participants</label>
                            @php $suggestedAlloc = max(1, 16 - $gpCluster->activeMembers->sum('participant_allocation')); @endphp
                            <input type="number" name="participant_allocation" min="1" max="16" value="{{ $suggestedAlloc }}"
                                class="w-full rounded-xl border border-amber-300 bg-white p-2.5 text-xs focus:border-blue-500 focus:outline-none">
                        </div>
                        <div class="sm:col-span-3">
                            <label class="block font-semibold text-amber-900 mb-1">Reason / Note (Optional)</label>
                            <input type="text" name="notes" placeholder="Filling open slot..."
                                class="w-full rounded-xl border border-amber-300 bg-white p-2.5 text-xs focus:border-blue-500 focus:outline-none">
                        </div>
                        <div class="sm:col-span-2">
                            <button type="submit"
                                class="w-full px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-semibold transition cursor-pointer">
                                + Assign GP
                            </button>
                        </div>
                    </form>
                @endif
            @endif
        </div>
    @endif

    <!-- Assigned GP Details & Participant Allocation Editor -->
    @php
        $initialAllocations = $gpCluster->activeMembers->mapWithKeys(fn($m) => [$m->id => (int) $m->participant_allocation])->toArray();
    @endphp
    <div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden"
         x-data="{
            allocations: {{ \Illuminate\Support\Js::from($initialAllocations) }},
            get totalAllocated() {
                return Object.values(this.allocations).reduce((acc, v) => acc + (parseInt(v) || 0), 0);
            }
         }">

        <!-- Dedicated external form avoids nested form tags inside action column -->
        @if($canManage && $gpCluster->cluster_type === \App\Models\GpCluster::TYPE_5GP && $gpCluster->activeMembers->isNotEmpty())
            <form id="allocation-update-form" action="{{ route('gp-clusters.allocations.update', $gpCluster) }}" method="POST">
                @csrf
                @method('PUT')
            </form>
        @endif

        <div class="px-6 py-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-bold text-slate-900">Assigned Gram Panchayats &amp; Participant Allocation</h2>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    @if($gpCluster->cluster_type === \App\Models\GpCluster::TYPE_4GP)
                        Standard 4-GP Cluster: Each Gram Panchayat allocates 4 participants (Total: 16 participants).
                    @else
                        5-GP Cluster: Participant allocation per GP is configurable (e.g., 4, 3, 3, 3, 3), provided the total strictly equals 16.
                    @endif
                </p>
            </div>

            <div class="flex items-center gap-3 text-xs">
                <div class="px-3 py-1.5 rounded-xl font-bold border"
                     :class="totalAllocated === 16 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200'">
                    Allocation Total: <span x-text="totalAllocated"></span> / 16
                </div>

                @if($canManage && $gpCluster->cluster_type === \App\Models\GpCluster::TYPE_5GP && $gpCluster->activeMembers->isNotEmpty())
                    <button type="submit" form="allocation-update-form"
                        :disabled="totalAllocated !== 16"
                        class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 disabled:bg-slate-300 disabled:cursor-not-allowed text-white font-semibold transition cursor-pointer">
                        Save Allocations
                    </button>
                @endif
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100 text-xs">
                <thead class="bg-slate-50/80 text-slate-500 uppercase text-[11px]">
                    <tr>
                        <th class="px-5 py-3 text-left font-bold">#</th>
                        <th class="px-5 py-3 text-left font-bold">GP Name</th>
                        <th class="px-5 py-3 text-left font-bold">GP Code</th>
                        <th class="px-5 py-3 text-left font-bold">Block</th>
                        <th class="px-5 py-3 text-left font-bold">District</th>
                        <th class="px-5 py-3 text-center font-bold">Participants</th>
                        <th class="px-5 py-3 text-left font-bold">Assigned By</th>
                        @if($canManage)
                            <th class="px-5 py-3 text-right font-bold">Manage GP</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($gpCluster->activeMembers as $idx => $member)
                        @php $gp = $member->gramPanchayat; @endphp
                        <tr class="hover:bg-slate-50/60">
                            <td class="px-5 py-3.5 text-slate-500 font-semibold">{{ $idx + 1 }}</td>
                            <td class="px-5 py-3.5 font-bold text-slate-900">{{ $gp?->name ?? 'Unknown GP' }}</td>
                            <td class="px-5 py-3.5 font-mono text-[11px] text-slate-600">{{ $gp?->display_code ?? '-' }}</td>
                            <td class="px-5 py-3.5 text-slate-700">{{ $gp?->block?->name ?? '-' }}</td>
                            <td class="px-5 py-3.5 text-slate-600">{{ $gpCluster->district?->name ?? '-' }}</td>
                            <td class="px-5 py-3.5 text-center">
                                @if($canManage && $gpCluster->cluster_type === \App\Models\GpCluster::TYPE_5GP)
                                    <input type="number"
                                        form="allocation-update-form"
                                        name="allocations[{{ $member->id }}]"
                                        x-model.number="allocations[{{ $member->id }}]"
                                        min="1" max="16" required
                                        class="w-16 text-center rounded-xl border border-slate-200 bg-slate-50 p-1.5 font-bold text-slate-900 focus:bg-white focus:border-blue-500 focus:outline-none">
                                @else
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 font-bold">
                                        {{ $member->participant_allocation }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-slate-500">
                                <div>{{ $member->assignedBy?->name ?? 'System' }}</div>
                                <div class="text-[10px] text-slate-400">{{ $member->assigned_at?->format('d M Y, h:i A') }}</div>
                            </td>
                            @if($canManage && $gp)
                                <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-1.5">
                                    @if($hasDependentBatches)
                                        <span class="text-[11px] text-slate-400 italic">Locked by batch</span>
                                    @else
                                        <button type="button"
                                            @click="openReplaceModal({{ $gp->id }}, {{ \Illuminate\Support\Js::from($gp->name) }})"
                                            class="px-2.5 py-1.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-semibold border border-indigo-200 transition cursor-pointer">
                                            Replace
                                        </button>

                                        <form action="{{ route('gp-clusters.gps.remove', [$gpCluster, $gp]) }}" method="POST" class="inline"
                                              onsubmit="return confirm('Remove {{ $gp->name }} from this cluster? The GP record remains intact and can be assigned elsewhere.');">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="reason" value="Removed from Cluster Details page">
                                            <button type="submit"
                                                class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 font-semibold border border-rose-200 transition cursor-pointer">
                                                Remove
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canManage ? 8 : 7 }}" class="px-5 py-8 text-center text-slate-400">
                                No active Gram Panchayats assigned to this cluster yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- History & Audit Trail Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- GP Membership History -->
        <div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
                <h2 class="text-sm font-bold text-slate-900">GP Assignment History</h2>
                <p class="text-[11px] text-slate-500">Preserved log of current and historical GP memberships on this cluster.</p>
            </div>
            <div class="overflow-x-auto max-h-80">
                <table class="min-w-full divide-y divide-slate-100 text-xs">
                    <thead class="bg-slate-50/80 text-slate-500 text-[11px]">
                        <tr>
                            <th class="px-4 py-2.5 text-left font-bold">Gram Panchayat</th>
                            <th class="px-4 py-2.5 text-center font-bold">Alloc.</th>
                            <th class="px-4 py-2.5 text-left font-bold">Timeline</th>
                            <th class="px-4 py-2.5 text-left font-bold">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($gpCluster->members as $hist)
                            <tr>
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold text-slate-900">{{ $hist->gramPanchayat?->name ?? 'GP #' . $hist->gram_panchayat_id }}</div>
                                    <div class="text-[10px] text-slate-400">{{ $hist->gramPanchayat?->block?->name }}</div>
                                </td>
                                <td class="px-4 py-2.5 text-center font-semibold text-slate-700">{{ $hist->participant_allocation }}</td>
                                <td class="px-4 py-2.5 text-[11px] text-slate-600">
                                    <div>In: {{ $hist->assigned_at?->format('d M Y H:i') }}</div>
                                    @if($hist->unassigned_at)
                                        <div class="text-rose-600">Out: {{ $hist->unassigned_at->format('d M Y H:i') }}</div>
                                    @endif
                                    @if($hist->notes)
                                        <div class="text-[10px] text-slate-400 italic mt-0.5">{{ $hist->notes }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5">
                                    @if($hist->is_active_assignment)
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700">Active</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500">Historical</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-6 text-center text-slate-400">No assignment history recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Audit Log -->
        <div class="bg-white rounded-3xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
                <h2 class="text-sm font-bold text-slate-900">Cluster Audit Trail</h2>
                <p class="text-[11px] text-slate-500">Chronological activity log for creation, updates, GP replacements, and status toggles.</p>
            </div>
            <div class="divide-y divide-slate-100 max-h-80 overflow-y-auto text-xs">
                @forelse($auditLogs as $log)
                    <div class="px-5 py-3 flex items-start justify-between gap-3">
                        <div>
                            <span class="inline-flex px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700 uppercase">
                                {{ str_replace('_', ' ', $log->event) }}
                            </span>
                            <div class="text-[11px] text-slate-600 mt-1">
                                By <span class="font-semibold text-slate-800">{{ $log->user?->name ?? 'System' }}</span>
                                &bull; {{ $log->created_at?->format('d M Y, h:i A') }}
                            </div>
                        </div>
                        @if(!empty($log->new_values))
                            <div class="text-[10px] text-slate-500 max-w-xs truncate font-mono bg-slate-50 px-2 py-1 rounded border border-slate-100"
                                 title="{{ json_encode($log->new_values) }}">
                                {{ \Illuminate\Support\Str::limit(json_encode($log->new_values), 60) }}
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="px-5 py-8 text-center text-slate-400">No audit log entries recorded yet.</div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Replace GP Modal -->
    @if($canManage && !$hasDependentBatches)
    <div x-show="replaceModalOpen" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
        <div @click.away="replaceModalOpen = false"
             class="bg-white rounded-3xl border border-slate-200 max-w-lg w-full p-6 shadow-xl space-y-4 text-xs">
            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-base font-extrabold text-slate-900">Replace Gram Panchayat</h3>
                    <p class="text-slate-500 mt-0.5">
                        Replacing <span class="font-bold text-slate-800" x-text="oldGpName"></span> in
                        <span class="font-mono font-bold text-blue-700">{{ $gpCluster->cluster_code }}</span>.
                    </p>
                </div>
                <button type="button" @click="replaceModalOpen = false" class="text-slate-400 hover:text-slate-700 text-lg leading-none cursor-pointer">&times;</button>
            </div>

            @if($unassignedDistrictGps->isEmpty())
                <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-800">
                    No unassigned active Gram Panchayats are available in {{ $gpCluster->district?->name }} to perform a replacement.
                </div>
            @else
                <form action="{{ route('gp-clusters.gps.replace', $gpCluster) }}" method="POST" class="space-y-4">
                    @csrf
                    <input type="hidden" name="old_gram_panchayat_id" :value="oldGpId">

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Filter Unassigned GPs</label>
                        <input type="text" x-model="gpSearch" placeholder="Type GP or block name to filter options..."
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Select Replacement GP <span class="text-rose-500">*</span></label>
                        <select name="new_gram_panchayat_id" required
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                            <option value="">-- Choose replacement GP --</option>
                            @foreach($unassignedDistrictGps as $candGp)
                                @php $label = $candGp->name . ' (' . $candGp->display_code . ') - ' . ($candGp->block?->name ?? ''); @endphp
                                <option value="{{ $candGp->id }}"
                                    x-show="!gpSearch || {{ \Illuminate\Support\Js::from(strtolower($label)) }}.includes(gpSearch.toLowerCase())">
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Reason for Replacement</label>
                        <input type="text" name="reason" placeholder="e.g., Closer geographic block proximity"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-2">
                        <button type="button" @click="replaceModalOpen = false"
                            class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold cursor-pointer">
                            Cancel
                        </button>
                        <button type="submit"
                            class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold cursor-pointer">
                            Confirm Replacement
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </div>
    @endif

</div>
@endsection
