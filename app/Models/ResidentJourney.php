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

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function identity(array $step): string
    {
        return $step['type'] === 'unresolved_requirement'
            ? $step['resolution_key'] : $step['type'].':'.$step['id'];
    }

    public static function actionable(array $step): bool
    {
        return (in_array($step['type'], ['government_id', 'document'], true) || self::manualPreparation($step))
            && ! ($step['blocked'] ?? false)
            && ! ($step['already_owned'] ?? false)
            && ($step['guidance_mode'] ?? 'guided') !== 'informational_only';
    }

    public static function manualPreparation(array $step): bool
    {
        return $step['type'] === 'unresolved_requirement'
            && ($step['kind'] ?? null) === 'requirement'
            && ($step['manual_preparation'] ?? false) === true
            && isset($step['suggestions']) && $step['suggestions'] === [];
    }

    /** Stable identities scoped to the guide saved with this journey. */
    public static function guideIdentities(array $step): array
    {
        return array_values(array_unique(array_map(
            fn ($guide) => self::identity($step).':guide:'.$guide['id'],
            array_filter($step['application_steps'] ?? [], fn ($guide) => isset($guide['id']) && is_numeric($guide['id']))
        )));
    }

    public static function countsForProgress(array $step): bool
    {
        // Old saved plans may still contain guided choices. Never hide those
        // from the denominator, even though they cannot be marked complete.
        return $step['type'] === 'unresolved_requirement' || self::actionable($step);
    }

    /** Actionable steps this step still depends on. Unrelated steps can finish in any order. */
    public static function waitingOn(array $step, array $steps, array $completed): array
    {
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
                && ! self::preparationFinished($item, $completed)) {
                $waiting[] = $item;
            }
        }
        foreach ($step['prerequisites'] ?? [] as $row) {
            if (($row['status'] ?? null) !== 'missing' || ($row['resolution'] ?? null) === 'reference_only'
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

    private static function preparationFinished(array $step, array $completed): bool
    {
        if ($step['requires_evidence_confirmation'] ?? false) return false;
        if (($step['preparation_status'] ?? null) === 'planned') {
            return ! array_diff($step['planned_dependencies'], $completed);
        }

        return self::manualPreparation($step) && in_array(self::identity($step), $completed, true);
    }

    private static function presentPreparation(array $group, array $completed): array
    {
        if (($group['preparation_status'] ?? null) === 'not_applicable') {
            return $group;
        }

        foreach ($group['accepted_ways'] as &$way) {
            foreach ($way['items'] as &$item) {
                $planned = $item['planned_identity'] ?? null;
                if ($planned !== null && ! ($item['already_owned'] ?? false) && ($item['prepared'] ?? null) !== true) {
                    $acquired = in_array($planned, $completed, true);
                    $item['can_confirm'] = $acquired;
                    $item['confirmed'] = ($item['confirmed'] ?? false) && $acquired;
                    $item['acquisition_completed'] = $acquired;
                }
            }
            unset($item);
        }
        unset($way);
        if (array_diff($group['confirmed_acquisitions'] ?? [], $completed)) {
            $group['preparation_status'] = 'planned';
            $group['message'] = 'Complete the planned acquisition to prepare this requirement.';
        }

        if ($group['requires_evidence_confirmation'] ?? false) {
            $way = collect($group['accepted_ways'])->firstWhere('selected', true);
            $group['preparation_items'] = $way['items'] ?? [];
            $confirmed = collect($group['preparation_items'])->filter(fn ($item) => $item['confirmed'] ?? false);
            $prepared = $confirmed->map(fn ($item) => $item['evidence_identity'] ?? \App\Services\JourneyRequirements::itemKey($item) ?? 'item:'.$item['item_id'])->unique()->count();
            if (($way['qualification_label'] ?? null) !== null
                && ($way['qualification_scope'] ?? null) === 'at_least_one'
                && ! $confirmed->contains(fn ($item) => $item['meets_qualification'] ?? false)) {
                $prepared = min($prepared, max(0, ($group['required_count'] ?? 1) - 1));
            }
            $group['prepared_count'] = min($group['required_count'] ?? 1, $prepared);
            if ($group['prepared_count'] < ($group['required_count'] ?? 1)) {
                $group['preparation_status'] = 'pending';
            }
        }
        return $group;
    }

    private static function preparationCounts(array $group, array $completed): array
    {
        if (($group['preparation_status'] ?? null) === 'not_applicable') return [0, 0];
        $current = isset($group['accepted_ways']) ? self::presentPreparation($group, $completed) : $group;

        return [max(1, $current['required_count'] ?? 1), $current['prepared_count'] ?? 0];
    }

    /** Equal weight for the same major sections shown in the journey UI. */
    private static function sectionPercentage(array $plan, array $completed): int
    {
        $targets = [
            ...array_map(fn ($id) => 'government_id:'.$id, $plan['target_government_id_ids'] ?? []),
            ...array_map(fn ($id) => 'document:'.$id, $plan['target_document_ids'] ?? []),
        ];
        $applications = array_filter($plan['steps'], fn ($step) =>
            $step['type'] !== 'unresolved_requirement' && ! ($step['already_owned'] ?? false));
        $applicationKeys = array_map(self::identity(...), $applications);
        $sections = [];
        $addPreparation = function (array $group, ?string $owner) use (&$sections, $targets, $applicationKeys, $completed): void {
            $key = in_array($owner, $targets, true) || ! in_array($owner, $applicationKeys, true)
                ? 'preparation' : 'application:'.$owner;
            $sections[$key] ??= [0, 0];
            [$required, $prepared] = self::preparationCounts($group, $completed);
            $sections[$key][0] += $required;
            $sections[$key][1] += min($required, max(0, $prepared));
        };
        foreach ($applications as $step) {
            $key = 'application:'.self::identity($step);
            $guides = self::guideIdentities($step);
            $sections[$key] = self::actionable($step)
                ? [1 + count($guides), (int) in_array(self::identity($step), $completed, true) + count(array_intersect($guides, $completed))]
                : [1, 0];
        }
        foreach ($plan['steps'] as $step) {
            if ($step['type'] === 'unresolved_requirement') {
                $owner = $step['owner_key'] ?? implode(':', array_slice(explode(':', $step['resolution_key'] ?? ''), 0, 2));
                $addPreparation($step, $owner);
            } elseif (! ($step['already_owned'] ?? false)) {
                foreach ($step['confirmed_preparation'] ?? [] as $group) {
                    $addPreparation($group, self::identity($step));
                }
            }
        }
        if ($sections === []) return 0;
        $fractions = array_map(fn ($counts) => $counts[0] ? $counts[1] / $counts[0] : 1, $sections);

        return (int) round(100 * array_sum($fractions) / count($fractions));
    }

    public function present(): array
    {
        $completed = DB::table('resident_journey_completions')
            ->where('resident_journey_id', $this->id)->orderBy('step_identity')
            ->pluck('completed_at', 'step_identity');
        $completedAt = $completed;
        $completed = $completed->keys()->all();
        $plan = [...$this->plan, 'steps' => $this->withCatalogNotices($this->roadmapSteps())];
        $choices = collect($plan['steps'])->filter(fn ($step) => $step['type'] === 'unresolved_requirement' && ! self::manualPreparation($step))->map(self::identity(...))->all();
        // Old manual completion must never complete a newly restored choice.
        $completed = array_values(array_diff($completed, $choices));
        $steps = array_values(array_filter($plan['steps'], self::countsForProgress(...)));
        $identities = array_map(self::identity(...), array_filter($steps, self::actionable(...)));
        $count = count(array_intersect($identities, $completed));
        $total = count($steps);
        if (($plan['journey_version'] ?? 0) >= 2) {
            foreach ($plan['steps'] as &$step) {
                if ($step['type'] === 'unresolved_requirement' && isset($step['accepted_ways'])) {
                    if (($step['preparation_status'] ?? null) === 'planned' && self::preparationFinished($step, $completed)) {
                        $step['preparation_status'] = 'satisfied';
                        $count++;
                    }
                    $step = self::presentPreparation($step, $completed);
                }
                if (! self::actionable($step)) {
                    if ($step['blocked'] ?? false) {
                        $total++;
                    }
                    continue;
                }
                $step['confirmed_preparation'] = array_map(fn ($group) => self::presentPreparation($group, $completed), $step['confirmed_preparation'] ?? []);
                $groups = array_filter($step['confirmed_preparation'], fn ($group) => $group['preparation_status'] !== 'not_applicable');
                $confirmed = array_filter($groups, fn ($group) => $group['preparation_status'] === 'satisfied');
                $guides = self::guideIdentities($step);
                $total += count($groups) + count($guides);
                $count += count($confirmed) + count(array_intersect($guides, $completed));
            }
            unset($step);
        }
        if (($plan['journey_version'] ?? 0) >= 3) {
            $count = $total = 0;
            foreach ($plan['steps'] as &$step) {
                if ($step['type'] === 'unresolved_requirement') {
                    [$required, $prepared] = self::preparationCounts($step, $completed);
                    $total += $required;
                    $count += $prepared;
                    continue;
                }
                if (! self::actionable($step)) {
                    if ($step['blocked'] ?? false) $total++;
                    continue;
                }
                $guides = self::guideIdentities($step);
                $total += 1 + count($guides);
                $count += (int) in_array(self::identity($step), $completed, true) + count(array_intersect($guides, $completed));
                foreach ($step['confirmed_preparation'] ?? [] as $group) {
                    [$required, $prepared] = self::preparationCounts($group, $completed);
                    $total += $required;
                    $count += $prepared;
                }
            }
            unset($step);
        }
        if (($plan['journey_version'] ?? 0) >= 3) {
            foreach ($plan['steps'] as &$owner) {
                if ($owner['type'] === 'unresolved_requirement') continue;
                $groups = array_filter($plan['steps'], fn ($group) => $group['type'] === 'unresolved_requirement'
                    && ($group['kind'] ?? null) === 'requirement' && ($group['owner_key'] ?? null) === self::identity($owner));
                $counts = array_map(fn ($group) => self::preparationCounts($group, $completed),
                    [...$groups, ...($owner['confirmed_preparation'] ?? [])]);
                $required = array_sum(array_column($counts, 0));
                $prepared = array_sum(array_column($counts, 1));
                $owner['preparation_readiness'] = ['prepared' => $prepared, 'total' => $required,
                    'percentage' => $required ? (int) floor(100 * $prepared / $required) : null];
            }
            unset($owner);
        }
        $percentage = $total ? (int) round(100 * $count / $total) : 0;
        if (($plan['journey_version'] ?? 0) >= 3) {
            $percentage = self::sectionPercentage($plan, $completed);
        }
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
                ? Carbon::parse($completedAt->only($identities)->max())->toIso8601String()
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
    public function roadmapSteps(): array
    {
        $steps = array_values(array_filter($this->plan['steps'], function ($step) {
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
        if (($this->plan['journey_version'] ?? 0) < 2 && $unresolved && (! empty($this->plan['target_government_id_ids']) || ! empty($this->plan['target_document_ids']))) {
            // Only refresh choices, never recalculate stored acquisition steps on read.
            $current = app(\App\Services\RoadmapPlanner::class)->build(
                $this->resident(), $this->plan['target_government_id_ids'] ?? [], $this->plan['target_document_ids'] ?? []);
            $currentChoices = collect($current['steps'])->where('type', 'unresolved_requirement')->keyBy('resolution_key');
            foreach ($steps as &$step) {
                if (self::manualPreparation($step)) {
                    continue;
                }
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

    private function resident(): \App\Models\User
    {
        return \App\Models\User::findOrFail($this->user_id);
    }
}
