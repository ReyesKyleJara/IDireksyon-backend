<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\ResidentJourney;
use App\Models\User;
use App\Services\RoadmapPlanner;

/** Passport is data here: the engine has no Passport rule. Uses the repo's research file. */
function passportCatalog(): GovernmentId
{
    test()->artisan('idireksyon:import-passport', ['--apply' => true])->assertSuccessful();
    // The CMS setting staff would apply to these procedural records.
    Document::whereIn('name', ['DFA Appointment Confirmation', 'Passport Application Form', 'Passport Payment Receipt', 'Passport Data Page Photocopy'])
        ->update(['guidance_mode' => 'informational_only']);
    GovernmentId::where('name', 'PhilSys National ID')->update(['application_process' => 'Documented steps']);
    Document::where('name', 'PSA Birth Certificate')->update(['application_process' => 'Documented steps']);

    return GovernmentId::where('name', 'Philippine Passport (ePassport)')->firstOrFail();
}

function passportPlan(User $resident, GovernmentId $passport, string $application = 'new', string $applicant = 'adult'): array
{
    $planner = app(RoadmapPlanner::class);
    $set = $passport->requirementSets()->where('application_type', $application)->where('applicant_type', $applicant)->firstOrFail();
    $planner->build($resident, [$passport->id], [], ['key' => 'government_id:'.$passport->id.':path', 'set_id' => $set->id]);

    return $planner->build($resident, [$passport->id]);
}

function passportAdult(): User
{
    return User::factory()->create(['date_of_birth' => '1995-05-05']);
}

function passportRows(array $plan): array
{
    return collect($plan['steps'])->last()['prerequisites'];
}

it('asks an adult with empty Inventory to choose a checklist and offers only applicable paths', function () {
    $passport = passportCatalog();
    $names = fn ($user) => array_column(collect(app(RoadmapPlanner::class)->build($user, [$passport->id])['steps'])->firstWhere('kind', 'path')['suggestions'], 'name');

    expect($names(passportAdult()))->toBe(['Adult • First-Time Application', 'Adult • Renewal', 'All Applicants • Replacement'])
        ->and($names(User::factory()->create(['date_of_birth' => now()->subYears(14)->format('Y-m-d')])))->toBe(['Minor • First-Time Application', 'All Applicants • Replacement']);
});

it('shows first-time adult evidence without adding procedural applications', function () {
    $passport = passportCatalog();
    $steps = collect(passportPlan(passportAdult(), $passport)['steps']);
    $identity = $steps->firstWhere('name', 'Proof of identity — choose one accepted item');
    $names = collect($identity['accepted_ways'])->flatMap(fn ($way) => $way['items'])->pluck('name');

    expect($names->count())->toBeGreaterThan(10)
        ->and($identity['remaining_count'])->toBe(1)
        ->and($steps->where('type', 'document')->count())->toBe(0)
        ->and($steps->firstWhere('name', 'Confirmed appointment')['suggestions'])->toBe([])
        ->and($steps->firstWhere('name', 'Personal appearance')['kind'])->toBe('requirement');
});

it('shows owned PSA and accepted identity while requiring separate confirmation', function () {
    $passport = passportCatalog();
    $resident = passportAdult();
    $resident->ownedDocuments()->attach(Document::where('name', 'PSA Birth Certificate')->first());
    $resident->ownedGovernmentIds()->attach(GovernmentId::where('name', 'PhilSys National ID')->first());
    $steps = collect(passportPlan($resident, $passport)['steps']);
    $birth = $steps->firstWhere('name', 'Proof of citizenship');
    $identity = $steps->firstWhere('name', 'Proof of identity — choose one accepted item');
    $owned = fn ($group) => collect($group['accepted_ways'])->flatMap(fn ($way) => $way['items'])->where('already_owned', true);

    expect($owned($birth)->pluck('name')->all())->toBe(['PSA Birth Certificate'])
        ->and($owned($identity)->first()['confirmed'])->toBeFalse()
        ->and($owned($identity)->first()['can_confirm'])->toBeTrue()
        ->and($steps->where('type', 'document')->count())->toBe(0);
});

it('updates the available Inventory confirmations without removing accepted CMS items', function () {
    $passport = passportCatalog();
    $resident = passportAdult();
    $resident->ownedGovernmentIds()->attach([
        GovernmentId::where('name', 'PhilSys National ID')->first()->id,
        GovernmentId::where('name', 'UMID')->first()->id,
    ]);
    $accepted = fn ($plan) => collect(collect($plan['steps'])->firstWhere('name', 'Proof of identity — choose one accepted item')['accepted_ways'])
        ->flatMap(fn ($way) => $way['items']);
    $before = $accepted(passportPlan($resident, $passport));
    expect($before->where('already_owned', true)->count())->toBe(2);

    $resident->ownedGovernmentIds()->detach();
    $after = $accepted(app(RoadmapPlanner::class)->build($resident, [$passport->id]));
    expect($after->where('already_owned', true)->count())->toBe(0)
        ->and($after->pluck('item_id')->all())->toBe($before->pluck('item_id')->all());
});

it('requires explicit review of late-registration evidence', function () {
    $passport = passportCatalog();
    $resident = passportAdult();
    $resident->ownedGovernmentIds()->attach(GovernmentId::where('name', 'PhilSys National ID')->first());
    $steps = collect(passportPlan($resident, $passport)['steps']);
    $late = $steps->firstWhere('name', 'Additional evidence for late birth registration');

    expect($late['condition_needs_review'])->toBeTrue()
        ->and($late['suggestions'])->toBe([]);
});

it('uses each applicant path without carrying identity or adult rules across', function () {
    $passport = passportCatalog();
    $renewal = passportPlan(passportAdult(), $passport, 'renewal', 'adult');
    $replacement = passportPlan(passportAdult(), $passport, 'replacement', 'all');
    $minor = passportPlan(User::factory()->create(['date_of_birth' => now()->subYears(14)->format('Y-m-d')]), $passport, 'new', 'minor');

    expect(array_column(passportRows($renewal), 'name'))->toContain('Confirmed renewal appointment')
        ->not->toContain('Proof of identity — choose one accepted item')
        ->and(collect($replacement['steps'])->where('kind', 'requirement')->every('condition_needs_review'))->toBeTrue()
        ->and(collect($minor['steps'])->where('type', 'document')->count())->toBe(0)
        ->and(array_column(passportRows($minor), 'name'))->toContain('Minor’s birth certificate');
});

it('lets a resident correct the wrong application path on a saved Roadmap', function () {
    $passport = passportCatalog();
    $resident = passportAdult();
    $renewal = passportPlan($resident, $passport, 'renewal', 'adult');
    foreach ($renewal['steps'] as $step) {
        if ($step['condition_needs_review'] ?? false) {
            app(RoadmapPlanner::class)->build($resident, [$passport->id], [], [
                'key' => $step['resolution_key'], 'applies' => false,
            ]);
        } elseif (($step['decision_reason'] ?? null) === 'required_copy') {
            foreach ($step['preparation_items'] as $item) {
                if ($item['requestable_copy']) {
                    app(RoadmapPlanner::class)->build($resident, [$passport->id], [], [
                        'key' => $step['resolution_key'], 'way_id' => $step['selected_way_id'],
                        'item_id' => $item['item_id'], 'has_required_copy' => false,
                    ]);
                }
            }
        }
    }

    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$passport->id]])->assertCreated()->json('data');
    expect(array_column($journey['plan']['saved_choices'], 'selected'))->toContain('Adult • Renewal');

    $data = $this->putJson('/api/auth/journeys/'.$journey['id'].'/resolution', ['resolution' => ['key' => 'government_id:'.$passport->id.':path', 'reset' => true]])
        ->assertOk()->json('data');

    expect($data['plan']['saved_choices'])->toBe([])
        ->and(collect($data['plan']['steps'])->firstWhere('kind', 'path')['suggestions'])->toHaveCount(3)
        ->and(ResidentJourney::find($journey['id'])->plan['saved_choices'])->toBe([]);
});
