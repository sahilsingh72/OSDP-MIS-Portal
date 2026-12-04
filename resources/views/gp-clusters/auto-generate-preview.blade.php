@extends('layouts.app', ['title' => 'Preview Proposed GP Clusters', 'headerTitle' => 'Preview & Confirm Auto Generation'])

@section('content')
<div class="space-y-6"
    x-data="previewEditor({
        clusters: {{ \Illuminate\Support\Js::from($preview['clusters']) }},
        poolGps: {{ \Illuminate\Support\Js::from($preview['pool_gps']) }}
    })">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs">
        <div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                PROPOSED GROUPING PREVIEW (NOT YET SAVED)
            </span>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight mt-1">
                Review Proposed Clusters &mdash; {{ $preview['district']->name }}
            </h1>
            <p class="text-xs text-slate-500 mt-1">
                Review, rename, adjust participant splits, or swap Gram Panchayats below. Nothing is saved until you click <strong>Confirm &amp; Save Proposed Clusters</strong>.
            </p>
        </div>

        <a href="{{ route('gp-clusters.auto-generate', ['district_id' => $preview['district']->id]) }}"
            class="px-4 py-2.5 rounded-2xl bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs border border-slate-200 transition shrink-0">
            &larr; Modify Parameters
        </a>
    </div>

    @include('gp-clusters._nav')

    @if($errors->any())
    <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 space-y-1">
        @foreach($errors->all() as $err)
            <div>&bull; {{ $err }}</div>
        @endforeach
    </div>
    @endif

    <!-- Live Duplicate / Participant Total Guard Banner -->
    <div x-show="validationIssue" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-800 font-semibold" style="display: none;">
        <span x-text="validationIssue"></span>
    </div>

    <form method="POST" action="{{ route('gp-clusters.auto-generate.confirm') }}" class="space-y-5 text-xs">
        @csrf
        <input type="hidden" name="district_id" value="{{ $preview['district']->id }}">
        <input type="hidden" name="grouping_strategy" value="{{ $preview['strategy'] }}">

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <template x-for="(cluster, cIdx) in clusters" :key="cIdx">
                <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm p-5 space-y-4">
                    <div class="flex items-start justify-between gap-2 pb-3 border-b border-slate-100">
                        <div class="flex-1 space-y-1.5">
                            <div class="flex items-center space-x-2">
                                <span class="px-2 py-0.5 rounded-md font-mono font-bold text-[11px] bg-blue-50 text-blue-700 border border-blue-200" x-text="cluster.cluster_code"></span>
                                <span class="px-2 py-0.5 rounded-md font-bold text-[10px] uppercase"
                                    :class="cluster.cluster_type === '5_gp' ? 'bg-indigo-50 text-indigo-700' : 'bg-emerald-50 text-emerald-700'"
                                    x-text="cluster.cluster_type === '5_gp' ? '5-GP Cluster' : '4-GP Cluster'"></span>
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-semibold"
                                    :class="cluster.is_cross_block ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-slate-100 text-slate-600'"
                                    x-text="cluster.grouping_note"></span>
                            </div>

                            <input type="hidden" :name="'clusters[' + cIdx + '][cluster_code]'" :value="cluster.cluster_code">
                            <input type="hidden" :name="'clusters[' + cIdx + '][cluster_type]'" :value="cluster.cluster_type">

                            <input type="text"
                                :name="'clusters[' + cIdx + '][cluster_name]'"
                                x-model="cluster.cluster_name"
                                required
                                class="w-full rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-1.5 font-bold text-slate-900 focus:bg-white focus:border-blue-500 focus:outline-none">
                        </div>

                        <div class="text-right shrink-0">
                            <span class="px-2 py-1 rounded-lg font-bold text-[11px]"
                                :class="clusterParticipantTotal(cIdx) === 16 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'">
                                <span x-text="clusterParticipantTotal(cIdx)"></span> / 16 pts
                            </span>
                        </div>
                    </div>

                    <!-- Editable GP Slots inside Proposed Cluster -->
                    <div class="space-y-2">
                        <template x-for="(gpRow, gIdx) in cluster.gps" :key="gIdx">
                            <div class="flex items-center gap-2 bg-slate-50/70 p-2 rounded-xl border border-slate-200/70">
                                <span class="w-5 text-center font-bold text-slate-400" x-text="gIdx + 1"></span>
                                <select :name="'clusters[' + cIdx + '][gps][' + gIdx + '][gram_panchayat_id]'"
                                    x-model.number="gpRow.gram_panchayat_id"
                                    class="flex-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800 focus:border-blue-500 focus:outline-none">
                                    <template x-for="poolGp in poolGps" :key="poolGp.id">
                                        <option :value="poolGp.id"
                                            :selected="Number(poolGp.id) === Number(gpRow.gram_panchayat_id)"
                                            x-text="poolGp.name + ' (' + poolGp.block_name + ')'"></option>
                                    </template>
                                </select>
                                <input type="number"
                                    :name="'clusters[' + cIdx + '][gps][' + gIdx + '][participant_allocation]'"
                                    x-model.number="gpRow.participant_allocation"
                                    :readonly="cluster.cluster_type === '4_gp'"
                                    min="1" max="16"
                                    class="w-16 rounded-lg border border-slate-200 px-2 py-1.5 text-center font-bold"
                                    :class="cluster.cluster_type === '4_gp' ? 'bg-slate-100 text-slate-600' : 'bg-white text-slate-900'">
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="text-slate-600">
                Total Proposed Clusters: <strong class="text-slate-900" x-text="clusters.length"></strong>
                &bull; Total Required GPs: <strong class="text-slate-900">{{ $preview['required_gps'] }}</strong>
            </div>

            <button type="submit"
                :disabled="Boolean(validationIssue)"
                class="px-6 py-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed text-white font-semibold shadow-md shadow-emerald-600/20 transition cursor-pointer">
                Confirm &amp; Save Proposed Clusters
            </button>
        </div>
    </form>
</div>

<script>
function previewEditor(config) {
    return {
        clusters: config.clusters || [],
        poolGps: config.poolGps || [],

        clusterParticipantTotal(cIdx) {
            return (this.clusters[cIdx]?.gps || []).reduce((sum, r) => sum + Number(r.participant_allocation || 0), 0);
        },

        get validationIssue() {
            const seen = new Set();
            for (let i = 0; i < this.clusters.length; i++) {
                const c = this.clusters[i];
                if (this.clusterParticipantTotal(i) !== 16) {
                    return 'Cluster ' + c.cluster_code + ' participant allocations must total exactly 16.';
                }
                for (const g of c.gps) {
                    const id = Number(g.gram_panchayat_id);
                    if (!id) return 'Every slot in ' + c.cluster_code + ' must select a Gram Panchayat.';
                    if (seen.has(id)) {
                        const gpObj = this.poolGps.find(p => Number(p.id) === id);
                        return 'Duplicate GP detected across proposed clusters: ' + (gpObj ? gpObj.name : ('GP #' + id));
                    }
                    seen.add(id);
                }
            }
            return null;
        }
    };
}
</script>
@endsection
