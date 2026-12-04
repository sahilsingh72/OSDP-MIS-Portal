<div class="bg-white rounded-2xl border border-slate-200/80 p-2 shadow-2xs flex items-center gap-1.5 overflow-x-auto text-xs font-semibold">
    <a href="{{ route('gp-clusters.dashboard') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.dashboard') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        Dashboard
    </a>
    @can('create', \App\Models\GpCluster::class)
    <a href="{{ route('gp-clusters.create') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.create') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        + Create Cluster
    </a>
    <a href="{{ route('gp-clusters.auto-generate') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.auto-generate*') ? 'bg-indigo-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        Auto Generate
    </a>
    @endcan
    <a href="{{ route('gp-clusters.index') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.index', 'gp-clusters.show', 'gp-clusters.edit') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        Cluster List
    </a>
    <a href="{{ route('gp-clusters.assignments') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.assignments') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        GP Assignment
    </a>
    <a href="{{ route('gp-clusters.reports') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.reports') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        Reports &amp; Exports
    </a>
    @can('configureTargets', \App\Models\GpCluster::class)
    <a href="{{ route('gp-clusters.config') }}"
        class="px-3.5 py-2 rounded-xl whitespace-nowrap transition {{ request()->routeIs('gp-clusters.config') ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
        Cluster Configuration
    </a>
    @endcan
</div>
