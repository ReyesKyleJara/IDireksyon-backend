<?php

namespace App\Services;

use App\Models\GovernmentIdRequirementItem;

/** Read-only interpretation of the existing resident Requirements projection. */
class JourneyRequirements
{
    public static function usable(array $way): bool
    {
        return $way['required_count'] >= 1;
    }

    public static function itemKey(array $item): ?string
    {
        $type = $item['type'];
        $id = $item[$type.'_id'] ?? null;

        return in_array($type, ['government_id', 'document'], true) && $id
            ? $type.':'.$id : null;
    }

    /** Exact catalog names and acronyms for the identity credentials we support. */
    public static function isIdentityCredential(string $name, ?string $acronym): bool
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
        return in_array($name, [
            'national id', 'philsys national id', 'philippine national id',
            'philippine identification system (philsys national id)', 'philippine identification system',
            'philippine passport', 'philippine passport (dfa)', 'unified multi-purpose id (umid)',
            'unified multi-purpose identification (umid) card', 'umid card', 'postal id',
            'non-professional driver’s license', "non-professional driver's license",
            'professional driver’s license', "professional driver's license",
        ], true) || in_array(mb_strtolower(trim($acronym ?? '')), ['philsys', 'umid'], true);
    }

    /** Catalog categories used for government-issued ID and credential choices. */
    public static function isSuggestedIdentityCredential(string $name, ?string $acronym, ?string $category): bool
    {
        return self::isIdentityCredential($name, $acronym)
            || in_array(mb_strtolower(trim($category ?? '')), [
                'identity id', 'sector-specific id', 'driving credential',
                'travel document', 'professional credential', 'tax id',
            ], true);
    }

    /** Guided accepted evidence may be explicitly acquired even when excluded from automatic sequencing. */
    public static function suggestible(array $record): bool
    {
        return $record['guidance_mode'] === 'guided'
            && $record['application_availability'] === 'available';
    }

    public function resolve(string $owner, array $sets, array $owned, ?int $age, array $selections, array $catalog): array
    {
        $rows = [];
        $pending = [];
        $satisfied = [];
        if (! $sets) {
            return compact('rows', 'pending', 'satisfied');
        }

        $sets = array_values(array_filter($sets, fn ($set) => $this->audience($set, $age) !== false));
        $set = collect($sets)->firstWhere('id', $selections['paths'][$owner] ?? null);
        if (! $set && count($sets) === 1 && $this->audience($sets[0], $age) === true) {
            $set = $sets[0];
        }
        if (! $set) {
            $options = array_map(fn ($set) => [
                'set_id' => $set['id'],
                'name' => $set['display_label'].(filled($set['path_label'] ?? null) ? ' — '.$set['path_label'] : ''),
                'needs_review' => $this->audience($set, $age) === null,
            ], $sets);
            $pending[] = [
                'key' => $owner.':path', 'kind' => 'path', 'owner_key' => $owner,
                'name' => 'Choose application requirements for '.$catalog[$owner]['name'],
                'message' => $options ? 'Select the checklist that applies to you.' : 'Check the applicable requirements with the issuing office.',
                'suggestions' => $options,
            ];

            return compact('rows', 'pending', 'satisfied');
        }

        foreach ($set['groups'] as $group) {
            $key = $owner.':set:'.$set['id'].':group:'.$group['id'];
            $saved = $selections['groups'][$key] ?? [];
            $label = $group['title'] ?: (collect($group['ways'])->flatMap(fn ($way) => $way['items'])->pluck('name')->unique()->implode(' / ') ?: 'Requirement options');
            $applies = match ($group['condition_type']) {
                'always' => true,
                'below_18' => $age === null ? null : $age < 18,
                default => null,
            };
            $conditionNeedsReview = $applies === null;
            $applies ??= $saved['applies'] ?? null;
            $entry = [
                'key' => $key, 'kind' => 'requirement', 'owner_key' => $owner, 'set_id' => $set['id'], 'group_id' => $group['id'],
                'name' => $label, 'condition_label' => $group['condition_label'] ?? null,
                'condition_needs_review' => $conditionNeedsReview && $applies === null,
                'suggestions' => [], 'accepted_ways' => [], 'planned_dependencies' => [], 'confirmed_acquisitions' => [],
            ];
            if ($applies === false) {
                if ($conditionNeedsReview) {
                    $satisfied[] = [...$entry, 'preparation_status' => 'not_applicable'];
                }

                continue;
            }

            $remaining = null;
            $complete = false;
            $awaitingAcquisition = false;
            foreach ($group['ways'] as $way) {
                $selected = ($saved['way_id'] ?? null) === $way['id'];
                $qualified = $way['qualification_type'] !== 'none';
                $every = $way['qualification_scope'] !== 'at_least_one';
                $items = [];
                $confirmed = [];
                $eligible = [];
                $confirmedAcquisitions = [];
                foreach ($way['items'] as $item) {
                    $identity = self::itemKey($item);
                    $generic = $item['type'] === GovernmentIdRequirementItem::ANY_VALID_ID;
                    $alreadyOwned = $identity !== null && isset($owned[$identity]);
                    $plannedIdentity = $identity !== null && $selected && in_array($identity, $saved['items'] ?? [], true)
                        ? $identity : null;
                    $acquired = $plannedIdentity !== null && isset($selections['_completed_acquisitions'][$plannedIdentity]);
                    $canConfirm = $alreadyOwned || $acquired || in_array($item['type'], ['custom', GovernmentIdRequirementItem::ANY_VALID_ID], true);
                    $confirmationKey = 'item:'.$item['id'];
                    $confirmation = $saved['confirmed'][$confirmationKey] ?? null;
                    $evidence = $confirmation['identity'] ?? null;
                    $candidates = [];
                    if ($generic) {
                        foreach (array_intersect_key($catalog, $owned) as $candidate => $record) {
                            if ($candidate !== $owner && ($record['_identity_option'] ?? false)) {
                                $candidates[] = ['id' => $record['id'], 'name' => $record['name']];
                            }
                        }
                    }
                    $identityMatches = $generic && str_starts_with($evidence ?? '', 'government_id:')
                        ? collect($candidates)->contains(fn ($candidate) => 'government_id:'.$candidate['id'] === $evidence)
                        : $evidence === ($identity ?? $item['type']);
                    $attested = $identityMatches ? ($confirmation['qualified'] ?? null) : null;
                    $oldManual = $selected && in_array('manual:'.$item['id'], $saved['items'] ?? [], true);
                    if ($oldManual && ! $qualified && ! $generic && $item['type'] === 'custom') {
                        $attested ??= false;
                    }
                    $isConfirmed = $applies === true && $selected && $canConfirm && $attested !== null
                        && (! ($generic || ($qualified && $every)) || $attested);
                    if ($isConfirmed) {
                        $distinct = $identity ?? ($generic && $evidence !== 'any_valid_id' ? $evidence : null) ?? $confirmationKey;
                        $confirmed[$distinct] = ($confirmed[$distinct] ?? false) || $attested;
                        if ($acquired && ! $alreadyOwned) {
                            $confirmedAcquisitions[$identity] = $catalog[$identity];
                        }
                    }
                    $items[] = [
                        ...$item, 'item_id' => $item['id'], 'already_owned' => $alreadyOwned,
                        'inventory_candidates' => $candidates, 'planned_identity' => $plannedIdentity,
                        'can_confirm' => $applies === true && $canConfirm,
                        'confirmed' => $isConfirmed, 'requires_validity_confirmation' => $generic,
                        'meets_qualification' => $isConfirmed && $attested,
                    ];
                    if ($identity !== null) {
                        $eligible[$identity] = $item;
                    }
                    if ($generic && $way['required_count'] === 1) {
                        foreach ($catalog as $candidate => $record) {
                            if ($record['_identity_option'] ?? false) {
                                $eligible[$candidate] ??= $item;
                            }
                        }
                    }
                }

                $planned = [];
                $needed = max(0, $way['required_count'] - count($confirmed));
                if ($applies === true && $selected) {
                    foreach ($saved['items'] ?? [] as $identity) {
                        if (count($planned) >= $needed) {
                            break;
                        }
                        if (isset($eligible[$identity], $catalog[$identity]) && ! isset($confirmed[$identity]) && $identity !== $owner) {
                            $planned[$identity] = $catalog[$identity];
                        }
                    }
                }
                $missing = max(0, $needed - count($planned));
                $qualificationMet = ! $qualified || ($every ? ! $planned : in_array(true, $confirmed, true));
                $complete = $complete || ($applies === true && self::usable($way) && ! $needed && $qualificationMet);
                if ($planned || $confirmedAcquisitions) {
                    $entry['planned_dependencies'] = array_keys($planned + $confirmedAcquisitions);
                    $entry['confirmed_acquisitions'] = array_keys($confirmedAcquisitions);
                    foreach ($planned + $confirmedAcquisitions as $identity => $record) {
                        if (! isset($owned[$identity])) {
                            $rows[] = $this->linked($identity, $record['name']);
                        }
                    }
                    $requiresValidity = collect(array_keys($planned))->contains(fn ($identity) => $eligible[$identity]['type'] === GovernmentIdRequirementItem::ANY_VALID_ID);
                    $awaitingAcquisition = ! $missing && $qualificationMet && ! $requiresValidity
                        && ! array_intersect_key($planned, $owned);
                }
                $entry['accepted_ways'][] = [
                    'way_id' => $way['id'], 'required_count' => $way['required_count'],
                    'qualification_label' => $way['qualification_label'] ?? null,
                    'qualification_scope' => $way['qualification_scope'],
                    'items' => $items,
                ];
                $remaining = $remaining === null ? $missing : min($remaining, $missing);
                if ($applies !== true || ! $missing) {
                    continue;
                }
                foreach ($eligible as $identity => $item) {
                    if ($identity === $owner || isset($owned[$identity]) || isset($planned[$identity])
                        || ! isset($catalog[$identity]) || ! self::suggestible($catalog[$identity])) {
                        continue;
                    }
                    $record = $catalog[$identity];
                    $entry['suggestions'][] = [
                        'type' => $record['type'], 'id' => $record['id'], 'name' => $record['name'],
                        'way_id' => $way['id'], 'remaining_count' => $missing,
                    ];
                }
            }

            $rows[] = ['type' => 'requirement', 'id' => $group['id'], 'name' => $label,
                'status' => $complete ? 'satisfied' : 'missing', 'condition' => $entry['condition_label']];
            $entry['remaining_count'] = $awaitingAcquisition ? 0 : ($remaining ?? 1);
            if ($complete) {
                $entry['suggestions'] = [];
                $satisfied[] = [...$entry, 'preparation_status' => 'satisfied'];

                continue;
            }

            $entry['preparation_status'] = $awaitingAcquisition ? 'planned' : 'pending';
            $entry['message'] = match (true) {
                $entry['condition_needs_review'] => 'Confirm whether this requirement applies to you.',
                $awaitingAcquisition => 'Complete the planned acquisition to prepare this requirement.',
                default => 'Review the accepted items and confirm what you will use.',
            };
            $pending[] = $entry;
        }

        return compact('rows', 'pending', 'satisfied');
    }

    private function audience(array $set, ?int $age): ?bool
    {
        if ($set['applicant_type'] === 'all') {
            return true;
        }
        if ($set['applicant_type'] === 'custom') {
            return null;
        }
        if ($age === null) {
            return null;
        }

        return ($set['min_age'] === null || $age >= $set['min_age']) && ($set['max_age'] === null || $age <= $set['max_age']);
    }

    private function linked(string $key, string $name): array
    {
        [$type, $id] = explode(':', $key);
        return ['type' => $type, 'id' => (int) $id, 'name' => $name, 'status' => 'missing', 'condition' => null];
    }
}
