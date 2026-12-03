<?php

use App\Models\ResidentJourney;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function sectionProgressGroup(int $required = 3, int $prepared = 3): array
{
    return ['type' => 'unresolved_requirement', 'id' => 1, 'kind' => 'requirement',
        'resolution_key' => 'government_id:1:set:1:group:1', 'owner_key' => 'government_id:1',
        'required_count' => $required, 'prepared_count' => $prepared,
        'preparation_status' => $required === $prepared ? 'satisfied' : 'pending', 'accepted_ways' => []];
}

function sectionProgressJourney(array $groups, array $additional = []): ResidentJourney
{
    return ResidentJourney::create(['user_id' => User::factory()->create()->id,
        'journey_key' => hash('sha256', uniqid()), 'plan' => [
            'journey_version' => 3, 'target_government_id_ids' => [1], 'target_document_ids' => [],
            'steps' => [...$additional, ['type' => 'government_id', 'id' => 1, 'selected' => true,
                'confirmed_preparation' => $groups,
                'application_steps' => array_map(fn ($id) => ['id' => $id, 'title' => 'Guide '.$id], range(1, 7))]],
        ]]);
}

function sectionProgressComplete(ResidentJourney $journey, string $identity): void
{
    DB::table('resident_journey_completions')->insert(['resident_journey_id' => $journey->id,
        'step_identity' => $identity, 'completed_at' => now()]);
}

it('gives complete preparation half the journey despite unequal child counts and persists undo', function () {
    $journey = sectionProgressJourney([sectionProgressGroup()]);
    expect($journey->present())->toMatchArray(['completed_steps' => 3, 'total_steps' => 11, 'progress_percentage' => 50, 'completed_at' => null]);
    sectionProgressComplete($journey, 'government_id:1:guide:1');
    expect($journey->fresh()->present()['progress_percentage'])->toBe(56);
    DB::table('resident_journey_completions')->where('resident_journey_id', $journey->id)->delete();
    expect($journey->fresh()->present()['progress_percentage'])->toBe(50);
    $plan = $journey->plan;
    $plan['steps'][0]['confirmed_preparation'][0] = sectionProgressGroup(3, 0);
    $journey->update(['plan' => $plan]);
    expect($journey->fresh()->present()['progress_percentage'])->toBe(0);
});

it('splits the weight between three major sections including an approved supporting application', function () {
    $journey = sectionProgressJourney([sectionProgressGroup()], [
        ['type' => 'government_id', 'id' => 2, 'confirmed_preparation' => [
            [...sectionProgressGroup(2, 0), 'owner_key' => 'government_id:2'],
        ]],
    ]);
    expect($journey->present()['progress_percentage'])->toBe(33);
    sectionProgressComplete($journey, 'government_id:2');
    // Its own two preparation tasks still belong inside its application section.
    expect($journey->present()['progress_percentage'])->toBe(44);
});

it('excludes inapplicable tasks and requires the receipt milestone for one hundred percent', function () {
    $journey = sectionProgressJourney([
        sectionProgressGroup(), [...sectionProgressGroup(2, 0), 'preparation_status' => 'not_applicable'],
    ]);
    foreach (range(1, 7) as $id) sectionProgressComplete($journey, 'government_id:1:guide:'.$id);
    expect($journey->present())->toMatchArray(['progress_percentage' => 94, 'total_steps' => 11, 'completed_at' => null]);
    sectionProgressComplete($journey, 'government_id:1');
    expect($journey->present()['progress_percentage'])->toBe(100);
    expect($journey->present()['completed_at'])->not->toBeNull();
});

it('uses only the application section when no preparation section exists', function () {
    $journey = sectionProgressJourney([]);
    sectionProgressComplete($journey, 'government_id:1:guide:1');
    expect($journey->present()['progress_percentage'])->toBe(13);
});
