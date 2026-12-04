@extends('layouts.app', ['title' => 'Edit ' . $gpCluster->cluster_code, 'headerTitle' => 'Edit GP Cluster'])

@section('content')
<div class="space-y-6">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                UPDATE CLUSTER METADATA
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">
                Edit Cluster: {{ $gpCluster->cluster_code }}
            </h1>
            <p class="text-xs text-slate-500 mt-1">
                Modify cluster name, assigned coordinator, description, or active status. To add, remove, or replace GPs, use Cluster Details.
            </p>
        </div>

        <a href="{{ route('gp-clusters.show', $gpCluster) }}"
            class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition shrink-0">
            &larr; Back to Details
        </a>
    </div>

    @include('gp-clusters._nav')

    @if($errors->any())
        <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800 space-y-1">
            <div class="font-bold">Please fix the following errors:</div>
            <ul class="list-disc pl-5 space-y-0.5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Edit Form -->
        <div class="lg:col-span-2 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
            <form action="{{ route('gp-clusters.update', $gpCluster) }}" method="POST" class="space-y-5 text-xs">
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1.5">Cluster Code</label>
                        <input type="text" value="{{ $gpCluster->cluster_code }}" disabled
                            class="w-full rounded-xl border border-slate-200 bg-slate-100 p-2.5 font-mono text-slate-600 cursor-not-allowed">
                        <p class="text-[10px] text-slate-400 mt-1">Unique system cluster code cannot be changed after creation.</p>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1.5">District &amp; Type</label>
                        <input type="text" value="{{ $gpCluster->district?->name }} ({{ $gpCluster->type_label }})" disabled
                            class="w-full rounded-xl border border-slate-200 bg-slate-100 p-2.5 text-slate-600 cursor-not-allowed">
                    </div>
                </div>

                <div>
                    <label for="cluster_name" class="block font-bold text-slate-700 mb-1.5">
                        Cluster Name <span class="text-rose-500">*</span>
                    </label>
                    <input type="text" id="cluster_name" name="cluster_name" required
                        value="{{ old('cluster_name', $gpCluster->cluster_name) }}"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                    @error('cluster_name')
                        <p class="text-rose-600 text-[11px] mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="coordinator_user_id" class="block font-bold text-slate-700 mb-1.5">Cluster Coordinator (Optional)</label>
                        <select id="coordinator_user_id" name="coordinator_user_id"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                            <option value="">-- Unassigned --</option>
                            @foreach($coordinators as $coord)
                                <option value="{{ $coord->id }}" {{ (string) old('coordinator_user_id', $gpCluster->coordinator_user_id) === (string) $coord->id ? 'selected' : '' }}>
                                    {{ $coord->name }}@if($coord->designation) ({{ $coord->designation }})@endif
                                </option>
                            @endforeach
                        </select>
                        @error('coordinator_user_id')
                            <p class="text-rose-600 text-[11px] mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="status" class="block font-bold text-slate-700 mb-1.5">
                            Cluster Status <span class="text-rose-500">*</span>
                        </label>
                        <select id="status" name="status" required
                            class="w-full rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">
                            <option value="active" {{ old('status', $gpCluster->status) === 'active' ? 'selected' : '' }}>Active</option>
                            <option value="inactive" {{ old('status', $gpCluster->status) === 'inactive' ? 'selected' : '' }}>Inactive</option>
                        </select>
                        <p class="text-[10px] text-slate-400 mt-1">Deactivating a cluster frees its GPs from active assignment unless reactivated.</p>
                        @error('status')
                            <p class="text-rose-600 text-[11px] mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div>
                    <label for="description" class="block font-bold text-slate-700 mb-1.5">Description / Operational Notes</label>
                    <textarea id="description" name="description" rows="4"
                        placeholder="Add geographic notes, training venue alignment, or coordination instructions..."
                        class="w-full rounded-xl border border-slate-200 bg-slate-50/70 p-3 text-xs focus:bg-white focus:border-blue-500 focus:outline-none">{{ old('description', $gpCluster->description) }}</textarea>
                    @error('description')
                        <p class="text-rose-600 text-[11px] mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                    <a href="{{ route('gp-clusters.show', $gpCluster) }}"
                        class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold transition">
                        Cancel
                    </a>
                    <button type="submit"
                        class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold shadow-sm transition cursor-pointer">
                        Save Changes
                    </button>
                </div>
            </form>
        </div>

        <!-- Current GPs Reference Card -->
        <div class="bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs text-xs space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold text-slate-900">Currently Assigned GPs</h2>
                <span class="px-2 py-0.5 rounded-lg bg-slate-100 text-slate-700 font-bold">
                    {{ $gpCluster->activeMembers->count() }} / {{ $gpCluster->required_gp_count }}
                </span>
            </div>

            <ul class="divide-y divide-slate-100">
                @forelse($gpCluster->activeMembers as $member)
                    <li class="py-2.5 flex items-center justify-between">
                        <div>
                            <div class="font-semibold text-slate-900">{{ $member->gramPanchayat?->name }}</div>
                            <div class="text-[10px] text-slate-400">{{ $member->gramPanchayat?->display_code }}</div>
                        </div>
                        <span class="px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 font-bold">
                            {{ $member->participant_allocation }} pts
                        </span>
                    </li>
                @empty
                    <li class="py-4 text-center text-slate-400">No active GPs assigned.</li>
                @endforelse
            </ul>

            <a href="{{ route('gp-clusters.show', $gpCluster) }}"
                class="block w-full text-center px-4 py-2.5 rounded-xl bg-slate-50 hover:bg-slate-100 text-slate-700 font-semibold border border-slate-200 transition">
                Manage GPs &amp; Allocations &rarr;
            </a>
        </div>
    </div>

</div>
@endsection
