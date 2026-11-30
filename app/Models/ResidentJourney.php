<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ResidentJourney extends Model
{
    protected $fillable = ['user_id', 'journey_key', 'plan'];

    protected function casts(): array
    {
        return ['plan' => 'array'];
    }

    /** Call within the inventory update transaction, after locking the resident. */
    public static function discardUnavailableInventoryDecisions(User $resident): void
    {
        $owned = array_fill_keys([
            ...$resident->ownedGovernmentIds()->pluck('government_ids.id')->map(fn ($id) => 'government_id:'.$id)->all(),
            ...$resident->ownedDocuments()->pluck('documents.id')->map(fn ($id) => 'document:'.$id)->all(),
        ], true);
        foreach (self::where('user_id', $resident->id)->lockForUpdate()->get() as $journey) {
            $plan = $journey->plan;
            if (! isset($plan['inventory_decisions'])) {
                continue;
            }
            $decisions = array_intersect_key($plan['inventory_decisions'], $owned);
            if ($decisions !== $plan['inventory_decisions']) {
                $plan['inventory_decisions'] = $decisions;
                unset($plan['inventory_revision']);
                $journey->update(['plan' => $plan]);
            }
        }
    }

    public static function identity(array $step): string
    {
        return $step['type'] === 'unresolved_requirement'
            ? $step['resolution_key'] : $step['type'].':'.$step['id'];
    }

    public static function actionable(array $step): bool
    {
        return (in_array($step['type'], ['government_id', 'document'], true) || self::manualPreparation($step))
            && ! ($step['optional_inventory'] ?? false)
            && ! ($step['blocked'] ?? false)
            && (($step['guidance_mode'] ?? 'guided') !== 'informational_only' || ($step['inventory_available'] ?? false));
    }

    public static function manualPreparation(array $step): bool
    {
        return $step['type'] === 'unresolved_requirement'
            && ($step['kind'] ?? null) === 'requirement'
            && ($step['manual_preparation'] ?? false) === true
            && isset($step['suggestions']) && $step['suggestions'] === [];
    }

    public static function countsForProgress(array $step): bool
    {
        // Old saved plans may still contain guided choices. Never hide those
        // from the denominator, even though they cannot be marked complete.
        return $step['type'] === 'unresolved_requirement' || self::actionable($step);
    }

    /** Stable identities keep guide progress separate from catalog items. */
    public static function guideIdentities(array $step): array
    {
        $supportingGuide = ($step['track_supporting_guide'] ?? false)
            && ($step['type'] ?? null) === 'government_id'
            && ! ($step['already_owned'] ?? false)
            && (! ($step['inventory_available'] ?? false) || ($step['inventory_decision'] ?? null) === false);
        if ((! ($step['selected'] ?? false) && ! $supportingGuide) || ! self::actionable($step)) {
            return [];
        }

        return array_values(array_map(
            fn ($guide) => self::identity($step).':guide:'.$guide['id'],
            array_filter($step['application_steps'] ?? [], fn ($guide) => isset($guide['id']))
        ));
    }

    /** Alternative request methods count as one item, completed by any full method. */
    public static function methodGuideIdentities(array $step): array
    {
        if (! self::actionable($step) || self::guideIdentities($step) !== []) return [];
        $methods = [];
        foreach ($step['request_method_guides'] ?? [] as $method) {
            if (! isset($method['id'])) continue;
            $identities = [];
            foreach ($method['steps'] ?? [] as $guide) {
                if (isset($guide['id'])) $identities[] = self::identity($step).':method:'.$method['id'].':guide:'.$guide['id'];
            }
            if ($identities !== []) $methods[] = $identities;
        }
        return $methods;
    }

    /** Actionable steps this step still depends on. Unrelated steps can finish in any order. */
    public static function waitingOn(array $step, array $steps, array $completed): array
    {
        if (($step['inventory_available'] ?? false) && ($step['inventory_decision'] ?? null) !== false) {
            return [];
        }
        $actionable = [];
        foreach ($steps as $item) {
            if (self::actionable($item)) {
                $actionable[self::identity($item)] = $item;
            }
        }
        $waiting = [];
        foreach ($steps as $item) {
            if ($item['type'] === 'unresolved_requirement'
                && ($item['owner_key'] ?? null) === self::identity($step)
                && (! self::manualPreparation($item) || ! in_array(self::identity($item), $completed, true))) {
                $waiting[] = $item;
            }
        }
        foreach ($step['prerequisites'] ?? [] as $row) {
            if (($row['status'] ?? null) !== 'missing' || (($row['resolution'] ?? null) === 'reference_only' && ! ($row['inventory_evidence'] ?? false))
                || ! in_array($row['type'] ?? null, ['government_id', 'document'], true)) {
                continue;
            }
            $identity = $row['type'].':'.$row['id'];
            if (isset($actionable[$identity]) && ! in_array($identity, $completed, true)) {
                $waiting[] = $actionable[$identity];
            }
        }

        return $waiting;
    }

    public function present(): array
    {
        $completed = DB::table('resident_journey_completions')
            ->where('resident_journey_id', $this->id)->orderBy('step_identity')
            ->pluck('completed_at', 'step_identity');
        $completedAt = $completed;
        $completed = $completed->keys()->all();
        $plan = $this->currentPlan();
        $plan['steps'] = $this->withCatalogNotices($this->roadmapSteps($plan));
        // An older journey may have recorded an entire supporting ID as done.
        // Keep that completion intact until the resident explicitly undoes it.
        foreach ($plan['steps'] as &$step) {
            if (! ($step['selected'] ?? false) && ($step['type'] ?? null) === 'government_id'
                && in_array(self::identity($step), $completed, true)) {
                $step['track_supporting_guide'] = false;
            }
        }
        unset($step);
        foreach ($plan['steps'] as $step) {
            if (($step['inventory_available'] ?? false) && ($step['inventory_decision'] ?? null) === true) {
                $completed[] = self::identity($step);
            }
        }
        $completed = array_values(array_unique($completed));
        foreach ($plan['steps'] as $step) {
            $guideIds = self::guideIdentities($step);
            if ($guideIds !== [] && count(array_intersect($guideIds, $completed)) === count($guideIds)) {
                $completed[] = self::identity($step);
            }
            foreach (self::methodGuideIdentities($step) as $methodIds) {
                if (count(array_intersect($methodIds, $completed)) === count($methodIds)) {
                    $completed[] = self::identity($step);
                    break;
                }
            }
        }
        $completed = array_values(array_unique($completed));
        // Previously completed dependents become pending if their evidence is
        // removed or a confirmation is changed. Preserve history, not progress.
        do {
            $before = count($completed);
            $completed = array_values(array_filter($completed, function ($identity) use ($plan, $completed) {
                $step = collect($plan['steps'])->first(fn ($row) => self::identity($row) === $identity);
                return ! $step || self::waitingOn($step, $plan['steps'], $completed) === [];
            }));
        } while (count($completed) < $before);
        foreach ($plan['steps'] as $step) {
            if (self::waitingOn($step, $plan['steps'], $completed) !== []) {
                $completed = array_values(array_diff($completed, self::guideIdentities($step)));
                foreach (self::methodGuideIdentities($step) as $methodIds) {
                    $completed = array_values(array_diff($completed, $methodIds));
                }
            }
        }
        $choices = collect($plan['steps'])->filter(fn ($step) => $step['type'] === 'unresolved_requirement' && ! self::manualPreparation($step))->map(self::identity(...))->all();
        // Old manual completion must never complete a newly restored choice.
        $completed = array_values(array_diff($completed, $choices));
        $steps = array_values(array_filter($plan['steps'], self::countsForProgress(...)));
        $identities = [];
        $total = 0;
        foreach ($steps as $step) {
            $guideIds = self::guideIdentities($step);
            $total += $guideIds === [] ? 1 : count($guideIds);
            if (self::actionable($step)) {
                array_push($identities, ...($guideIds ?: [self::identity($step)]));
            }
        }
        $count = count(array_intersect($identities, $completed));
        $percentage = $total ? (int) round(100 * $count / $total) : 0;
        if ($count < $total) {
            $percentage = min(99, $percentage);
        }

        return [
            'id' => $this->id,
            'plan' => $plan,
            'completed_step_identities' => $completed,
            'completed_steps' => $count,
            'total_steps' => $total,
            'progress_percentage' => $percentage,
            // Set only when every step is done: the moment the last one finished.
            'completed_at' => $count > 0 && $count === $total
                ? Carbon::parse($completedAt->only($identities)->max() ?? $this->updated_at)->toIso8601String()
                : null,
        ];
    }

    /** Warns about catalog changes on read; the saved steps and progress are not altered. */
    private function withCatalogNotices(array $steps): array
    {
        $models = ['government_id' => GovernmentId::class, 'document' => Document::class];
        $ids = [];
        foreach ($steps as $step) {
            if (isset($models[$step['type']]) && ! ($step['already_owned'] ?? false)) {
                $ids[$step['type']][] = $step['id'];
            }
        }
        if ($ids === []) {
            return $steps;
        }
        $records = $changed = [];
        foreach ($ids as $type => $list) {
            $records[$type] = $models[$type]::whereKey($list)->get(['id', 'application_availability', 'guidance_mode'])->keyBy('id');
            foreach (ContentChangeLog::where('entity_type', $type)->whereIn('entity_id', $list)
                ->where('created_at', '>', $this->updated_at)->get() as $log) {
                if (preg_grep('/requirement|prerequisite|research/', $log->changed_fields ?? [])) {
                    $changed[$type.':'.$log->entity_id] = true;
                }
            }
        }
        foreach ($steps as &$step) {
            if (! isset($ids[$step['type']]) || ! in_array($step['id'], $ids[$step['type']], true)) {
                continue;
            }
            $record = $records[$step['type']][$step['id']] ?? null;
            $notice = match (true) {
                $record === null => 'This item is no longer listed. Review this Roadmap.',
                ! in_array($record->application_availability, ['available', 'limited_conditional'], true) => 'This item is now marked unavailable. Check with the issuing agency.',
                $record->guidance_mode === 'informational_only' => 'Guidance for this item has changed. Review this Roadmap.',
                isset($changed[$step['type'].':'.$step['id']]) => 'Requirements for this item changed after you saved this Roadmap.',
                default => null,
            };
            if ($notice !== null) {
                $step['catalog_notice'] = $notice;
            }
        }
        unset($step);

        return $steps;
    }

    /** Hide old method-only prompts on read; keep the stored acquisition snapshot intact. */
    public function roadmapSteps(?array $currentPlan = null): array
    {
        $currentPlan ??= $this->currentPlan();
        $steps = array_values(array_filter($currentPlan['steps'], function ($step) {
            if (($step['kind'] ?? null) !== 'path' || empty($step['suggestions'])) {
                return true;
            }
            [$type, $id] = array_pad(explode(':', $step['owner_key'] ?? ''), 2, null);
            $model = match ($type) {
                'document' => Document::class,
                'government_id' => GovernmentId::class,
                default => null,
            };
            $owner = $model ? $model::find($id) : null;
            if (! $owner) {
                return true;
            }
            $methodIds = $owner->requirementSets->filter(fn ($set) => \App\Support\ResidentRequirements::isRequestMethod($set))->pluck('id')->all();

            return ! collect($step['suggestions'])->every(fn ($option) => in_array($option['set_id'] ?? null, $methodIds, true));
        }));
        $unresolved = array_filter($steps, fn ($step) => $step['type'] === 'unresolved_requirement'
            && isset($step['owner_key'], $step['resolution_key']));
        if ($unresolved && (! empty($this->plan['target_government_id_ids']) || ! empty($this->plan['target_document_ids']))) {
            // Only refresh choices, never recalculate stored acquisition steps on read.
            $current = $currentPlan !== $this->plan
                ? $currentPlan
                : app(\App\Services\RoadmapPlanner::class)->build(
                    $this->resident(), $this->plan['target_government_id_ids'] ?? [], $this->plan['target_document_ids'] ?? [],
                    null, false, $this->plan['inventory_decisions'] ?? []);
            $currentChoices = collect($current['steps'])->where('type', 'unresolved_requirement')->keyBy('resolution_key');
            foreach ($steps as &$step) {
                if ($step['type'] === 'unresolved_requirement' && isset($step['resolution_key'])
                    && $currentChoices->has($step['resolution_key'])) {
                    $step = $currentChoices[$step['resolution_key']];
                } elseif ($step['type'] === 'unresolved_requirement' && isset($step['owner_key'])) {
                    // It may already be covered or the CMS checklist may have
                    // changed. Require an explicit review, never guess 'manual'.
                    $step['manual_preparation'] = false;
                    $step['resolution_ready'] = ! $current['blocked'];
                    $step['suggestions'] = [];
                }
            }
            unset($step);
        }

        return $steps;
    }

    /** Revalidate inventory decisions against current ownership on every read. */
    public function currentPlan(): array
    {
        $resident = $this->resident();
        if (isset($this->plan['inventory_revision'])) {
            $inventory = [
                ...$resident->ownedGovernmentIds()->pluck('government_ids.id')->map(fn ($id) => 'government_id:'.$id)->all(),
                ...$resident->ownedDocuments()->pluck('documents.id')->map(fn ($id) => 'document:'.$id)->all(),
            ];
            sort($inventory);
            if (hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR)) === $this->plan['inventory_revision']) {
                return $this->plan;
            }
        }
        $hadInventory = collect($this->plan['steps'] ?? [])->contains(
            fn ($step) => ($step['inventory_available'] ?? false) || ($step['already_owned'] ?? false)
        );
        if (! $hadInventory && empty($this->plan['inventory_decisions']) &&
            ! $resident->ownedGovernmentIds()->exists() && ! $resident->ownedDocuments()->exists()) {
            return $this->plan;
        }
        if (! array_key_exists('inventory_decisions', $this->plan)) {
            $ids = $this->plan['target_government_id_ids'] ?? [];
            $documents = $this->plan['target_document_ids'] ?? [];
            // Some legacy snapshots contain synthetic or deleted catalog
            // records. Keep those readable instead of inventing a new plan.
            if (($ids === [] && $documents === []) ||
                GovernmentId::whereKey($ids)->count() !== count($ids) ||
                Document::whereKey($documents)->count() !== count($documents)) {
                return $this->plan;
            }
        }
        return app(\App\Services\RoadmapPlanner::class)->build(
            $resident,
            $this->plan['target_government_id_ids'] ?? [],
            $this->plan['target_document_ids'] ?? [],
            null,
            false,
            $this->plan['inventory_decisions'] ?? [],
        );
    }

    private function resident(): \App\Models\User
    {
        return \App\Models\User::findOrFail($this->user_id);
    }
}
