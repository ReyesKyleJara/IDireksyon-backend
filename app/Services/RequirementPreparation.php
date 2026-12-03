<?php

namespace App\Services;

use App\Models\ResidentJourney;
use App\Models\GovernmentIdRequirementItem;
use App\Models\DocumentRequirementItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Shared application preparation and explicit ownership of linked requirements. */
class RequirementPreparation
{
    public static function table(string $type): string
    {
        return $type === 'document' ? 'resident_document_preparations' : 'resident_id_preparations';
    }

    public function forResident(User $resident, bool $includeInventory = false): array
    {
        $result = [];
        $ownedIds = $resident->ownedGovernmentIds()->pluck('government_ids.id');
        $ownedDocuments = $resident->ownedDocuments()->pluck('documents.id');
        foreach (['government_id', 'document'] as $type) {
            $model = $type === 'document' ? DocumentRequirementItem::class : GovernmentIdRequirementItem::class;
            $inferred = ! $includeInventory ? [] : $model::query()->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('type', 'government_id')->whereIn('government_id_id', $ownedIds))
                ->orWhere(fn ($query) => $query->where('type', 'document')->whereIn('document_id', $ownedDocuments)))
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => true])->all();
            $saved = DB::table(self::table($type))->where('user_id', $resident->id)
                ->pluck('prepared', 'requirement_item_id')->map(fn ($value) => (bool) $value)->all();
            // Explicit unchecked choices override the Inventory default.
            $result[$type] = array_replace($inferred, $saved);
        }

        return $result;
    }

    public function save(User $resident, string $type, int $itemId, bool $prepared): void
    {
        DB::table(self::table($type))->upsert([[
            'user_id' => $resident->id, 'requirement_item_id' => $itemId,
            'prepared' => $prepared, 'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id', 'requirement_item_id'], ['prepared', 'updated_at']);
    }

    public function addToInventory(User $resident, GovernmentIdRequirementItem $item): bool
    {
        $relation = match ($item->type) {
            'government_id' => $item->government_id_id ? $resident->ownedGovernmentIds() : null,
            'document' => $item->document_id ? $resident->ownedDocuments() : null,
            default => null,
        };
        if ($relation === null) return false;
        $id = $item->type === 'document' ? $item->document_id : $item->government_id_id;

        return count($relation->syncWithoutDetaching([$id])['attached']) > 0;
    }

    public function refreshJourneys(User $resident, ?string $owner = null): void
    {
        foreach (ResidentJourney::where('user_id', $resident->id)->orderBy('id')->lockForUpdate()->get() as $journey) {
            if ($owner !== null && ! collect($journey->plan['steps'] ?? [])->contains(
                fn ($step) => ($step['owner_key'] ?? ResidentJourney::identity($step)) === $owner
            )) {
                continue;
            }
            $plan = app(RoadmapPlanner::class)->build($resident,
                $journey->plan['target_government_id_ids'] ?? [], $journey->plan['target_document_ids'] ?? []);
            // Sync preparation without losing recorded acquisitions or replacing
            // the guide against which the resident's progress was saved.
            $previous = collect($journey->plan['steps'])->whereIn('type', ['government_id', 'document'])
                ->keyBy(fn ($step) => ResidentJourney::identity($step));
            $completed = DB::table('resident_journey_completions')->where('resident_journey_id', $journey->id)
                ->pluck('step_identity')->all();
            foreach ($plan['steps'] as &$step) {
                $old = $previous->get(ResidentJourney::identity($step));
                if (! $old || ($old['already_owned'] ?? false)) {
                    continue;
                }
                if (collect($completed)->contains(fn ($key) => $key === ResidentJourney::identity($step)
                    || str_starts_with($key, ResidentJourney::identity($step).':guide:'))) {
                    $step['already_owned'] = false;
                }
                foreach (['application_steps', 'journey_path'] as $field) {
                    if (array_key_exists($field, $old)) {
                        $step[$field] = $old[$field];
                    }
                }
            }
            unset($step);
            $identities = array_map(ResidentJourney::identity(...), $plan['steps']);
            foreach ($previous as $identity => $step) {
                if (! in_array($identity, $identities, true) && collect($completed)->contains(
                    fn ($key) => $key === $identity || str_starts_with($key, $identity.':guide:')
                )) {
                    array_unshift($plan['steps'], $step);
                }
            }
            $journey->update(['plan' => $plan]);
        }
    }
}
