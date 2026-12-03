<?php

namespace App\Services;

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\ResidentJourney;
use App\Models\User;
use App\Support\ProcessingTime;
use App\Support\ResidentRequirements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoadmapPlanner
{
    public function build(User $resident, array $targets, array $documentTargets = [], ?array $resolution = null, bool $startFresh = false): array
    {
        foreach (['set_id', 'id', 'way_id', 'item_id', 'evidence_id'] as $field) {
            if (isset($resolution[$field])) {
                $resolution[$field] = (int) $resolution[$field];
            }
        }

        return CatalogResidentReferences::transaction(function () use ($resident, $targets, $documentTargets, $resolution, $startFresh) {
            $keys = [...array_map(fn ($id) => 'government_id:'.$id, $targets), ...array_map(fn ($id) => 'document:'.$id, $documentTargets)];
            sort($keys);
            $journeyKey = hash('sha256', json_encode($keys));
            // The account lock serializes independent option clicks for this resident.
            if ($resolution !== null || $startFresh) {
                User::whereKey($resident->id)->lockForUpdate()->firstOrFail();
            }
            $journey = ResidentJourney::where('user_id', $resident->id)->where('journey_key', $journeyKey)->first();
            if ($startFresh && ! $journey) {
                DB::table('resident_journey_resolutions')->where('user_id', $resident->id)->where('journey_key', $journeyKey)->delete();
            }
            $saved = DB::table('resident_journey_resolutions')->where('user_id', $resident->id)->where('journey_key', $journeyKey)->value('selections');
            $selections = $saved ? json_decode($saved, true, 512, JSON_THROW_ON_ERROR) : ['paths' => [], 'groups' => []];
            if ($journey) {
                // Older refreshed plans may already label a received target as
                // owned. Its recorded receipt still belongs to this journey.
                $acquisitions = collect($journey->plan['steps'])->filter(fn ($step) =>
                    in_array($step['type'], ['government_id', 'document'], true))
                    ->map(ResidentJourney::identity(...))->all();
                $selections['_completed_acquisitions'] = array_fill_keys(DB::table('resident_journey_completions')
                    ->where('resident_journey_id', $journey->id)->whereIn('step_identity', $acquisitions)
                    ->pluck('step_identity')->all(), true);
            }
            if (! empty($resolution['reset'])) {
                $selections = $this->clearChoice($selections, $resolution['key']);
                $this->saveSelections($resident, $journeyKey, $selections, $targets, $documentTargets);

                return $this->compose($resident, $targets, $documentTargets, $selections);
            }
            if (! empty($resolution['unconfirm'])) {
                $confirmation = 'item:'.($resolution['item_id'] ?? '');
                $key = $resolution['key'];
                $choice = $selections['groups'][$key] ?? [];
                $legacy = 'manual:'.($resolution['item_id'] ?? '');
                $current = $this->compose($resident, $targets, $documentTargets, $selections);
                $currentItem = collect($current['steps'])->flatMap(fn ($step) => [$step, ...($step['confirmed_preparation'] ?? [])])
                    ->first(fn ($step) => ($step['resolution_key'] ?? $step['key'] ?? null) === $key);
                $item = collect($currentItem['accepted_ways'] ?? [])->flatMap(fn ($way) => $way['items'])
                    ->firstWhere('item_id', $resolution['item_id'] ?? null);
                if (! ($item['confirmed'] ?? false)) {
                    throw ValidationException::withMessages(['resolution' => 'This item is no longer confirmed. Reload your Journey.']);
                }
                unset($choice['confirmed'][$confirmation], $choice['copy_answers'][$confirmation]);
                $choice['items'] = array_values(array_diff($choice['items'] ?? [], [$legacy]));
                if (empty($choice['items']) && empty($choice['confirmed']) && ! array_key_exists('applies', $choice) && ! ($choice['way_selected'] ?? false)) {
                    unset($selections['groups'][$key]);
                } else {
                    $selections['groups'][$key] = $choice;
                }
                $this->saveSelections($resident, $journeyKey, $selections, $targets, $documentTargets);
                app(RequirementPreparation::class)->save($resident, explode(':', $key)[0], (int) $resolution['item_id'], false);
                app(RequirementPreparation::class)->refreshJourneys($resident, implode(':', array_slice(explode(':', $key), 0, 2)));

                return $this->compose($resident, $targets, $documentTargets, $selections);
            }
            $plan = $this->compose($resident, $targets, $documentTargets, $selections);
            if ($resolution === null) {
                return $plan;
            }

            $step = collect($plan['steps'])->flatMap(fn ($step) => [$step, ...($step['confirmed_preparation'] ?? [])])
                ->first(fn ($step) => ($step['resolution_key'] ?? $step['key'] ?? null) === $resolution['key']);
            $option = collect($step['suggestions'] ?? [])->first(function ($option) use ($resolution, $step) {
                return ($step['kind'] ?? null) === 'path'
                    ? ($option['set_id'] === ($resolution['set_id'] ?? null))
                    : ($option['type'] === ($resolution['type'] ?? null) && $option['id'] === ($resolution['id'] ?? null) && $option['way_id'] === ($resolution['way_id'] ?? null));
            });
            if (! $step) {
                throw ValidationException::withMessages(['resolution' => 'This option is no longer available for this journey. Reload the suggested options.']);
            }
            if (array_key_exists('applies', $resolution) && filled($step['condition_label'] ?? null)) {
                $selections['groups'][$resolution['key']] = ['applies' => (bool) $resolution['applies']];
            } elseif (! empty($resolution['choose_way'])) {
                $way = collect($step['accepted_ways'] ?? [])->first(fn ($way) => $way['way_id'] === ($resolution['way_id'] ?? null));
                if (! $way || ($step['condition_needs_review'] ?? false)) {
                    throw ValidationException::withMessages(['resolution' => 'Choose an applicable alternative from this requirement.']);
                }
                $previous = $selections['groups'][$resolution['key']] ?? [];
                $selections['groups'][$resolution['key']] = ($previous['way_id'] ?? null) === $way['way_id']
                    ? [...$previous, 'way_selected' => true]
                    : [...array_intersect_key($previous, ['applies' => true]), 'way_id' => $way['way_id'], 'way_selected' => true];
            } elseif (isset($resolution['item_id']) || ($resolution['type'] ?? null) === 'manual') {
                $way = collect($step['accepted_ways'] ?? [])->first(fn ($way) => $way['way_id'] === ($resolution['way_id'] ?? null));
                $item = collect($way['items'] ?? [])->firstWhere('item_id', $resolution['item_id'] ?? $resolution['id'] ?? null);
                $copyAnswer = array_key_exists('has_required_copy', $resolution) ? (bool) $resolution['has_required_copy'] : null;
                if (array_key_exists('has_required_copy', $resolution) && ! ($item['requestable_copy'] ?? false)) {
                    throw ValidationException::withMessages(['resolution' => 'Copy answers are only valid for requestable documents.']);
                }
                if ($copyAnswer === false && $item && ! ($step['condition_needs_review'] ?? false)) {
                    $previous = $selections['groups'][$resolution['key']] ?? [];
                    $choice = ($previous['way_id'] ?? null) === $way['way_id'] ? $previous : array_intersect_key($previous, ['applies' => true]);
                    $choice['way_id'] = $way['way_id'];
                    $choice['way_selected'] = true;
                    $choice['copy_answers']['item:'.$item['item_id']] = false;
                    unset($choice['confirmed']['item:'.$item['item_id']]);
                    $selections['groups'][$resolution['key']] = $choice;
                    app(RequirementPreparation::class)->save($resident, explode(':', $resolution['key'])[0], $item['item_id'], false);
                    $plan = $this->compose($resident, $targets, $documentTargets, $selections);
                    $this->saveSelections($resident, $journeyKey, $selections, $targets, $documentTargets);
                    app(RequirementPreparation::class)->refreshJourneys($resident, $step['owner_key']);

                    return $plan;
                }
                $qualified = array_key_exists('qualifies', $resolution) ? (bool) $resolution['qualifies'] : null;
                $validity = $item['requires_validity_confirmation'] ?? false;
                $condition = $way['qualification_label'] ?? null;
                $evidenceId = isset($resolution['evidence_id']) ? (int) $resolution['evidence_id'] : null;
                if (! ($item['can_confirm'] ?? false)
                    || ($evidenceId !== null && ! collect($item['inventory_candidates'])->contains(fn ($candidate) => $candidate['id'] === $evidenceId))
                    || ($validity && $qualified !== true)
                    || ($condition !== null && ($qualified === null || ($way['qualification_scope'] === 'every' && ! $qualified)))) {
                    throw ValidationException::withMessages(['resolution' => 'Confirm an eligible accepted item and its applicable qualifications.']);
                }
                $previous = $selections['groups'][$resolution['key']] ?? [];
                $choice = ($previous['way_id'] ?? null) === $way['way_id'] ? $previous : array_intersect_key($previous, ['applies' => true]);
                $choice['way_id'] = $way['way_id'];
                $choice['way_selected'] = true;
                if ($item['requestable_copy'] ?? false) {
                    $choice['copy_answers']['item:'.$item['item_id']] = true;
                }
                $choice['confirmed']['item:'.$item['item_id']] = [
                    'qualified' => $qualified ?? false,
                    'identity' => $evidenceId !== null ? 'government_id:'.$evidenceId : (JourneyRequirements::itemKey($item) ?? $item['type']),
                ];
                $selections['groups'][$resolution['key']] = $choice;
                app(RequirementPreparation::class)->save($resident, explode(':', $resolution['key'])[0], $item['item_id'], true);
            } elseif (! $option) {
                throw ValidationException::withMessages(['resolution' => 'This option is no longer available for this journey. Reload the suggested options.']);
            } elseif ($step['kind'] === 'path') {
                $selections['paths'][$step['owner_key']] = $option['set_id'];
            } else {
                $previous = $selections['groups'][$resolution['key']] ?? [];
                $choice = ($previous['way_id'] ?? null) === $option['way_id'] ? $previous : array_intersect_key($previous, ['applies' => true]);
                $choice['way_id'] = $option['way_id'];
                $choice['way_selected'] = true;
                $choice['items'] = array_values(array_unique([...($choice['items'] ?? []), $option['type'].':'.$option['id']]));
                $selections['groups'][$resolution['key']] = $choice;
            }
            $plan = $this->compose($resident, $targets, $documentTargets, $selections);
            $this->saveSelections($resident, $journeyKey, $selections, $targets, $documentTargets);

            if (isset($resolution['item_id']) || ($resolution['type'] ?? null) === 'manual') {
                app(RequirementPreparation::class)->refreshJourneys($resident, $step['owner_key']);
            }

            return $plan;
        });
    }

    /** Target IDs stay on the row so catalog deletion can still read what it refers to. */
    private function saveSelections(User $resident, string $journeyKey, array $selections, array $targets, array $documentTargets): void
    {
        $row = DB::table('resident_journey_resolutions')->where('user_id', $resident->id)->where('journey_key', $journeyKey);
        if (empty($selections['paths']) && empty($selections['groups'])) {
            $row->delete();

            return;
        }
        unset($selections['_completed_acquisitions']);
        $selections['target_government_id_ids'] = array_values($targets);
        $selections['target_document_ids'] = array_values($documentTargets);
        DB::table('resident_journey_resolutions')->upsert([[
            'user_id' => $resident->id, 'journey_key' => $journeyKey, 'selections' => json_encode($selections, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id', 'journey_key'], ['selections', 'updated_at']);
    }

    /** Clearing an application path also clears the choices made under it. */
    private function clearChoice(array $selections, string $key): array
    {
        $owner = str_ends_with($key, ':path') ? substr($key, 0, -5) : null;
        if (! ($owner !== null ? isset($selections['paths'][$owner]) : isset($selections['groups'][$key]))) {
            throw ValidationException::withMessages(['resolution' => 'This choice is no longer saved. Reload your Journey.']);
        }
        if ($owner === null) {
            unset($selections['groups'][$key]);

            return $selections;
        }
        unset($selections['paths'][$owner]);
        foreach (array_keys($selections['groups'] ?? []) as $groupKey) {
            if (str_starts_with($groupKey, $owner.':set:')) {
                unset($selections['groups'][$groupKey]);
            }
        }

        return $selections;
    }

    /** Explicit choices still in this plan, so a resident can review and change them. */
    private function savedChoices(array $selections, array $nodes, array $catalog, array $checklists): array
    {
        $choices = [];
        foreach ($selections['paths'] ?? [] as $owner => $setId) {
            $set = collect($checklists[$owner] ?? [])->firstWhere('id', $setId);
            if ($set && isset($nodes[$owner])) {
                $choices[] = ['key' => $owner.':path', 'kind' => 'path', 'owner_key' => $owner,
                    'name' => 'Application requirements for '.$nodes[$owner]['name'],
                    'selected' => $set['display_label'].(filled($set['path_label'] ?? null) ? ' — '.$set['path_label'] : '')];
            }
        }
        foreach ($selections['groups'] ?? [] as $key => $choice) {
            $owner = implode(':', array_slice(explode(':', $key), 0, 2));
            $group = preg_match('/:group:(\d+)$/', $key, $match)
                ? collect($checklists[$owner] ?? [])->flatMap(fn ($set) => $set['groups'])->firstWhere('id', (int) $match[1]) : null;
            $way = collect($group['ways'] ?? [])->firstWhere('id', $choice['way_id'] ?? null);
            $names = [];
            foreach ($way['items'] ?? [] as $item) {
                if (isset($choice['confirmed']['item:'.$item['id']])
                    || in_array('manual:'.$item['id'], $choice['items'] ?? [], true)) {
                    $names[] = $item['name'];
                }
            }
            foreach ($choice['items'] ?? [] as $identity) {
                if (isset($catalog[$identity])) {
                    $names[] = $catalog[$identity]['name'];
                }
            }
            if (! $names && ($choice['way_selected'] ?? false)) {
                $names[] = 'Selected alternative';
            }
            if (! $names && array_key_exists('applies', $choice)) {
                $names[] = $choice['applies'] ? 'Applies to me' : 'Does not apply';
            }
            $names = array_unique($names);
            if (isset($nodes[$owner]) && $names !== [] && preg_match('/:group:(\d+)$/', $key, $match)) {
                $choices[] = ['key' => $key, 'kind' => 'requirement', 'owner_key' => $owner,
                    'name' => $group['title'] ?? 'Accepted option', 'selected' => implode(', ', $names)];
            }
        }

        return $choices;
    }

    private function compose(User $resident, array $targets, array $documentTargets, array $selections): array
    {
        $selections['_preparations'] = app(RequirementPreparation::class)->forResident($resident);
        $ownedIds = $resident->ownedGovernmentIds()
            ->pluck('government_ids.id')
            ->all();

        $ownedDocuments = $resident->ownedDocuments()
            ->pluck('documents.id')
            ->all();

        $status = app(PrerequisiteStatus::class);

        $catalog = [];

        foreach (
            [
                'government_id' => GovernmentId::class,
                'document' => Document::class,
            ] as $type => $model
        ) {
            foreach (
                $model::with([
                    'prerequisites.governmentId',
                    'prerequisites.document',
                    'fees.options',
                    'requirementSets.applicationSteps.blocks',
                    'requirementSets.groups.ways.items.governmentId',
                    'requirementSets.groups.ways.items.document',
                    'requirementSets.groups.items.governmentId',
                    'requirementSets.groups.items.document',
                ])
                    ->orderBy('id')
                    ->get() as $record
            ) {
                $catalog[$type.':'.$record->id] = [
                    'type' => $type,
                    'id' => $record->id,
                    'name' => CatalogEncoding::displayName($record),
                    '_identity_option' => $type === 'government_id' && JourneyRequirements::isSuggestedIdentityCredential($record->name, $record->acronym, $record->category),
                    // Same CMS picture the ID Directory shows, so option cards can use it.
                    'image_url' => $record->image_url,
                    'processing_time' => $record->processing_time,
                    'eligibility_age_type' => $record->eligibility_age_type,
                    'eligibility_min_age' => $record->eligibility_min_age,
                    'eligibility_max_age' => $record->eligibility_max_age,
                    '_option_facts' => RoadmapOptionFacts::forRecord($record),
                    'application_availability' => $record->application_availability,
                    'guidance_mode' => $record->guidance_mode,
                    'include_in_smart_sequencing' => $record->include_in_smart_sequencing,
                    'requirement_sets' => array_map(fn ($set) => [
                        ...$set,
                        'path_label' => $record->requirementSets->firstWhere('id', $set['id'])?->request_channel['label'] ?? null,
                    ], ResidentRequirements::generalForId($record)),
                    'prerequisites' => $status->evaluate(
                        CatalogPrerequisites::present($record),
                        $ownedIds,
                        $ownedDocuments
                    ),
                ];
            }
        }

        foreach ($catalog as $identity => &$entry) {
            $linked = collect($entry['requirement_sets'])->flatMap(fn ($set) => $set['groups'])
                ->flatMap(fn ($group) => $group['ways'])->flatMap(fn ($way) => $way['items'])
                ->contains(fn ($item) => JourneyRequirements::itemKey($item) !== null);
            $entry['requestable_copy'] = $entry['type'] === 'document'
                && ! $linked && ! collect($entry['prerequisites'])->contains(fn ($row) => in_array($row['type'], ['document', 'government_id'], true));
            $entry['request_guide'] = $entry['type'] === 'document'
                && ($entry['_option_facts']['has_legacy_guide'] || $entry['_option_facts']['guide_set_ids'])
                ? ['record_type' => 'document', 'record_id' => $entry['id']] : null;
        }
        unset($entry);

        $owned = array_fill_keys([
            ...array_map(fn ($id) => 'government_id:'.$id, $ownedIds),
            ...array_map(fn ($id) => 'document:'.$id, $ownedDocuments),
        ], true);
        $age = null;
        if ($resident->date_of_birth) {
            try {
                $dob = CarbonImmutable::parse($resident->date_of_birth);
                if ($dob->isPast()) {
                    $age = (int) $dob->diffInYears(now());
                }
            } catch (\Throwable) { /* Unknown applicant age remains review-only. */
            }
        }
        foreach ($catalog as &$record) {
            $record['acquisition_age_eligible'] = $age === null
                || ! in_array($record['eligibility_age_type'], ['minimum', 'range'], true)
                || (($record['eligibility_min_age'] === null || $age >= $record['eligibility_min_age'])
                    && ($record['eligibility_age_type'] !== 'range' || $record['eligibility_max_age'] === null || $age <= $record['eligibility_max_age']));
        }
        unset($record);
        $requirements = app(JourneyRequirements::class);
        $checklists = [];
        foreach ($catalog as $key => &$record) {
            $checklists[$key] = $record['requirement_sets'];
            $hasStructuredRequirements = (bool) $record['requirement_sets'];
            $resolved = $requirements->resolve($key, $record['requirement_sets'], $owned, $age, $selections, $catalog);
            // The checklist includes satisfied requirements too, so the
            // resident can review them instead of relying on the acquisition
            // planner's missing-items-only output.
            $record['requirements_checklist'] = $record['requirement_sets'];
            unset($record['requirement_sets']);
            // Structured Requirements are authoritative; legacy explicit prerequisites
            // remain the fallback for records without a structured checklist.
            if ($hasStructuredRequirements) {
                // Preserve legacy descriptive notes on the same linked item.
                // Applicability/status still comes from the structured group.
                foreach ($resolved['rows'] as &$row) {
                    if (! in_array($row['type'], ['government_id', 'document'], true)) {
                        continue;
                    }
                    $legacy = collect($record['prerequisites'])->first(fn ($old) => $old['type'] === $row['type'] && $old['id'] === $row['id'] && filled($old['condition'] ?? null));
                    if ($legacy) {
                        $row['condition'] = $legacy['condition'];
                    }
                }
                unset($row);
                $record['prerequisites'] = $resolved['rows'];
            } else {
                foreach ($record['prerequisites'] as &$row) {
                    if (filled($row['condition'] ?? null)) {
                        $row['status'] = 'manual';
                    }
                }
                unset($row);
            }
            $record['pending'] = $resolved['pending'];
            $record['confirmed_preparation'] = $resolved['satisfied'];
            $groups = array_filter([...$resolved['pending'], ...$resolved['satisfied']], fn ($group) =>
                $group['kind'] === 'requirement' && ($group['preparation_status'] ?? null) !== 'not_applicable');
            $total = array_sum(array_map(fn ($group) => $group['required_count'] ?? 1, $groups));
            $prepared = array_sum(array_map(fn ($group) => $group['prepared_count'] ?? 0, $groups));
            $record['preparation_readiness'] = ['prepared' => $prepared, 'total' => $total,
                'percentage' => $total ? (int) floor(100 * $prepared / $total) : null];
        }
        unset($record);

        // Presentation of a linked item is separate from exact Inventory ownership.
        foreach ($catalog as &$record) {
            foreach ($record['prerequisites'] as &$row) {
                if (! in_array($row['type'], ['government_id', 'document'], true)) {
                    continue;
                }

                $linked = $catalog[$row['type'].':'.$row['id']] ?? null;

                if (
                    empty($record['requirements_checklist'])
                    && ($linked['guidance_mode'] ?? 'guided')
                    === 'informational_only'
                ) {
                    $row['resolution'] = 'reference_only';
                    $row['message'] =
                        'This prerequisite must be obtained through its issuing institution or professional process.';
                }
            }

            unset($row);
        }

        unset($record);

        $states = [];
        $nodes = [];
        $ordered = [];

        $selected = array_fill_keys(
            [
                ...array_map(fn ($id) => 'government_id:'.$id, $targets),
                ...array_map(fn ($id) => 'document:'.$id, $documentTargets),
            ],
            true
        );

        $included = $this->includedKeys(array_keys($selected), $catalog, $owned);

        $visit = function (
            string $key,
            int $depth = 0
        ) use (
            &$visit,
            &$states,
            &$nodes,
            &$ordered,
            $catalog,
            $selected,
            $owned,
            $included,
            $checklists,
            $age,
            $selections,
            $status
        ): bool {
            if (($states[$key] ?? null) === 'done') {
                return $nodes[$key]['blocked'];
            }

            if (($states[$key] ?? null) === 'visiting') {
                $nodes[$key]['blocked'] = true;
                $nodes[$key]['issues'][] =
                    'Circular prerequisite detected. Contact the administrator.';

                return true;
            }

            $states[$key] = 'visiting';

            $record = $catalog[$key] ?? [
                'type' => explode(':', $key)[0],
                'id' => (int) explode(':', $key)[1],
                'name' => 'Unavailable catalog record',
                'application_availability' => null,
                'guidance_mode' => 'guided',
                'prerequisites' => [],
            ];

            // A selected item the resident already holds is shown as owned, not
            // acquired, so it adds no step and pulls in none of its requirements.
            if (isset($selected[$key], $owned[$key])
                && ! isset($selections['_completed_acquisitions'][$key])) {
                $nodes[$key] = [
                    ...$record,
                    'selected' => true,
                    'already_owned' => true,
                    'blocked' => false,
                    'issues' => [],
                    'prerequisite_readiness' => $status->readiness($record['prerequisites']),
                ];
                unset($nodes[$key]['pending'], $nodes[$key]['_option_facts']);
                $states[$key] = 'done';
                $ordered[] = $key;

                return false;
            }

            $issues = [];

            if (! isset($catalog[$key])) {
                $issues[] =
                    'A linked catalog record is missing. Contact the administrator.';
            } elseif (
                ! in_array(
                    $record['application_availability'],
                    ['available', 'limited_conditional'],
                    true
                )
            ) {
                $issues[] =
                    'This item is currently unavailable for acquisition.';
            }

            if ($depth >= 256) {
                $issues[] =
                    'The prerequisite chain could not be verified. Contact the administrator.';
            }

            if ($record['guidance_mode'] === 'informational_only') {
                $issues[] =
                    'This selected record is now Informational Only. Choose a guided target for acquisition guidance.';
            }

            $nodes[$key] = [
                ...$record,
                'selected' => isset($selected[$key]),
                'blocked' => (bool) $issues,
                'issues' => $issues,
                'guidance_incomplete' => ! ($record['_option_facts']['researched'] ?? false),
            ];

            foreach ($record['prerequisites'] as $row) {
                if ($record['guidance_mode'] === 'informational_only') {
                    break;
                }

                if (
                    ! in_array($row['type'], ['government_id', 'document'], true)
                    || $row['status'] !== 'missing'
                    || $depth >= 256
                ) {
                    continue;
                }

                $dependency = $row['type'].':'.$row['id'];

                if (($row['resolution'] ?? null) === 'reference_only') {
                    // A reference prerequisite remains required, but is not an acquisition step.
                    if (
                        ! in_array(
                            $catalog[$dependency]['application_availability']
                                ?? null,
                            ['available', 'limited_conditional'],
                            true
                        )
                    ) {
                        $nodes[$key]['blocked'] = true;
                        $nodes[$key]['issues'][] =
                            'Prerequisite path blocked: '
                            .$row['name']
                            .' is currently unavailable for acquisition.';
                    }

                    continue;
                }

                if ($visit($dependency, $depth + 1)) {
                    $nodes[$key]['blocked'] = true;
                    $nodes[$key]['issues'][] =
                        'Prerequisite path blocked: '.$row['name'];
                }
            }

            foreach ($record['pending'] ?? [] as $pending) {
                if ($record['guidance_mode'] !== 'guided') {
                    break;
                }
                $pendingKey = 'unresolved:'.$pending['key'];
                $options = [];
                foreach ($pending['suggestions'] as $option) {
                    if ($pending['kind'] === 'path') {
                        $options[] = $option;

                        continue;
                    }
                    $metrics = $this->optionMetrics($option, $pending, $catalog, $checklists, $owned, $included, $age, $selections,
                        array_fill_keys(array_keys(array_filter($states, fn ($state) => $state === 'visiting')), true));
                    if ($metrics === null) {
                        continue;
                    } // Never offer a path back to its dependent target.
                    // Already planned here, so using it adds no extra acquisition.
                    $options[] = [...$option, ...$metrics, 'image_url' => $catalog[$option['type'].':'.$option['id']]['image_url'] ?? null, 'in_journey' => isset($included[$option['type'].':'.$option['id']]), 'already_owned' => isset($owned[$option['type'].':'.$option['id']])];
                }
                if ($pending['kind'] !== 'path') {
                    $options = $this->rankOptions($options);
                }
                if ($pending['kind'] === 'requirement') {
                    $rankedWays = [];
                    foreach ($pending['accepted_ways'] as $index => $way) {
                        $available = 0;
                        $ownedCount = 0;
                        $newIds = 0;
                        $seen = [];
                        foreach ($way['items'] as $item) {
                            $identity = JourneyRequirements::itemKey($item);
                            $distinct = $identity ?? 'item:'.$item['item_id'];
                            if (isset($seen[$distinct])) continue;
                            $seen[$distinct] = true;
                            if ($identity === null || ($item['requestable_copy'] ?? false) || ($item['already_owned'] ?? false)) {
                                $available++;
                                $ownedCount += (int) ($item['already_owned'] ?? false);
                            } elseif (collect($options)->contains(fn ($option) => $option['way_id'] === $way['way_id']
                                && $option['type'] === $item['type'] && $option['id'] === ($item[$item['type'].'_id'] ?? null))) {
                                $available++;
                                $newIds++;
                            }
                        }
                        if ($available >= $way['required_count']) {
                            $rankedWays[] = ['id' => $way['way_id'], 'rank' => [-min($ownedCount, $way['required_count']), max(0, $way['required_count'] - ($available - $newIds)), $way['required_count'], $index]];
                        }
                    }
                    usort($rankedWays, fn ($a, $b) => $a['rank'] <=> $b['rank']);
                    $pending['recommended_way_id'] = $rankedWays[0]['id'] ?? null;
                    $pending['recommendation_requires_confirmation'] = true;
                }
                $nodes[$pendingKey] = [
                    ...$pending, 'type' => 'unresolved_requirement', 'id' => $pending['group_id'] ?? $record['id'],
                    'resolution_key' => $pending['key'], 'name' => $pending['name'], 'suggestions' => $options,
                    'manual_preparation' => false,
                    'selected' => false, 'blocked' => false, 'issues' => [], 'prerequisites' => [],
                    'prerequisite_readiness' => ['satisfied' => 0, 'total' => 0, 'percentage' => null, 'manual' => 0],
                ];
                $ordered[] = $pendingKey;
            }
            unset($nodes[$key]['pending'], $nodes[$key]['_option_facts']);
            $nodes[$key]['prerequisite_readiness'] =
                $status->readiness($record['prerequisites']);

            $states[$key] = 'done';
            $ordered[] = $key;

            return $nodes[$key]['blocked'];
        };

        // Each target's dependencies are placed before it. Targets that don't
        // depend on each other have no required order, so this only picks a
        // sensible, repeatable one: fewest steps, then known processing time.
        foreach ($this->independentOrder(array_keys($selected), $catalog) as $key) {
            $visit($key);
        }

        $steps = array_map(
            fn ($key) => $nodes[$key],
            $ordered
        );

        // Freeze only resident-facing guide data, never private research/evidence.
        foreach ($steps as &$step) {
            unset($step['request_guide']);
            $model = match ($step['type']) {
                'government_id' => GovernmentId::class,
                'document' => Document::class,
                default => null,
            };
            if (! $model || ($step['already_owned'] ?? false)) {
                continue;
            }
            $owner = $model::find($step['id']);
            if (! $owner) {
                continue;
            }
            $step['journey_version'] = 3;
            $paths = CatalogEncoding::detail($owner)['request_paths'];
            $general = array_values(array_filter($paths, fn ($path) => ! $path['is_request_method']));
            $chosen = $selections['paths'][$step['type'].':'.$step['id']] ?? null;
            $path = $chosen ? collect($general)->firstWhere('id', $chosen) : (count($general) === 1 ? $general[0] : null);
            if ($path) {
                $step['journey_path'] = $path;
                $step['application_steps'] = $path['guide'];
            }
            // Request methods remain optional reference guides, not progress tasks.
        }
        unset($step);

        return [
            'journey_version' => 3,
            'target_government_id_ids' => array_values($targets),
            'target_document_ids' => array_values($documentTargets),
            'blocked' => (bool) array_filter(
                $steps,
                fn ($step) => $step['blocked']
            ),
            'steps' => $steps,
            'planning_ready' => ! collect($steps)->contains(fn ($step) => $step['decision_required'] ?? false),
            'pending_decisions' => array_values(array_map(fn ($step) => [
                'key' => $step['resolution_key'], 'name' => $step['name'],
                'reason' => $step['decision_reason'] ?? null,
            ], array_filter($steps, fn ($step) => $step['decision_required'] ?? false))),
            'saved_choices' => $this->savedChoices($selections, $nodes, $catalog, $checklists),
        ];
    }

    /** Actual acquisitions only: accepted alternatives are not dependencies yet. */
    private function includedKeys(array $targets, array $catalog, array $owned): array
    {
        $included = [];
        $walk = function (string $key) use (&$walk, &$included, $catalog, $owned): void {
            if (isset($included[$key]) || isset($owned[$key])) {
                return;
            }
            $included[$key] = true;
            foreach ($catalog[$key]['prerequisites'] ?? [] as $row) {
                if ($row['status'] === 'missing' && in_array($row['type'], ['government_id', 'document'], true)
                    && ($row['resolution'] ?? null) !== 'reference_only') {
                    $walk($row['type'].':'.$row['id']);
                }
            }
        };
        foreach ($targets as $key) {
            $walk($key);
        }

        return $included;
    }

    private function independentOrder(array $keys, array $catalog): array
    {
        $rank = function (string $key) use ($catalog): array {
            $chain = $this->missingChain($key, $catalog);

            return [
                count($chain),
                $this->estimatedDays($chain, $catalog) ?? PHP_INT_MAX,
                $catalog[$key]['name'] ?? '',
                $key,
            ];
        };
        usort($keys, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $keys;
    }

    /** Total days for these records, or null when any of them has no usable duration. */
    private function estimatedDays(array $keys, array $catalog): ?int
    {
        $total = 0;
        foreach ($keys as $key) {
            $days = ProcessingTime::estimatedDays($catalog[$key]['processing_time'] ?? null);
            if ($days === null) {
                return null;
            }
            $total += $days;
        }

        return $total;
    }

    /** The record plus every prerequisite still to be obtained, following linked records. */
    private function missingChain(string $key, array $catalog): array
    {
        $seen = [];
        $walk = function (string $current) use (&$walk, &$seen, $catalog): void {
            if (isset($seen[$current])) {
                return;
            }
            $seen[$current] = true;
            foreach ($catalog[$current]['prerequisites'] ?? [] as $row) {
                if ($row['status'] === 'missing' && in_array($row['type'], ['government_id', 'document'], true)) {
                    $walk($row['type'].':'.$row['id']);
                }
            }
        };
        $walk($key);

        return array_keys($seen);
    }

    /** Evaluate choosing an option without saving the hypothetical choice or adding ownership. */
    private function optionMetrics(array $option, array $pending, array $catalog, array $checklists, array $owned, array $included, ?int $age, array $selections, array $ancestors): ?array
    {
        $key = $option['type'].':'.$option['id'];
        $owner = $pending['owner_key'];
        $previous = $selections['groups'][$pending['key']] ?? [];
        $items = ($previous['way_id'] ?? null) === $option['way_id'] ? ($previous['items'] ?? []) : [];
        $choice = ($previous['way_id'] ?? null) === $option['way_id'] ? $previous : array_intersect_key($previous, ['applies' => true]);
        $selections['groups'][$pending['key']] = [...$choice, 'way_id' => $option['way_id'], 'items' => array_values(array_unique([...$items, $key]))];
        $resolved = app(JourneyRequirements::class)->resolve($owner, $checklists[$owner], $owned, $age, $selections, $catalog);
        $catalog[$owner]['prerequisites'] = $resolved['rows'];
        $catalog[$owner]['pending'] = $resolved['pending'];
        $metrics = $this->metrics($key, $catalog, $ancestors);
        if ($metrics === null || ! $this->hasAcquisitionPath($key, $catalog, $checklists, $owned, $age, $selections, $ancestors)) {
            return null;
        }
        $chain = $this->includedKeys([$key], $catalog, $owned);
        $new = array_values(array_diff(array_keys($chain), array_keys($included), array_keys($owned)));
        $additional = array_values(array_diff($new, [$key]));
        $combinationRemaining = max(0, ($option['remaining_count'] ?? 1) - 1);
        $unresolved = $combinationRemaining;
        $manual = $reference = 0;
        $covered = $ownedDocuments = $plannedDocuments = [];
        foreach (array_keys($chain) as $node) {
            foreach ($catalog[$node]['pending'] ?? [] as $choice) {
                if (($choice['preparation_status'] ?? null) === 'planned') {
                    continue;
                }
                $best = null;
                foreach ($choice['accepted_ways'] ?? [] as $way) {
                    $wayCovered = [];
                    foreach ($way['items'] as $item) {
                        $identity = JourneyRequirements::itemKey($item);
                        if ($identity !== null && (isset($owned[$identity]) || isset($included[$identity]))
                            && $identity !== $owner && $identity !== $node) {
                            $wayCovered[$identity] = $item['type'];
                        }
                    }
                    $remaining = max(0, $way['required_count'] - count($wayCovered));
                    if ($best === null || $remaining < $best['remaining']) {
                        $best = ['remaining' => $remaining, 'covered' => $wayCovered];
                    }
                }
                $unresolved += $best['remaining'] ?? max(1, $choice['remaining_count'] ?? 1);
                foreach ($best['covered'] ?? [] as $identity => $type) {
                    $covered[$identity] = true;
                    if ($type === 'document') {
                        if (isset($owned[$identity])) $ownedDocuments[$identity] = true;
                        else $plannedDocuments[$identity] = true;
                    }
                }
            }
            foreach ($catalog[$node]['prerequisites'] as $row) {
                if ($row['status'] === 'manual') {
                    $manual++;
                }
                if (! in_array($row['type'], ['government_id', 'document'], true)) {
                    if ($row['type'] === 'requirement' && $row['status'] === 'satisfied') {
                        foreach ($checklists[$node] as $set) {
                            foreach ($set['groups'] as $group) {
                                if ($group['id'] !== $row['id']) continue;
                                foreach ($group['ways'] as $way) {
                                    $matches = [];
                                    foreach ($way['items'] as $item) {
                                        $identity = JourneyRequirements::itemKey($item);
                                        if ($identity !== null && isset($owned[$identity])) $matches[$identity] = true;
                                    }
                                    if ($way['qualification_type'] === 'none' && count($matches) >= $way['required_count']) {
                                        foreach (array_slice(array_keys($matches), 0, $way['required_count']) as $identity) {
                                            $covered[$identity] = true;
                                            if (str_starts_with($identity, 'document:')) $ownedDocuments[$identity] = true;
                                        }
                                        break;
                                    }
                                }
                            }
                        }
                    }
                    continue;
                }
                $identity = $row['type'].':'.$row['id'];
                if (isset($owned[$identity]) || isset($included[$identity])) {
                    $covered[$identity] = true;
                    if ($row['type'] === 'document') {
                        if (isset($owned[$identity])) $ownedDocuments[$identity] = true;
                        else $plannedDocuments[$identity] = true;
                    }
                }
                if ($row['status'] === 'missing' && ($row['resolution'] ?? null) === 'reference_only') $reference++;
            }
        }
        $idSteps = count(array_filter($additional, fn ($node) => $catalog[$node]['type'] === 'government_id'));
        $directMissing = count(array_filter($catalog[$key]['prerequisites'], fn ($row) => $row['status'] === 'missing'
            && (! in_array($row['type'], ['government_id', 'document'], true) || ! isset($included[$row['type'].':'.$row['id']]))));
        $flowComplete = $unresolved === 0 && $manual === 0 && $reference === 0;
        foreach (array_unique([$key, ...$new]) as $node) {
            $flowComplete = $flowComplete && $this->hasGuide($node, $catalog, $checklists, $age, $selections);
        }

        $researched = (bool) ($catalog[$key]['_option_facts']['researched'] ?? false);

        return [...$metrics,
            'researched' => $researched,
            'missing_prerequisites' => $directMissing,
            'additional_steps' => count($additional), 'additional_id_steps' => $idSteps,
            'combination_remaining' => $combinationRemaining,
            'unresolved_choices' => $unresolved, 'manual_review_steps' => $manual + $reference,
            'preparation_steps' => count($additional) + $unresolved + $manual + $reference,
            'covered_prerequisites' => count($covered),
            'uses_owned_documents' => (bool) $ownedDocuments, 'uses_roadmap_documents' => (bool) $plannedDocuments,
            'no_additional_id_required' => $researched && $idSteps === 0 && $unresolved === 0 && $manual === 0 && $reference === 0,
            'estimated_days' => $new && $unresolved === 0 && $manual === 0 && $reference === 0 ? $this->estimatedDays($new, $catalog) : null,
            'known_cost' => $unresolved === 0 && $manual === 0 && $reference === 0 ? $this->knownAdditionalCost($new, $catalog) : null,
            'acquisition_flow_complete' => $flowComplete,
            'ranking_is_estimate' => $unresolved > 0 || $manual > 0 || $reference > 0,
        ];
    }

    /** Find complete escape routes, including explicit application-path alternatives. */
    private function hasAcquisitionPath(string $key, array $catalog, array $checklists, array $owned, ?int $age, array $selections, array $forbidden): bool
    {
        $variants = [];
        foreach ($catalog as $candidate => $record) {
            $path = collect($record['pending'] ?? [])->firstWhere('kind', 'path');
            if ($path === null) {
                $variants[$candidate] = [['rows' => $record['prerequisites'], 'pending' => $record['pending'] ?? []]];
                continue;
            }
            $variants[$candidate] = [];
            foreach ($path['suggestions'] as $option) {
                $trial = $selections;
                $trial['paths'][$candidate] = $option['set_id'];
                $variants[$candidate][] = app(JourneyRequirements::class)->resolve($candidate, $checklists[$candidate], $owned, $age, $trial, $catalog);
            }
        }
        // A least fixed point avoids exponentially expanding mutually accepted IDs.
        $possible = $owned;
        do {
            $changed = false;
            foreach ($catalog as $candidate => $record) {
                if (isset($possible[$candidate]) || isset($forbidden[$candidate])
                    || ! ($record['acquisition_age_eligible'] ?? true)
                    || ! in_array($record['application_availability'], ['available', 'limited_conditional'], true)) continue;
                foreach ($variants[$candidate] as $variant) {
                    if ($this->viableRequirements($variant, $checklists[$candidate], $catalog, $owned, $possible)) {
                        $possible[$candidate] = true;
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed && ! isset($possible[$key]));

        return isset($possible[$key]);
    }

    private function viableRequirements(array $resolved, array $sets, array $catalog, array $owned, array $possible): bool
    {
        foreach ($resolved['rows'] as $row) {
            if ($row['status'] === 'missing' && in_array($row['type'], ['government_id', 'document'], true)
                && ($row['resolution'] ?? null) !== 'reference_only'
                && ! isset($possible[$row['type'].':'.$row['id']])) return false;
        }
        foreach ($resolved['pending'] as $pending) {
            if ($pending['kind'] === 'path') return false;
            if ($pending['condition_needs_review'] ?? false) continue;
            if (($pending['preparation_status'] ?? null) === 'planned') continue;
            $set = collect($sets)->firstWhere('id', $pending['set_id']);
            $group = collect($set['groups'])->firstWhere('id', $pending['group_id']);
            $escape = false;
            foreach ($group['ways'] as $way) {
                if (! JourneyRequirements::usable($way)) continue;
                $available = [];
                foreach ($way['items'] as $item) {
                    $identity = JourneyRequirements::itemKey($item);
                    if ($identity === null) {
                        // Only a real custom item is manual work. Missing or
                        // unavailable linked IDs must never be relabelled manual.
                        $available['manual:'.$item['id']] = true;
                    } elseif (isset($owned[$identity]) || (isset($possible[$identity], $catalog[$identity])
                        && JourneyRequirements::suggestible($catalog[$identity]))) {
                        $available[$identity] = true;
                    }
                }
                if (count($available) >= $way['required_count']) {
                    $escape = true;
                    break;
                }
            }
            if (! $escape) return false;
        }

        return true;
    }

    private function hasGuide(string $key, array $catalog, array $checklists, ?int $age, array $selections): bool
    {
        $facts = $catalog[$key]['_option_facts'];
        if ($facts['has_legacy_guide']) return true;
        $chosen = $selections['paths'][$key] ?? null;
        if ($chosen !== null) return in_array($chosen, $facts['guide_set_ids'], true);
        $applicable = array_filter($checklists[$key], fn ($set) => $set['applicant_type'] !== 'custom'
            && ($set['applicant_type'] === 'all' || ($age !== null
                && ($set['min_age'] === null || $age >= $set['min_age']) && ($set['max_age'] === null || $age <= $set['max_age']))));

        return count($applicable) === 1 && in_array(array_values($applicable)[0]['id'], $facts['guide_set_ids'], true);
    }

    private function knownAdditionalCost(array $keys, array $catalog): ?array
    {
        if (! $keys) return null;
        $total = ['min' => 0.0, 'max' => 0.0, 'currency' => null];
        foreach ($keys as $key) {
            $cost = $catalog[$key]['_option_facts']['cost'];
            if ($cost === null || ($total['currency'] !== null && $total['currency'] !== $cost['currency'])) return null;
            $total['min'] += $cost['min'];
            $total['max'] += $cost['max'];
            $total['currency'] = $cost['currency'];
        }
        $total['min'] = round($total['min'], 2);
        $total['max'] = round($total['max'], 2);

        return $total;
    }

    private function practicalRank(array $option): array
    {
        return [$option['combination_remaining'], ! $option['in_journey'], $option['preparation_steps'], $option['unresolved_choices'],
            $option['additional_id_steps'], $option['missing_prerequisites'], $option['dependency_depth'], -$option['covered_prerequisites']];
    }

    private function rankOptions(array $options): array
    {
        // Never invent an exchange rate to compare unlike currencies.
        $currencies = array_unique(array_filter(array_map(fn ($option) => $option['known_cost']['currency'] ?? null, $options)));
        $rank = fn ($option) => [! $option['already_owned'], ...$this->practicalRank($option),
            ! ($option['type'] === 'document' && in_array(mb_strtolower($option['name']), ['psa birth certificate', 'birth certificate'], true)),
            ! $option['researched'], $option['estimated_days'] ?? PHP_INT_MAX,
            ...(count($currencies) <= 1 ? [$option['known_cost'] === null, $option['known_cost']['max'] ?? 0] : []),
            ! $option['acquisition_flow_complete'], $option['name'], $option['type'], $option['id'], $option['way_id']];
        usort($options, fn ($a, $b) => $rank($a) <=> $rank($b));
        $shortlisted = [];
        foreach ($options as &$option) {
            $reasons = [];
            if ($option['uses_owned_documents']) $reasons[] = 'Uses documents you already have';
            if ($option['uses_roadmap_documents']) $reasons[] = 'Uses documents already in your Journey';
            if ($option['no_additional_id_required']) $reasons[] = 'No additional ID required';
            if (collect($options)->contains(fn ($other) => $other['preparation_steps'] > $option['preparation_steps'])) $reasons[] = 'Fewer preparation steps';
            $comparable = array_filter($options, fn ($other) => $this->practicalRank($other) === $this->practicalRank($option));
            if ($option['estimated_days'] !== null && collect($comparable)->contains(fn ($other) => $other['estimated_days'] !== null && $other['estimated_days'] > $option['estimated_days'])) $reasons[] = 'Shorter known processing time';
            if (count($currencies) <= 1 && $option['known_cost'] !== null && collect($comparable)->contains(fn ($other) => $other['known_cost'] !== null
                && $other['known_cost']['currency'] === $option['known_cost']['currency'] && $option['known_cost']['max'] < $other['known_cost']['min'])) $reasons[] = 'Lower known cost';
            if ($option['acquisition_flow_complete']) $reasons[] = 'Guided steps available';
            if (! $option['researched']) {
                $reasons = ['Details are incomplete. Check with the issuing agency.'];
            }
            $identity = $option['type'].':'.$option['id'];
            $option['recommended'] = $option['researched'] && count($shortlisted) < 3 && ! isset($shortlisted[$identity]);
            if ($option['recommended']) $shortlisted[$identity] = true;
            $option['recommendation_reasons'] = $reasons;
        }
        unset($option);

        return $options;
    }

    /** Estimates from current unresolved paths; counts distinct additional acquisitions. */
    private function metrics(string $key, array $catalog, array $ancestors = []): ?array
    {
        $seen = [];
        $depths = [];
        $walk = function (string $current, array $path) use (&$walk, &$seen, &$depths, $catalog): ?int {
            if (isset($path[$current]) || count($path) >= 128 || ! isset($catalog[$current])) {
                return null;
            }
            if (isset($depths[$current])) {
                return $depths[$current];
            }
            $path[$current] = true;
            $seen[$current] = true;
            $depth = 0;
            foreach ($catalog[$current]['prerequisites'] as $row) {
                if ($row['status'] !== 'missing' || ! in_array($row['type'], ['government_id', 'document'], true) || ($row['resolution'] ?? null) === 'reference_only') {
                    continue;
                }
                $child = $walk($row['type'].':'.$row['id'], $path);
                if ($child === null) {
                    return null;
                }
                $depth = max($depth, $child + 1);
            }

            return $depths[$current] = $depth;
        };
        $depth = $walk($key, $ancestors);
        if ($depth === null) {
            return null;
        }

        return [
            'missing_prerequisites' => count(array_filter($catalog[$key]['prerequisites'], fn ($row) => $row['status'] === 'missing')) + count(array_filter($catalog[$key]['pending'], fn ($row) => $row['kind'] === 'path')),
            'dependency_depth' => $depth, 'additional_steps' => max(0, count($seen) - 1),
            'processing_time' => $catalog[$key]['processing_time'] ?? null,
            'estimated_days' => $this->estimatedDays(array_keys($seen), $catalog),
            'ranking_is_estimate' => (bool) array_filter(array_keys($seen), fn ($node) => ! empty($catalog[$node]['pending'])),
        ];
    }
}
