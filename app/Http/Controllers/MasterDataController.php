<?php

namespace App\Http\Controllers;

use App\Models\Block;
use App\Models\District;
use App\Models\GramPanchayat;
use App\Models\TrainingModule;
use App\Models\TrainingTier;
use App\Models\Venue;
use App\Services\GpClusterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class MasterDataController extends Controller
{
    /**
     * Display master data catalog.
     */
    public function index(): View
    {
        $this->authorize('viewAny', \App\Models\District::class);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $scopedDistrictIds = $user->accessibleDistrictIds();
        $isStatewide = $scopedDistrictIds === null;

        if ($isStatewide) {
            $districts = District::withCount('blocks', 'venues', 'batches')->orderBy('name')->get();
            $tiers = TrainingTier::withCount('batches')->get();
            $venues = Venue::with('district', 'block')->withCount('batches')->orderBy('name')->get();
            $scopedDistrictNames = collect();
        } else {
            $filterIds = !empty($scopedDistrictIds) ? $scopedDistrictIds : [-1];
            $districts = District::whereIn('id', $filterIds)
                ->withCount('blocks', 'venues', 'batches')
                ->orderBy('name')
                ->get();
            $tiers = TrainingTier::withCount([
                'batches' => fn ($q) => $q->whereIn('district_id', $filterIds),
            ])->get();
            $venues = Venue::with('district', 'block')
                ->whereIn('district_id', $filterIds)
                ->withCount('batches')
                ->orderBy('name')
                ->get();
            $scopedDistrictNames = $districts->pluck('name');
        }

        $modules = TrainingModule::withCount('batches')->orderBy('module_number')->get();

        return view('master-data.index', compact(
            'districts',
            'tiers',
            'modules',
            'venues',
            'isStatewide',
            'scopedDistrictNames'
        ));
    }

    /**
     * API: Get blocks for a specific district (dependent dropdown).
     */
    public function getBlocks(int $districtId): JsonResponse
    {
        $blocks = Block::where('district_id', $districtId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return response()->json($blocks);
    }

    /**
     * API: Get Gram Panchayats for a specific block (dependent dropdown).
     */
    public function getGramPanchayats(int $blockId): JsonResponse
    {
        $gps = GramPanchayat::where('block_id', $blockId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return response()->json($gps);
    }

    /**
     * API: Get created GP Clusters (with view-only assigned GPs) for a specific district.
     */
    public function getGpClusters(Request $request, int $districtId, GpClusterService $clusterService): JsonResponse
    {
        if (Auth::check()) {
            $scopedDistrictIds = $clusterService->authorizedDistrictIds(Auth::user());
            if ($scopedDistrictIds !== null && !in_array($districtId, $scopedDistrictIds, true)) {
                return response()->json([]);
            }
        }

        $includeClusterId = $request->filled('include_cluster_id')
            ? (int) $request->query('include_cluster_id')
            : null;

        return response()->json(
            $clusterService->getClustersForDistrictSelection($districtId, $includeClusterId)
        );
    }
}
