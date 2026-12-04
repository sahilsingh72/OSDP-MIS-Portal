@php
    $selectorDistrictId = old('district_id', $selectedDistrictId ?? '');
    $selectorClusterId = old('gp_cluster_id', $selectedGpClusterId ?? '');
    $clustersList = $initialGpClusters ?? [];
    $hasAnyClusters = (bool) ($hasAnyCreatedClusters ?? false);
    $canCreateCluster = auth()->user()?->can('create', \App\Models\GpCluster::class) ?? false;
@endphp

<!-- GP Cluster Selector & View-Only Assigned Gram Panchayats (shown ONLY for Gram Panchayat tier) -->
<div id="cluster_gp_container"
     class="{{ $isGpTier ? '' : 'hidden' }} pt-2 space-y-3"
     data-initial-clusters='@json($clustersList)'
     data-initial-district="{{ $selectorDistrictId }}"
     data-selected-cluster="{{ $selectorClusterId }}"
     data-has-any-clusters="{{ $hasAnyClusters ? '1' : '0' }}"
     data-include-cluster="{{ $includeClusterId ?? '' }}"
     data-create-cluster-url="{{ route('gp-clusters.create') }}"
     data-trainers-url="{{ route('api.trainers') }}"
     data-batch-id="{{ !empty($isEditMode) && isset($batch) ? $batch->id : '' }}"
     data-is-edit="{{ !empty($isEditMode) ? '1' : '0' }}">

    <div class="p-4 rounded-2xl border border-indigo-200/80 bg-indigo-50/30 space-y-3">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <label for="gp_cluster_id" class="block text-xs font-bold text-slate-900">
                    GP Cluster <span class="text-rose-500">*</span>
                    <span class="text-slate-500 font-normal ml-1">(Select an existing created GP cluster)</span>
                </label>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    Block selection is disabled for Gram Panchayat Cluster tier. Assigned GPs under the chosen cluster are displayed in read-only mode.
                </p>
            </div>
            @if($canCreateCluster)
                <a href="{{ route('gp-clusters.create', array_filter(['district_id' => $selectorDistrictId])) }}"
                   id="header_create_cluster_link"
                   class="text-[11px] font-semibold text-indigo-700 hover:text-indigo-900 hover:underline whitespace-nowrap">
                    + Manage / Create GP Cluster
                </a>
            @endif
        </div>

        <!-- Dropdown: ONLY created GP clusters -->
        <div id="gp_cluster_select_wrap" class="space-y-1.5">
            <select id="gp_cluster_id" name="gp_cluster_id" {{ $isGpTier ? '' : 'disabled' }}
                class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-xs text-slate-900 focus:border-blue-500 focus:outline-none">
                <option value="">-- Select Created GP Cluster --</option>
                @foreach($clustersList as $c)
                    <option value="{{ $c['id'] }}" {{ (string) $selectorClusterId === (string) $c['id'] ? 'selected' : '' }}>
                        {{ $c['cluster_code'] }} &mdash; {{ $c['cluster_name'] }} ({{ $c['type_label'] }}, {{ count($c['assigned_gps']) }} GPs, {{ $c['expected_participants'] }} Participants)
                    </option>
                @endforeach
            </select>
            @error('gp_cluster_id')
                <p class="text-[11px] font-semibold text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        <!-- Alert: Prompt user to select a district first (only when clusters exist but no district picked yet) -->
        <div id="select_district_cluster_prompt" class="hidden rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs text-blue-800">
            Select a <strong>District</strong> above to load the created GP Clusters available for scheduling.
        </div>

        <!-- Alert: No created cluster exists -->
        <div id="no_cluster_alert" class="hidden rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-900 space-y-2">
            <div class="font-bold flex items-center gap-1.5">
                <span>No GP Cluster Created Yet</span>
            </div>
            <p id="no_cluster_alert_text" class="text-amber-800 leading-relaxed">
                No GP cluster has been created yet. Please create a GP Cluster first before creating or updating a Gram Panchayat tier batch.
            </p>
            @if($canCreateCluster)
                <div>
                    <a id="create_gp_cluster_link" href="{{ route('gp-clusters.create') }}"
                       class="inline-flex items-center px-3.5 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-semibold text-xs transition shadow-2xs">
                        + Create GP Cluster First &rarr;
                    </a>
                </div>
            @endif
        </div>

        <!-- View-only panel of Assigned Gram Panchayats under selected cluster -->
        <div id="cluster_assigned_gps_panel" class="hidden rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="px-4 py-2.5 bg-slate-50 border-b border-slate-200/80 flex flex-wrap items-center justify-between gap-2">
                <div class="text-xs font-bold text-slate-800">
                    Assigned Gram Panchayats (View Mode Only)
                </div>
                <span id="selected_cluster_badge" class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                </span>
            </div>
            <div id="cluster_assigned_gps_body" class="p-3">
            </div>
            <div class="px-4 py-2 bg-slate-50/70 border-t border-slate-100 text-[11px] text-slate-500">
                Read-only view: Gram Panchayats and their participant allocations are managed in the GP Cluster Management module.
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const tierSelect = document.getElementById('training_tier_id');
    const districtSelect = document.getElementById('district_id');
    const blockContainer = document.getElementById('block_field_container');
    const blockSelect = document.getElementById('block_id');
    const gpContainer = document.getElementById('cluster_gp_container');
    const clusterSelectWrap = document.getElementById('gp_cluster_select_wrap');
    const clusterSelect = document.getElementById('gp_cluster_id');
    const promptBox = document.getElementById('select_district_cluster_prompt');
    const noClusterAlert = document.getElementById('no_cluster_alert');
    const noClusterAlertText = document.getElementById('no_cluster_alert_text');
    const createClusterLink = document.getElementById('create_gp_cluster_link');
    const headerCreateLink = document.getElementById('header_create_cluster_link');
    const assignedPanel = document.getElementById('cluster_assigned_gps_panel');
    const assignedBody = document.getElementById('cluster_assigned_gps_body');
    const selectedBadge = document.getElementById('selected_cluster_badge');
    const plannedInput = document.getElementById('planned_participants');
    const primaryTrainerSelect = document.getElementById('primary_trainer_id');
    const coTrainerSelect = document.getElementById('co_trainer_id');
    const trainerEmptyHint = document.getElementById('trainer_empty_hint');

    const hasAnyClusters = gpContainer?.dataset.hasAnyClusters === '1';
    const includeClusterId = gpContainer?.dataset.includeCluster || '';
    const baseCreateClusterUrl = gpContainer?.dataset.createClusterUrl || '/gp-clusters/create';
    const trainersUrl = gpContainer?.dataset.trainersUrl || '/api/trainers';
    const editBatchId = gpContainer?.dataset.batchId || '';
    const isEditMode = gpContainer?.dataset.isEdit === '1';
    let trainerRequestSeq = 0;

    let currentClusters = [];
    try {
        currentClusters = JSON.parse(gpContainer?.dataset.initialClusters || '[]');
    } catch (e) {
        currentClusters = [];
    }
    let pendingClusterSelection = gpContainer?.dataset.selectedCluster || '';

    function isGpTierSelected() {
        const opt = tierSelect.options[tierSelect.selectedIndex];
        return opt && opt.getAttribute('data-code') === 'gram_panchayat';
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str ?? '';
        return div.innerHTML;
    }

    function updateCreateLinks(districtId) {
        const target = districtId ? `${baseCreateClusterUrl}?district_id=${encodeURIComponent(districtId)}` : baseCreateClusterUrl;
        if (createClusterLink) createClusterLink.href = target;
        if (headerCreateLink) headerCreateLink.href = target;
    }

    function renderAssignedGps(clusterId, updateParticipants = false) {
        const cluster = currentClusters.find(c => String(c.id) === String(clusterId));
        if (!cluster) {
            assignedPanel.classList.add('hidden');
            assignedBody.innerHTML = '';
            selectedBadge.textContent = '';
            return;
        }

        if (updateParticipants && plannedInput && cluster.expected_participants) {
            plannedInput.value = cluster.expected_participants;
        }

        selectedBadge.textContent = `${cluster.cluster_code} • ${cluster.type_label} • ${cluster.expected_participants} Expected Participants`;

        const gps = Array.isArray(cluster.assigned_gps) ? cluster.assigned_gps : [];
        if (gps.length === 0) {
            assignedBody.innerHTML = '<p class="text-xs text-amber-700 py-2">No active Gram Panchayats are currently assigned to this cluster.</p>';
            assignedPanel.classList.remove('hidden');
            return;
        }

        let rowsHtml = `
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100 text-xs">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px]">
                        <tr>
                            <th class="px-3 py-2 text-left font-bold">#</th>
                            <th class="px-3 py-2 text-left font-bold">Gram Panchayat</th>
                            <th class="px-3 py-2 text-left font-bold">Code</th>
                            <th class="px-3 py-2 text-left font-bold">Block</th>
                            <th class="px-3 py-2 text-right font-bold">Participants</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">`;

        gps.forEach((gp, idx) => {
            rowsHtml += `
                        <tr>
                            <td class="px-3 py-2 text-slate-400 font-semibold">${idx + 1}</td>
                            <td class="px-3 py-2 font-bold text-slate-900">${escapeHtml(gp.name)}</td>
                            <td class="px-3 py-2 font-mono text-[11px] text-slate-600">${escapeHtml(gp.code)}</td>
                            <td class="px-3 py-2 text-slate-600">${escapeHtml(gp.block_name)}</td>
                            <td class="px-3 py-2 text-right font-semibold text-indigo-700">${Number(gp.participant_allocation || 0)}</td>
                        </tr>`;
        });

        rowsHtml += `
                    </tbody>
                </table>
            </div>`;

        assignedBody.innerHTML = rowsHtml;
        assignedPanel.classList.remove('hidden');
    }

    function populateClusters(clusters, selectedId = '', districtId = '') {
        currentClusters = Array.isArray(clusters) ? clusters : [];
        clusterSelect.innerHTML = '<option value="">-- Select Created GP Cluster --</option>';

        promptBox.classList.add('hidden');
        noClusterAlert.classList.add('hidden');
        clusterSelectWrap.classList.remove('hidden');

        if (!districtId) {
            clusterSelect.disabled = true;
            clusterSelect.required = false;
            if (!hasAnyClusters) {
                clusterSelectWrap.classList.add('hidden');
                noClusterAlertText.textContent = 'No GP clusters have been created yet. Please create a GP Cluster first before creating or updating a Gram Panchayat tier batch.';
                noClusterAlert.classList.remove('hidden');
            } else {
                clusterSelectWrap.classList.add('hidden');
                promptBox.classList.remove('hidden');
            }
            renderAssignedGps('');
            return;
        }

        if (currentClusters.length === 0) {
            const distOpt = districtSelect.options[districtSelect.selectedIndex];
            const distLabel = distOpt && distOpt.value ? distOpt.textContent.trim() : 'the selected district';
            clusterSelect.disabled = true;
            clusterSelect.required = false;
            clusterSelectWrap.classList.add('hidden');
            noClusterAlertText.textContent = `No GP clusters have been created in ${distLabel} yet. Please create a GP Cluster first before scheduling a Gram Panchayat tier batch.`;
            noClusterAlert.classList.remove('hidden');
            renderAssignedGps('');
            return;
        }

        clusterSelect.disabled = false;
        clusterSelect.required = isGpTierSelected();

        currentClusters.forEach(c => {
            const opt = document.createElement('option');
            opt.value = c.id;
            const gpCount = Array.isArray(c.assigned_gps) ? c.assigned_gps.length : 0;
            opt.textContent = `${c.cluster_code} — ${c.cluster_name} (${c.type_label}, ${gpCount} GPs, ${c.expected_participants} Participants)`;
            if (String(c.id) === String(selectedId)) {
                opt.selected = true;
            }
            clusterSelect.appendChild(opt);
        });

        if (selectedId) {
            clusterSelect.value = String(selectedId);
            renderAssignedGps(selectedId, false);
        } else {
            renderAssignedGps('');
        }
    }

    function loadDistrictClusters(districtId, selectedId = '') {
        updateCreateLinks(districtId);
        if (!districtId) {
            populateClusters([], '', '');
            return;
        }

        clusterSelect.innerHTML = '<option value="">Loading created GP clusters...</option>';
        const url = `/api/districts/${districtId}/gp-clusters` + (includeClusterId ? `?include_cluster_id=${encodeURIComponent(includeClusterId)}` : '');

        fetch(url)
            .then(res => res.json())
            .then(data => {
                populateClusters(data, selectedId, districtId);
            })
            .catch(() => {
                clusterSelect.innerHTML = '<option value="">Error loading GP clusters</option>';
            });
    }

    function loadDistrictBlocks(districtId) {
        if (!blockSelect) return;
        blockSelect.innerHTML = '<option value="">Loading blocks...</option>';

        if (!districtId) {
            blockSelect.innerHTML = '<option value="">-- Select District First --</option>';
            return;
        }

        fetch(`/api/districts/${districtId}/blocks`)
            .then(res => res.json())
            .then(data => {
                blockSelect.innerHTML = '<option value="">-- Select Block --</option>';
                data.forEach(block => {
                    const opt = document.createElement('option');
                    opt.value = block.id;
                    opt.textContent = block.name;
                    blockSelect.appendChild(opt);
                });
            })
            .catch(() => {
                blockSelect.innerHTML = '<option value="">Error loading blocks</option>';
            });
    }

    function populateTrainerSelect(selectEl, placeholder, trainers, includeEmail) {
        if (!selectEl) return;
        const previousVal = selectEl.value;
        selectEl.innerHTML = `<option value="">${placeholder}</option>`;

        let matchedPrev = false;
        trainers.forEach(trainer => {
            const opt = document.createElement('option');
            opt.value = trainer.id;
            opt.textContent = includeEmail && trainer.email
                ? `${trainer.name} (${trainer.email})`
                : trainer.name;
            if (String(trainer.id) === String(previousVal)) {
                opt.selected = true;
                matchedPrev = true;
            }
            selectEl.appendChild(opt);
        });

        selectEl.value = matchedPrev ? String(previousVal) : '';
    }

    function loadDistrictTrainers(districtId) {
        if (!primaryTrainerSelect && !coTrainerSelect) return;

        const reqSeq = ++trainerRequestSeq;
        const params = new URLSearchParams();
        if (districtId) params.set('district_id', districtId);
        if (editBatchId) params.set('batch_id', editBatchId);

        const query = params.toString();
        const url = query ? `${trainersUrl}?${query}` : trainersUrl;

        fetch(url)
            .then(res => {
                if (!res.ok) throw new Error('Failed to load trainers');
                return res.json();
            })
            .then(data => {
                if (reqSeq !== trainerRequestSeq) return;
                const trainers = Array.isArray(data) ? data : [];
                populateTrainerSelect(primaryTrainerSelect, '-- Assign Primary Trainer --', trainers, true);
                populateTrainerSelect(coTrainerSelect, '-- None / Single Trainer --', trainers, false);
                if (trainerEmptyHint) {
                    trainerEmptyHint.classList.toggle('hidden', trainers.length > 0);
                }
            })
            .catch(() => {});
    }

    function syncTierVisibility(isUserChange = false) {
        const gpMode = isGpTierSelected();
        const selectedOpt = tierSelect.options[tierSelect.selectedIndex];
        const defaultSize = selectedOpt ? selectedOpt.getAttribute('data-size') : null;

        if (isUserChange && defaultSize && plannedInput) {
            plannedInput.value = defaultSize;
        }

        if (gpMode) {
            if (blockContainer) blockContainer.classList.add('hidden');
            if (blockSelect) {
                blockSelect.value = '';
                blockSelect.disabled = true;
            }
            gpContainer.classList.remove('hidden');
            clusterSelect.disabled = false;

            const distId = districtSelect.value;
            updateCreateLinks(distId);

            if (isUserChange) {
                loadDistrictClusters(distId, pendingClusterSelection);
                pendingClusterSelection = '';
            } else {
                populateClusters(currentClusters, pendingClusterSelection, distId);
            }
        } else {
            if (blockContainer) blockContainer.classList.remove('hidden');
            if (blockSelect) {
                blockSelect.disabled = false;
                if (isUserChange && districtSelect.value && blockSelect.options.length <= 1) {
                    loadDistrictBlocks(districtSelect.value);
                }
            }
            gpContainer.classList.add('hidden');
            clusterSelect.disabled = true;
            clusterSelect.required = false;
        }
    }

    tierSelect.addEventListener('change', function () {
        syncTierVisibility(true);
    });

    districtSelect.addEventListener('change', function () {
        const districtId = this.value;
        pendingClusterSelection = '';
        if (isGpTierSelected()) {
            loadDistrictClusters(districtId, '');
        } else {
            loadDistrictBlocks(districtId);
        }
        loadDistrictTrainers(districtId);
    });

    clusterSelect.addEventListener('change', function () {
        renderAssignedGps(this.value, Boolean(this.value));
    });

    // Initialize state cleanly on load (handles edit mode and validation old() recovery)
    syncTierVisibility(false);
});
</script>
@endpush
