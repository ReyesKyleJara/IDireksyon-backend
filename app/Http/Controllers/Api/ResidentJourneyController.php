<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ResidentJourney;
use App\Models\User;
use App\Services\RoadmapPlanner;
use App\Services\CatalogResidentReferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResidentJourneyController extends Controller
{
    private function resident(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->role === 'resident', 403);

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->resident($request);

        return response()->json(['data' => ResidentJourney::where('user_id', $user->id)
            ->orderBy('id')->get()->map(fn ($journey) => $this->presentWithReviews($journey))]);
    }

    private function presentWithReviews(ResidentJourney $journey): array
    {
        return [...$journey->present(), 'inventory_review_pending' => DB::table('journey_inventory_reviews')
            ->where('resident_journey_id', $journey->id)->pluck('step_identity')->all()];
    }

    public function reviewInventory(Request $request, int $journey): JsonResponse
    {
        $user = $this->resident($request);
        $data = $request->validate(['step_identity' => ['required', 'string', 'max:255'], 'acquired' => ['required', 'boolean']]);
        return CatalogResidentReferences::transaction(function () use ($user, $journey, $data) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = ResidentJourney::where('user_id', $user->id)->lockForUpdate()->findOrFail($journey);
            $pending = DB::table('journey_inventory_reviews')->where('resident_journey_id', $saved->id)->where('step_identity', $data['step_identity']);
            if (! (clone $pending)->exists()) throw ValidationException::withMessages(['step_identity' => 'This confirmation is no longer pending.']);
            $step = collect($saved->roadmapSteps())->first(fn ($row) => ResidentJourney::identity($row) === $data['step_identity']);
            if (! $step || ! in_array($step['type'], ['government_id', 'document'], true)) throw ValidationException::withMessages(['step_identity' => 'This item is no longer available.']);
            $updated = false;
            if ($data['acquired']) {
                $model = $step['type'] === 'government_id' ? \App\Models\GovernmentId::class : \App\Models\Document::class;
                if (! $model::whereKey($step['id'])->exists()) throw ValidationException::withMessages(['step_identity' => 'This item is no longer available.']);
                $relation = $step['type'] === 'government_id' ? $user->ownedGovernmentIds() : $user->ownedDocuments();
                $updated = count($relation->syncWithoutDetaching([$step['id']])['attached']) > 0;
            } else {
                DB::table('resident_journey_completions')->where('resident_journey_id', $saved->id)->where('step_identity', $data['step_identity'])->delete();
            }
            $pending->delete();
            return response()->json(['data' => $this->presentWithReviews($saved), 'inventory_updated' => $updated]);
        });
    }

    public function store(Request $request, RoadmapPlanner $planner): JsonResponse
    {
        $user = $this->resident($request);
        $data = $request->validate([
            'target_government_id_ids' => ['required_without:target_document_ids', 'array', 'list', 'max:100'],
            'target_government_id_ids.*' => ['required', 'integer', 'distinct', 'exists:government_ids,id'],
            'target_document_ids' => ['required_without:target_government_id_ids', 'array', 'list', 'max:100'],
            'target_document_ids.*' => ['required', 'integer', 'distinct', 'exists:documents,id'],
            'user_id' => ['prohibited'],
            'completed_step_identities' => ['prohibited'],
            'plan' => ['prohibited'],
        ]);
        $targets = $data['target_government_id_ids'] ?? [];
        $documents = $data['target_document_ids'] ?? [];
        if ($targets === [] && $documents === []) {
            throw ValidationException::withMessages(['targets' => 'Choose at least one target.']);
        }
        $keys = [...array_map(fn ($id) => 'government_id:'.$id, $targets), ...array_map(fn ($id) => 'document:'.$id, $documents)];
        sort($keys);
        $key = hash('sha256', json_encode($keys));

        $journey = CatalogResidentReferences::transaction(function () use ($user, $planner, $targets, $documents, $key) {
            // Serialize concurrent confirmations of the same account's target set.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = ResidentJourney::where('user_id', $user->id)->where('journey_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            $plan = $planner->build($user, $targets, $documents);
            if ($plan['blocked']) {
                throw ValidationException::withMessages(['journey' => 'This roadmap contains a blocked application or prerequisite. Review the roadmap before confirming.']);
            }

            if (collect($plan['steps'])->every(fn ($step) => $step['already_owned'] ?? false)) {
                throw ValidationException::withMessages(['journey' => 'You already have everything in this roadmap.']);
            }

            return ResidentJourney::create(['user_id' => $user->id, 'journey_key' => $key, 'plan' => $plan]);
        });

        return response()->json(['data' => $this->presentWithReviews($journey)], $journey->wasRecentlyCreated ? 201 : 200);
    }

    public function resolve(Request $request, int $journey, RoadmapPlanner $planner): JsonResponse
    {
        $user = $this->resident($request);
        $data = $request->validate([
            'resolution' => ['required', 'array:key,set_id,type,id,way_id,reset,item_id,qualifies,applies,unconfirm,evidence_id,choose_way,has_required_copy'],
            'resolution.key' => ['required', 'string', 'max:255'],
            'resolution.set_id' => ['sometimes', 'integer', 'min:1'],
            'resolution.type' => ['sometimes', 'in:government_id,document,manual'],
            'resolution.id' => ['sometimes', 'integer', 'min:1'],
            'resolution.way_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'resolution.reset' => ['sometimes', 'accepted'],
            'resolution.item_id' => ['sometimes', 'integer', 'min:1'],
            'resolution.evidence_id' => ['sometimes', 'integer', 'min:1'],
            'resolution.qualifies' => ['sometimes', 'boolean'],
            'resolution.applies' => ['sometimes', 'boolean'],
            'resolution.unconfirm' => ['sometimes', 'accepted'],
            'resolution.choose_way' => ['sometimes', 'accepted'],
            'resolution.has_required_copy' => ['sometimes', 'boolean'],
            'user_id' => ['prohibited'], 'plan' => ['prohibited'],
            'completed_step_identities' => ['prohibited'],
        ]);

        return CatalogResidentReferences::transaction(function () use ($user, $journey, $planner, $data) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = ResidentJourney::where('user_id', $user->id)->lockForUpdate()->findOrFail($journey);
            $reset = ! empty($data['resolution']['reset']) || ! empty($data['resolution']['unconfirm']);
            $step = $reset ? null : collect($saved->roadmapSteps())->flatMap(fn ($step) => [$step, ...($step['confirmed_preparation'] ?? [])])
                ->first(fn ($step) => ($step['resolution_key'] ?? $step['key'] ?? null) === $data['resolution']['key']);
            if (! $reset && ! $step) {
                throw ValidationException::withMessages(['resolution' => 'This choice is no longer in this journey. Reload your journey.']);
            }
            $resolution = ! $reset && ($step['resolution_ready'] ?? false) && count($data['resolution']) === 1
                ? null : $data['resolution'];
            $plan = $planner->build($user, $saved->plan['target_government_id_ids'] ?? [],
                $saved->plan['target_document_ids'] ?? [], $resolution);
            if ($plan['blocked'] && ! $reset) {
                throw ValidationException::withMessages(['resolution' => 'This option creates a blocked journey. Choose another accepted option.']);
            }
            $saved->update(['plan' => $plan]);
            // Completion rows are retained by identity. New acquisitions start incomplete.
            return response()->json(['data' => $this->presentWithReviews($saved)]);
        });
    }

    public function complete(Request $request, int $journey): JsonResponse
    {
        $user = $this->resident($request);
        $data = $request->validate([
            'step_identity' => ['required', 'string', 'max:255'],
            'completed' => ['sometimes', 'boolean'],
            'acknowledge_order' => ['sometimes', 'boolean'],
            'add_to_inventory' => ['sometimes', 'boolean'],
            'user_id' => ['prohibited'],
        ]);

        return CatalogResidentReferences::transaction(function () use ($user, $journey, $data) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = ResidentJourney::where('user_id', $user->id)->lockForUpdate()->findOrFail($journey);
            $steps = $saved->roadmapSteps();
            $identity = $data['step_identity'];
            $step = collect($steps)->first(fn ($step) => ResidentJourney::identity($step) === $identity
                || in_array($identity, ResidentJourney::guideIdentities($step), true));
            if (! $step || ! ResidentJourney::actionable($step)) {
                throw ValidationException::withMessages(['step_identity' => 'This is not an actionable step in this journey.']);
            }
            $parent = ResidentJourney::identity($step);
            $guides = ResidentJourney::guideIdentities($step);
            $query = DB::table('resident_journey_completions')->where('resident_journey_id', $saved->id);
            if (($data['completed'] ?? true) === false) {
                // Undoing one substep reopens its parent; undoing the parent resets its guide.
                $undo = $identity === $parent && ($step['journey_version'] ?? 0) < 2
                    ? [$parent, ...$guides] : [$parent, $identity];
                (clone $query)->whereIn('step_identity', $undo)->delete();
                return response()->json(['data' => $this->presentWithReviews($saved)]);
            }
            $completed = (clone $query)->pluck('step_identity')->all();
            $waiting = ResidentJourney::waitingOn($step, $steps, $completed);
            if ($waiting && ! ($data['acknowledge_order'] ?? false)) {
                throw ValidationException::withMessages(['step_identity' => 'Complete '.implode(', ', array_column($waiting, 'name')).' first.']);
            }
            $explicitMilestone = ($step['journey_version'] ?? 0) >= 2;
            if ($explicitMilestone && $identity === $parent && array_diff($guides, $completed)) {
                throw ValidationException::withMessages(['step_identity' => 'Complete the individual guide steps before marking this application complete.']);
            }
            $add = ! $explicitMilestone && $identity === $parent ? [$parent, ...$guides] : [$identity];
            if (! $explicitMilestone && $guides && ! array_diff($guides, [...$completed, ...$add])) {
                $add[] = $parent;
            }
            foreach (array_unique($add) as $key) {
                if (! in_array($key, $completed, true)) {
                    DB::table('resident_journey_completions')->insert([
                        'resident_journey_id' => $saved->id,
                        'step_identity' => $key,
                        'completed_at' => now(),
                    ]);
                }
            }

            // New clients ask separately whether to save received evidence.
            // Omitted values retain compatibility with older app versions.
            $inventoryUpdated = false;
            if (($data['add_to_inventory'] ?? true) && in_array($parent, $add, true) && ! in_array($parent, $completed, true) && in_array($step['type'] ?? null, ['government_id', 'document'], true)) {
                $id = $step['id'] ?? null;
                $model = $step['type'] === 'government_id' ? \App\Models\GovernmentId::class : \App\Models\Document::class;
                if (is_int($id) && $model::whereKey($id)->exists()) {
                    $relation = $step['type'] === 'government_id' ? $user->ownedGovernmentIds() : $user->ownedDocuments();
                    $inventoryUpdated = count($relation->syncWithoutDetaching([$id])['attached']) > 0;
                }
            }

            return response()->json(['data' => $this->presentWithReviews($saved), 'inventory_updated' => $inventoryUpdated]);
        });
    }

    /** Applies current Inventory and catalog guidance. Completion history is retained. */
    public function refresh(Request $request, int $journey, RoadmapPlanner $planner): JsonResponse
    {
        $user = $this->resident($request);

        return CatalogResidentReferences::transaction(function () use ($user, $journey, $planner) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = ResidentJourney::where('user_id', $user->id)->lockForUpdate()->findOrFail($journey);
            $plan = $planner->build($user, $saved->plan['target_government_id_ids'] ?? [], $saved->plan['target_document_ids'] ?? []);
            if ($plan['blocked']) {
                throw ValidationException::withMessages(['journey' => 'Part of this Journey is currently unavailable. Check with the issuing agency.']);
            }
            $saved->forceFill(['plan' => $plan, 'updated_at' => now()])->save();

            return response()->json(['data' => $this->presentWithReviews($saved)]);
        });
    }

    /** Removes this Journey, its progress and its choices. Inventory and Preparation stay. */
    public function destroy(Request $request, int $journey): JsonResponse
    {
        $user = $this->resident($request);

        return CatalogResidentReferences::transaction(function () use ($user, $journey) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = ResidentJourney::where('user_id', $user->id)->lockForUpdate()->findOrFail($journey);
            DB::table('resident_journey_resolutions')->where('user_id', $user->id)->where('journey_key', $saved->journey_key)->delete();
            $saved->delete();

            return response()->json(['data' => ['removed' => true]]);
        });
    }
}
