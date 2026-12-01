<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;
use App\Services\CatalogPrerequisites;
use App\Services\RoadmapPlanner;
use Illuminate\Support\Facades\DB;

function journeySet($owner, array $data = [])
{
    return $owner->requirementSets()->create([...['application_type' => 'new', 'applicant_type' => 'all'], ...$data]);
}

function journeyGroup($set, array $ways, array $data = [])
{
    $group = $set->groups()->create([...['rule' => 'all', 'title' => 'Accepted evidence'], ...$data]);
    foreach ($ways as $spec) {
        $way = $group->ways()->create(['required_count' => $spec['count'] ?? 1, 'qualification_type' => $spec['qualification'] ?? 'none', 'qualification_scope' => $spec['scope'] ?? 'every']);
        foreach ($spec['items'] as $item) {
            $link = is_string($item) ? ['type' => 'custom', 'custom_name' => $item]
                : ($item instanceof Document ? ['type' => 'document', 'document_id' => $item->id] : ['type' => 'government_id', 'government_id_id' => $item->id]);
            $saved = $group->items()->make($link);
            $saved->requirement_way_id = $way->id;
            $saved->save();
        }
    }

    return $group;
}

function journeyPending(array $plan): array
{
    return array_values(array_filter($plan['steps'], fn ($step) => $step['type'] === 'unresolved_requirement'));
}

function journeyChoose(array $step, array $option): array
{
    return ['key' => $step['resolution_key'], ...array_intersect_key($option, array_flip(['type', 'id', 'way_id', 'set_id']))];
}

function journeyItem(array $step, string $name, int $wayIndex = 0, array $attributes = []): array
{
    $way = $step['accepted_ways'][$wayIndex];
    $item = collect($way['items'])->firstWhere('name', $name);

    return ['key' => $step['resolution_key'], 'item_id' => $item['item_id'], 'way_id' => $way['way_id'], ...$attributes];
}

function journeyApplications(array $plan): array
{
    return collect($plan['steps'])->whereIn('type', ['document', 'government_id'])->pluck('name')->all();
}

it('offers excluded guided accepted evidence only for explicit acquisition and keeps informational evidence usable from Inventory', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $guided = GovernmentId::create(['name' => 'Guided credential', 'include_in_smart_sequencing' => false]);
    $reference = GovernmentId::create(['name' => 'Reference credential', 'guidance_mode' => 'informational_only']);
    $unavailable = GovernmentId::create(['name' => 'Unavailable credential', 'application_availability' => 'temporarily_unavailable']);
    journeyGroup(journeySet($target), [['items' => [$guided, $reference, $unavailable]]]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    expect(array_column($pending['suggestions'], 'name'))->toBe(['Guided credential'])
        ->and($pending['accepted_ways'][0]['items'])->toHaveCount(3);
    $plan = $planner->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][0]));
    expect(journeyApplications($plan))->toBe(['Guided credential', 'Target'])
        ->and($resident->ownedGovernmentIds()->count())->toBe(0);
    $resident->ownedGovernmentIds()->attach($reference);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    $plan = $planner->build($resident, [$target->id], [], journeyItem($pending, 'Reference credential'));
    expect(journeyPending($plan))->toBe([])
        ->and(journeyApplications($plan))->toBe(['Target']);
});

it('preserves all accepted items and combinations alongside guided suggestions', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $guided = GovernmentId::create(['name' => 'Guided ID']);
    $reference = GovernmentId::create(['name' => 'Reference ID', 'guidance_mode' => 'informational_only']);
    $birth = Document::create(['name' => 'Birth Certificate']);
    $unavailable = GovernmentId::create(['name' => 'Unavailable ID', 'application_availability' => 'temporarily_unavailable']);
    $extras = array_map(fn ($number) => 'Accepted item '.$number, range(1, 14));
    journeyGroup(journeySet($target), [
        ['items' => [$guided, $reference, 'School ID', $unavailable, ...$extras]],
        ['count' => 2, 'items' => [$birth, 'Other proof']],
    ]);

    $pending = journeyPending(app(RoadmapPlanner::class)->build($resident, [$target->id]))[0];
    expect($pending['accepted_ways'])->toHaveCount(2)
        ->and(array_column($pending['accepted_ways'][0]['items'], 'name'))->toBe(['Guided ID', 'Reference ID', 'School ID', 'Unavailable ID', ...$extras])
        ->and($pending['accepted_ways'][0]['items'])->toHaveCount(18)
        ->and(array_column($pending['suggestions'], 'name'))->not->toContain('Unavailable ID', 'Reference ID')
        ->and($pending['accepted_ways'][1]['required_count'])->toBe(2)
        ->and(array_column($pending['accepted_ways'][1]['items'], 'name'))->toBe(['Birth Certificate', 'Other proof']);
});

it('includes satisfied and custom requirements in the target checklist', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $birth = Document::create(['name' => 'Birth Certificate']);
    $resident->ownedDocuments()->attach($birth);
    $set = journeySet($target);
    journeyGroup($set, [['items' => [$birth]]], ['title' => 'Birth Certificate']);
    journeyGroup($set, [['items' => ['School ID']]], ['title' => 'School ID']);

    $plan = app(RoadmapPlanner::class)->build($resident, [$target->id]);
    $targetStep = collect($plan['steps'])->first(fn ($step) => $step['type'] === 'government_id' && $step['id'] === $target->id);
    $groups = $targetStep['requirements_checklist'][0]['groups'];
    expect(array_column($groups, 'title'))->toBe(['Birth Certificate', 'School ID'])
        ->and($groups[0]['ways'][0]['items'][0]['name'])->toBe('Birth Certificate')
        ->and($groups[1]['ways'][0]['items'][0]['name'])->toBe('School ID');
});

it('confirms an accepted custom item for this journey without changing inventory', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Passport']);
    $guided = GovernmentId::create(['name' => 'Guided ID']);
    journeyGroup(journeySet($target), [['items' => [$guided, 'School ID']]]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    $way = $pending['accepted_ways'][0];
    $school = collect($way['items'])->firstWhere('name', 'School ID');
    $choice = ['key' => $pending['resolution_key'], 'type' => 'manual', 'id' => $school['item_id'], 'way_id' => $way['way_id']];
    $plan = $planner->build($resident, [$target->id], [], $choice);
    expect(journeyPending($plan))->toBe([])
        ->and($plan['saved_choices'][0]['selected'])->toBe('School ID')
        ->and($resident->ownedGovernmentIds()->count())->toBe(0)
        ->and($planner->build($resident, [$target->id])['saved_choices'][0]['selected'])->toBe('School ID');
});

it('requires a choice for a sole CMS-linked dependency for either target type', function ($model) {
    $resident = User::factory()->create();
    $target = $model::create(['name' => 'Arbitrary target']);
    $document = Document::create(['name' => 'Evidence']);
    journeyGroup(journeySet($target), [['items' => [$document]]]);
    $ids = $target instanceof GovernmentId ? [$target->id] : [];
    $docs = $target instanceof Document ? [$target->id] : [];
    $planner = app(RoadmapPlanner::class);
    $plan = $planner->build($resident, $ids, $docs);
    $pending = journeyPending($plan)[0];
    expect(journeyApplications($plan))->toBe(['Arbitrary target']);
    $chosen = $planner->build($resident, $ids, $docs, journeyChoose($pending, $pending['suggestions'][0]));
    expect(journeyApplications($chosen))->toBe(['Evidence', 'Arbitrary target'])
        ->and(journeyPending($chosen)[0]['preparation_status'])->toBe('planned');
})->with([[GovernmentId::class], [Document::class]]);

it('validates saved preparation and preserves Inventory and CMS content', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Travel credential']);
    $reference = GovernmentId::create(['name' => 'Unavailable reference', 'guidance_mode' => 'informational_only', 'application_availability' => 'temporarily_unavailable']);
    $other = GovernmentId::create(['name' => 'Unrelated credential']);
    journeyGroup(journeySet($target), [['items' => [$reference, 'School ID']]], ['title' => 'Proof of identity']);
    $resident->ownedGovernmentIds()->attach($reference);
    $snapshot = DB::table('government_id_requirement_items')->get()->toJson();
    $payload = ['target_government_id_ids' => [$target->id]];
    $this->actingAs($resident);
    $saved = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    $pending = journeyPending($saved['plan'])[0];
    $url = '/api/auth/journeys/'.$saved['id'];
    expect($pending['suggestions'])->toBe([])
        ->and($pending['accepted_ways'][0]['items'][0]['already_owned'])->toBeTrue()
        ->and($saved['progress_percentage'])->toBe(0);

    $choice = journeyItem($pending, 'Unavailable reference');
    $this->putJson($url.'/resolution', ['resolution' => [...$choice, 'evidence_id' => $other->id]])->assertUnprocessable();
    $completed = $this->putJson($url.'/resolution', ['resolution' => $choice])->assertOk()->json('data');
    expect(journeyPending($completed['plan']))->toBe([])
        ->and($completed['progress_percentage'])->toBe(50)
        ->and($this->getJson('/api/auth/journeys')->assertOk()->json('data.0'))->toBe($completed);
    $this->postJson('/api/auth/roadmap-plan', [...$payload, 'start_fresh' => true])->assertOk();
    $undone = $this->putJson($url.'/resolution', ['resolution' => [...$choice, 'unconfirm' => true]])->assertOk()->json('data');
    expect(journeyPending($undone['plan']))->toHaveCount(1)
        ->and($undone['progress_percentage'])->toBe(0)
        ->and($resident->ownedGovernmentIds()->pluck('government_ids.id')->all())->toBe([$reference->id])
        ->and(DB::table('government_id_requirement_items')->get()->toJson())->toBe($snapshot)
        ->and(DB::table('resident_id_preparations')->count())->toBe(0);
});


it('counts distinct confirmed items within one OR way and requires its qualification scope', function () {
    $resident = User::factory()->create();
    $target = Document::create(['name' => 'Target']);
    $a = GovernmentId::create(['name' => 'A']);
    $b = GovernmentId::create(['name' => 'B']);
    $c = Document::create(['name' => 'C']);
    $resident->ownedGovernmentIds()->attach([$a->id, $b->id]);
    $resident->ownedDocuments()->attach($c);
    journeyGroup(journeySet($target), [
        ['count' => 2, 'items' => [$a, $a, $b], 'qualification' => 'photo_signature', 'scope' => 'at_least_one'],
        ['count' => 2, 'items' => [$c, 'Other evidence']],
    ]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [], [$target->id]))[0];
    $first = journeyItem($pending, 'A', attributes: ['qualifies' => false]);
    $plan = $planner->build($resident, [], [$target->id], $first);
    $pending = journeyPending($plan)[0];
    $duplicate = $pending['accepted_ways'][0]['items'][1]['item_id'];
    $plan = $planner->build($resident, [], [$target->id], [...$first, 'item_id' => $duplicate]);
    expect(journeyPending($plan)[0]['remaining_count'])->toBe(1);
    $plan = $planner->build($resident, [], [$target->id], journeyItem(journeyPending($plan)[0], 'C', 1));
    expect(journeyPending($plan))->toHaveCount(1);
    $plan = $planner->build($resident, [], [$target->id], $first);
    $second = journeyItem(journeyPending($plan)[0], 'B', attributes: ['qualifies' => false]);
    $plan = $planner->build($resident, [], [$target->id], $second);
    expect(journeyPending($plan))->toHaveCount(1);
    $plan = $planner->build($resident, [], [$target->id], [...$second, 'qualifies' => true]);
    expect(journeyPending($plan))->toBe([]);
});


it('keeps a Choose N placeholder until enough options are selected from one way', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Choose two target']);
    $options = collect(['A', 'B', 'C'])->map(fn ($name) => GovernmentId::create(['name' => $name]));
    journeyGroup(journeySet($target), [['count' => 2, 'items' => $options->all()]]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    $plan = $planner->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][0]));
    expect(journeyPending($plan)[0]['remaining_count'])->toBe(1)->and(array_column($plan['steps'], 'name'))->toBe(['A', 'Accepted evidence', 'Choose two target']);
    $pending = journeyPending($plan)[0];
    $plan = $planner->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][0]));
    expect(journeyPending($plan)[0]['preparation_status'])->toBe('planned')
        ->and(journeyApplications($plan))->toBe(['A', 'B', 'Choose two target']);
});

it('requires and persists a request path without merging alternative checklists', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $a = Document::create(['name' => 'First-time evidence']);
    $b = Document::create(['name' => 'Renewal evidence']);
    $first = journeySet($target);
    $renewal = journeySet($target, ['application_type' => 'renewal']);
    journeyGroup($first, [['items' => [$a]]]);
    journeyGroup($renewal, [['items' => [$b]]]);
    $planner = app(RoadmapPlanner::class);
    $plan = $planner->build($resident, [$target->id]);
    $pending = journeyPending($plan)[0];
    expect($pending['kind'])->toBe('path')->and($pending['suggestions'])->toHaveCount(2);
    $plan = $planner->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][1]));
    expect(array_column(journeyPending($plan)[0]['accepted_ways'][0]['items'], 'name'))->toBe(['Renewal evidence']);
    expect($planner->build($resident, [$target->id]))->toBe($plan);
    $renewal->groups()->delete();
    $renewal->delete();
    expect(array_column(journeyPending($planner->build($resident, [$target->id]))[0]['accepted_ways'][0]['items'], 'name'))->toBe(['First-time evidence']);
});

it('uses verifiable age conditions and leaves unknown conditions qualifications and custom items manual', function () {
    $resident = User::factory()->create(['date_of_birth' => now()->subYears(20)->format('Y-m-d')]);
    $target = GovernmentId::create(['name' => 'Target']);
    $adult = journeySet($target, ['applicant_type' => 'adult']);
    $minor = journeySet($target, ['applicant_type' => 'minor']);
    $evidence = Document::create(['name' => 'Age evidence']);
    journeyGroup($minor, [['items' => [$evidence]]]);
    journeyGroup($adult, [['items' => [$evidence]]], ['condition_type' => 'below_18']);
    journeyGroup($adult, [['items' => [$evidence]]], ['condition_type' => 'custom', 'condition_custom' => 'If applicable']);
    journeyGroup($adult, [['qualification' => 'unexpired', 'items' => [$evidence]]]);
    journeyGroup($adult, [['items' => ['Printed form']]]);
    $resident->ownedDocuments()->attach($evidence);
    $plan = app(RoadmapPlanner::class)->build($resident, [$target->id]);
    $pending = journeyPending($plan);
    expect($pending)->toHaveCount(3)
        ->and($pending[0]['condition_needs_review'])->toBeTrue()
        ->and($pending[1]['accepted_ways'][0]['qualification_label'])->toContain('valid')
        ->and($pending[2]['accepted_ways'][0]['items'][0]['can_confirm'])->toBeTrue();
    $unknown = User::factory()->create(['date_of_birth' => null]);
    expect(journeyPending(app(RoadmapPlanner::class)->build($unknown, [$target->id]))[0]['kind'])->toBe('path');
});

it('ranks actual accepted options by missing prerequisites depth and distinct additional steps and excludes cycles', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $simple = GovernmentId::create(['name' => 'Z simple']);
    $shallow = GovernmentId::create(['name' => 'B shallow']);
    $deep = GovernmentId::create(['name' => 'A deep']);
    $wide = GovernmentId::create(['name' => 'A wide']);
    $cycle = GovernmentId::create(['name' => 'Cycle']);
    $a = Document::create(['name' => 'Dependency A']);
    $b = Document::create(['name' => 'Dependency B']);
    $c = Document::create(['name' => 'Dependency C']);
    app(CatalogPrerequisites::class)->save($shallow, [['type' => 'document', 'document_id' => $a->id]]);
    app(CatalogPrerequisites::class)->save($deep, [['type' => 'document', 'document_id' => $b->id]]);
    app(CatalogPrerequisites::class)->save($b, [['type' => 'document', 'document_id' => $c->id]]);
    app(CatalogPrerequisites::class)->save($wide, [['type' => 'document', 'document_id' => $a->id], ['type' => 'document', 'document_id' => $c->id]]);
    app(CatalogPrerequisites::class)->save($cycle, [['type' => 'government_id', 'government_id_id' => $target->id]]);
    journeyGroup(journeySet($target), [['items' => [$cycle, $deep, $wide, $shallow, $simple]]]);
    $pending = journeyPending(app(RoadmapPlanner::class)->build($resident, [$target->id]))[0];
    expect(array_column($pending['suggestions'], 'name'))->toBe(['Z simple', 'B shallow', 'A deep', 'A wide']);
    $chosen = app(RoadmapPlanner::class)->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][2]));
    expect(journeyApplications($chosen))->toBe(['Dependency C', 'Dependency B', 'A deep', 'Target']);
});

it('does not infer any Passport dependency without structured links', function () {
    $passport = GovernmentId::forceCreate(['id' => 55, 'name' => 'Philippine Passport']);
    Document::forceCreate(['id' => 28, 'name' => 'PSA Birth Certificate']);
    $plan = app(RoadmapPlanner::class)->build(User::factory()->create(), [$passport->id]);
    expect(array_column($plan['steps'], 'name'))->toBe(['Philippine Passport']);
});

it('keeps saved request methods informational without requiring a roadmap path', function () {
    $resident = User::factory()->create();
    $target = Document::create(['name' => 'Target document']);
    journeySet($target, ['request_channel' => ['label' => 'Online channel']]);
    journeySet($target, ['request_channel' => ['label' => 'Outlet channel']]);
    $plan = app(RoadmapPlanner::class)->build($resident, [], [$target->id]);
    expect(journeyPending($plan))->toBe([])->and(array_column($plan['steps'], 'name'))->toBe(['Target document']);
    $this->getJson('/api/documents/'.$target->id)->assertOk()
        ->assertJsonPath('data.request_paths.0.label', 'Online channel')
        ->assertJsonPath('data.request_paths.1.label', 'Outlet channel');
});

it('does not retain extra acquisitions when the CMS reduces the current Choose N count', function () {
    $resident = User::factory()->create();
    $target = Document::create(['name' => 'Target']);
    $items = collect(['A', 'B', 'C'])->map(fn ($name) => GovernmentId::create(['name' => $name]));
    $group = journeyGroup(journeySet($target), [['count' => 2, 'items' => $items->all()]]);
    $planner = app(RoadmapPlanner::class);
    $plan = $planner->build($resident, [], [$target->id]);
    for ($i = 0; $i < 2; $i++) {
        $pending = journeyPending($plan)[0];
        $plan = $planner->build($resident, [], [$target->id], journeyChoose($pending, $pending['suggestions'][0]));
    }
    $group->ways()->sole()->update(['required_count' => 1]);
    expect(journeyApplications($planner->build($resident, [], [$target->id])))->toBe(['A', 'Target']);
});

it('breaks ranking ties by additional distinct acquisitions after missing count and depth', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $smaller = GovernmentId::create(['name' => 'Z smaller']);
    $larger = GovernmentId::create(['name' => 'A larger']);
    $one = Document::create(['name' => 'One']);
    $two = Document::create(['name' => 'Two']);
    $three = Document::create(['name' => 'Three']);
    $four = Document::create(['name' => 'Four']);
    $link = fn ($document) => ['type' => 'document', 'document_id' => $document->id];
    app(CatalogPrerequisites::class)->save($smaller, [$link($one)]);
    app(CatalogPrerequisites::class)->save($larger, [$link($two)]);
    app(CatalogPrerequisites::class)->save($one, [$link($three)]);
    app(CatalogPrerequisites::class)->save($two, [$link($three), $link($four)]);
    journeyGroup(journeySet($target), [['items' => [$larger, $smaller]]]);
    $suggestions = journeyPending(app(RoadmapPlanner::class)->build($resident, [$target->id]))[0]['suggestions'];
    expect(array_column($suggestions, 'name'))->toBe(['Z smaller', 'A larger'])
        ->and(array_column($suggestions, 'dependency_depth'))->toBe([2, 2])
        ->and(array_column($suggestions, 'additional_steps'))->toBe([2, 3]);
});

it('supports older direct-group Choose 1 items and persists a selection with no way ID', function () {
    $resident = User::factory()->create();
    $target = Document::create(['name' => 'Older target']);
    $group = journeySet($target)->groups()->create(['rule' => 'choose_one', 'title' => 'Legacy accepted IDs']);
    foreach (['A', 'B'] as $name) {
        $option = GovernmentId::create(['name' => $name]);
        $group->items()->create(['type' => 'government_id', 'government_id_id' => $option->id]);
    }
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [], [$target->id]))[0];
    expect($pending['suggestions'][0]['way_id'])->toBeNull();
    $this->actingAs($resident)->postJson('/api/auth/roadmap-plan', [
        'target_document_ids' => [$target->id], 'resolution' => journeyChoose($pending, $pending['suggestions'][0]),
    ])->assertOk()->assertJsonPath('data.steps.0.name', 'A');
    expect(journeyApplications($planner->build($resident, [], [$target->id])))->toBe(['A', 'Older target']);
});

// Shaped like the live catalog, where these three accept each other as alternatives.
function mutualAlternativesCatalog(): array
{
    $psa = Document::create(['name' => 'PSA Birth Certificate']);
    $sss = GovernmentId::create(['name' => 'MySSS Card', 'processing_time' => '2–4 weeks']);
    $passport = GovernmentId::create(['name' => 'Philippine Passport', 'processing_time' => '10–12 working days']);
    $philsys = GovernmentId::create(['name' => 'PhilSys National ID', 'processing_time' => 'Varies']);
    $postal = GovernmentId::create(['name' => 'Postal ID', 'processing_time' => 'Varies']);
    $set = journeySet($passport);
    journeyGroup($set, [['items' => [$psa]]], ['title' => null]);
    journeyGroup($set, [['items' => [$philsys, $postal, $sss]]], ['title' => 'Valid ID']);
    journeyGroup(journeySet($philsys), [['items' => [$psa]], ['items' => [$passport]], ['items' => [$postal]]], ['title' => 'Proof of Identity']);
    journeyGroup(journeySet($postal), [['items' => [$psa, $passport, $philsys]]], ['title' => 'Proof of Identity']);

    return compact('psa', 'sss', 'passport', 'philsys', 'postal');
}

it('offers shared evidence without adding it before an explicit choice', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $planner = app(RoadmapPlanner::class);
    $targets = [$c['postal']->id, $c['passport']->id, $c['philsys']->id];
    $plan = $planner->build($resident, $targets);
    expect(journeyApplications($plan))->not->toContain('PSA Birth Certificate');
    $pending = collect(journeyPending($plan))->firstWhere('name', 'PSA Birth Certificate');
    $chosen = $planner->build($resident, $targets, [], journeyChoose($pending, $pending['suggestions'][0]));
    expect(array_count_values(journeyApplications($chosen))['PSA Birth Certificate'])->toBe(1);
    $shared = collect(journeyPending($chosen))
        ->firstWhere('owner_key', 'government_id:'.$c['postal']->id);
    expect(collect($shared['suggestions'])->firstWhere('name', 'PSA Birth Certificate')['in_journey'])->toBeTrue();
});


it('orders Birth Certificate then PhilSys then Passport after the choices are approved', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $planner = app(RoadmapPlanner::class);
    $targets = [$c['passport']->id, $c['philsys']->id];
    $plan = $planner->build($resident, $targets);
    foreach (['Proof of Identity' => 'PSA Birth Certificate', 'Valid ID' => 'PhilSys National ID'] as $group => $name) {
        $pending = collect(journeyPending($plan))->firstWhere('name', $group);
        $plan = $planner->build($resident, $targets, [], journeyChoose($pending, collect($pending['suggestions'])->firstWhere('name', $name)));
    }
    expect(journeyApplications($plan))->toBe(['PSA Birth Certificate', 'PhilSys National ID', 'Philippine Passport'])
        ->and($plan['blocked'])->toBeFalse()
        ->and($planner->build($resident, array_reverse($targets))['steps'])->toBe($plan['steps']);
});


it('preserves an explicit saved non-roadmap alternative instead of replacing it with an automatic choice', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $planner = app(RoadmapPlanner::class);
    $validId = collect(journeyPending($planner->build($resident, [$c['passport']->id])))->firstWhere('name', 'Valid ID');
    $sss = collect($validId['suggestions'])->firstWhere('name', 'MySSS Card');
    $planner->build($resident, [$c['passport']->id], [], journeyChoose($validId, $sss));
    $saved = DB::table('resident_journey_resolutions')->where('user_id', $resident->id)->value('selections');
    $keys = ['government_id:'.$c['passport']->id, 'government_id:'.$c['philsys']->id];
    sort($keys);
    DB::table('resident_journey_resolutions')->insert([
        'user_id' => $resident->id, 'journey_key' => hash('sha256', json_encode($keys)),
        'selections' => $saved, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $chosen = $planner->build($resident, [$c['passport']->id, $c['philsys']->id]);
    $names = array_column($chosen['steps'], 'name');
    expect($names)->toContain('MySSS Card')
        ->and(array_search('MySSS Card', $names))->toBeLessThan(array_search('Philippine Passport', $names));
    $passport = collect($chosen['steps'])->firstWhere('name', 'Philippine Passport');
    expect(array_column($passport['prerequisites'], 'name'))->not->toContain('PhilSys National ID');
    expect(DB::table('resident_journey_resolutions')->where('journey_key', hash('sha256', json_encode($keys)))->value('selections'))->toBe($saved);
});

it('retains owned requirements for explicit confirmation without adding acquisitions', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $resident->ownedDocuments()->attach($c['psa']);
    $resident->ownedGovernmentIds()->attach($c['sss']);

    $plan = app(RoadmapPlanner::class)->build($resident, [$c['passport']->id, $c['philsys']->id]);
    $pending = collect(journeyPending($plan))->firstWhere('name', 'Valid ID');
    expect(journeyApplications($plan))->not->toContain('PSA Birth Certificate', 'MySSS Card')
        ->and(collect($pending['accepted_ways'][0]['items'])->firstWhere('name', 'MySSS Card')['already_owned'])->toBeTrue();
});

it('marks a selected target the resident owns instead of planning its acquisition', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $resident->ownedGovernmentIds()->attach($c['philsys']);

    $plan = app(RoadmapPlanner::class)->build($resident, [$c['philsys']->id, $c['postal']->id]);
    $philsys = collect($plan['steps'])->firstWhere('name', 'PhilSys National ID');
    expect($philsys['already_owned'])->toBeTrue()->and($philsys['selected'])->toBeTrue()->and($philsys['blocked'])->toBeFalse();
    expect(journeyApplications($plan))->toBe(['PhilSys National ID', 'Postal ID'])
        ->and(journeyPending($plan))->toHaveCount(1);
});

it('uses processing time only between independent items with equal steps', function () {
    $resident = User::factory()->create();
    $unknown = GovernmentId::create(['name' => 'A Varies', 'processing_time' => 'Varies']);
    $blank = GovernmentId::create(['name' => 'B Blank']);
    $slow = GovernmentId::create(['name' => 'C Slow', 'processing_time' => '2–4 weeks']);
    $fast = GovernmentId::create(['name' => 'D Fast', 'processing_time' => 'Same day']);

    $plan = app(RoadmapPlanner::class)->build($resident, [$unknown->id, $blank->id, $slow->id, $fast->id]);
    expect(array_column($plan['steps'], 'name'))->toBe(['D Fast', 'C Slow', 'A Varies', 'B Blank'])
        ->and($plan['steps'][0]['processing_time'])->toBe('Same day');
});

it('keeps a slow dependency before the fast target that truly needs it', function () {
    $resident = User::factory()->create();
    $dependency = GovernmentId::create(['name' => 'Dependency', 'processing_time' => '1 month']);
    $dependent = GovernmentId::create(['name' => 'Dependent', 'processing_time' => 'Same day']);
    app(CatalogPrerequisites::class)->save($dependent, [['type' => 'government_id', 'government_id_id' => $dependency->id]]);

    $plan = app(RoadmapPlanner::class)->build($resident, [$dependent->id]);
    expect(array_column($plan['steps'], 'name'))->toBe(['Dependency', 'Dependent']);
});

it('orders calendar-day targets correctly while dependencies override processing time', function () {
    $resident = User::factory()->create();
    $fast = GovernmentId::create(['name' => 'Z Fast', 'processing_time' => '1 calendar day']);
    $medium = GovernmentId::create(['name' => 'Y Medium', 'processing_time' => '1–3 calendar days']);
    $slow = GovernmentId::create(['name' => 'A Slow', 'processing_time' => '10 working days']);
    $planner = app(RoadmapPlanner::class);
    expect(array_column($planner->build($resident, [$slow->id, $medium->id, $fast->id])['steps'], 'name'))
        ->toBe(['Z Fast', 'Y Medium', 'A Slow']);

    app(CatalogPrerequisites::class)->save($fast, [['type' => 'government_id', 'government_id_id' => $slow->id]]);
    expect(array_column($planner->build($resident, [$fast->id, $medium->id, $slow->id])['steps'], 'name'))
        ->toBe(['Y Medium', 'A Slow', 'Z Fast']);
});

it('ranks alternatives by requirements first and processing time only as a tie-break', function () {
    $resident = User::factory()->create();
    $needsMore = GovernmentId::create(['name' => 'A Fast but needs more', 'processing_time' => 'Same day']);
    $needed = Document::create(['name' => 'Needed']);
    app(CatalogPrerequisites::class)->save($needsMore, [['type' => 'document', 'document_id' => $needed->id]]);
    $slow = GovernmentId::create(['name' => 'B Slow', 'processing_time' => '2 weeks']);
    $quick = GovernmentId::create(['name' => 'C Quick', 'processing_time' => '3 days']);
    $unknown = GovernmentId::create(['name' => 'D Unknown']);
    $target = GovernmentId::create(['name' => 'Target']);
    journeyGroup(journeySet($target), [['items' => [$needsMore, $slow, $quick, $unknown]]]);

    $options = journeyPending(app(RoadmapPlanner::class)->build($resident, [$target->id]))[0]['suggestions'];
    expect(array_column($options, 'name'))->toBe(['C Quick', 'B Slow', 'D Unknown', 'A Fast but needs more'])
        ->and($options[0]['processing_time'])->toBe('3 days');
});


it('uses Inventory before an accepted shared roadmap acquisition', function () {
    $c = mutualAlternativesCatalog();
    $resident = User::factory()->create();
    $resident->ownedGovernmentIds()->attach($c['sss']);
    $plan = app(RoadmapPlanner::class)->build($resident, [$c['passport']->id, $c['philsys']->id]);
    $passport = collect($plan['steps'])->firstWhere('name', 'Philippine Passport');
    expect(journeyPending($plan))->not->toBe([])
        ->and(array_column($passport['prerequisites'], 'name'))->not->toContain('PhilSys National ID')
        ->and(array_column($plan['steps'], 'name'))->not->toContain('MySSS Card');
});

it('reuses one explicitly planned document across two targets and waits for its milestone', function () {
    $resident = User::factory()->create();
    $a = GovernmentId::create(['name' => 'Target A']);
    $b = GovernmentId::create(['name' => 'Target B']);
    $evidence = Document::create(['name' => 'Shared proof']);
    $other = Document::create(['name' => 'Other proof']);
    journeyGroup(journeySet($a), [['items' => [$evidence]]]);
    journeyGroup(journeySet($b), [['items' => [$evidence, $other]]]);
    $saved = $this->actingAs($resident)->postJson('/api/auth/journeys', ['target_government_id_ids' => [$a->id, $b->id]])->assertCreated()->json('data');
    $url = '/api/auth/journeys/'.$saved['id'];
    foreach ([$a, $b] as $target) {
        $pending = collect(journeyPending($saved['plan']))->firstWhere('owner_key', 'government_id:'.$target->id);
        $option = collect($pending['suggestions'])->firstWhere('name', 'Shared proof');
        expect($option['in_journey'])->toBe($target === $b);
        $saved = $this->putJson($url.'/resolution', ['resolution' => journeyChoose($pending, $option)])->assertOk()->json('data');
    }
    expect(journeyApplications($saved['plan']))->toBe(['Shared proof', 'Target A', 'Target B']);
    $this->putJson($url.'/completion', ['step_identity' => 'government_id:'.$b->id])->assertUnprocessable();
    $acquired = $this->putJson($url.'/completion', ['step_identity' => 'document:'.$evidence->id])->assertOk()->json('data');
    expect(array_column(journeyPending($acquired['plan']), 'preparation_status'))->toBe(['satisfied', 'satisfied']);
    $this->putJson($url.'/completion', ['step_identity' => 'government_id:'.$b->id])->assertOk();
    $undone = $this->putJson($url.'/completion', ['step_identity' => 'document:'.$evidence->id, 'completed' => false])->assertOk()->json('data');
    expect(array_column(journeyPending($undone['plan']), 'preparation_status'))->toBe(['planned', 'planned'])
        ->and($resident->ownedDocuments()->count())->toBe(0);
});


it('requires a qualification after an acquisition and reopens it when the milestone is undone', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Qualified target']);
    $evidence = GovernmentId::create(['name' => 'Photo ID']);
    journeyGroup(journeySet($target), [['items' => [$evidence], 'qualification' => 'photo_signature']]);
    $saved = $this->actingAs($resident)->postJson('/api/auth/journeys', [
        'target_government_id_ids' => [$target->id],
    ])->assertCreated()->json('data');
    $url = '/api/auth/journeys/'.$saved['id'];
    $group = journeyPending($saved['plan'])[0];
    $saved = $this->putJson($url.'/resolution', ['resolution' => journeyChoose($group, $group['suggestions'][0])])
        ->assertOk()->json('data');
    $group = journeyPending($saved['plan'])[0];
    $choice = journeyItem($group, 'Photo ID', attributes: ['qualifies' => true]);
    $this->putJson($url.'/resolution', ['resolution' => $choice])->assertUnprocessable();
    $milestone = ['step_identity' => 'government_id:'.$evidence->id];
    $saved = $this->putJson($url.'/completion', $milestone)->assertOk()->json('data');
    expect(journeyPending($saved['plan'])[0]['accepted_ways'][0]['items'][0]['can_confirm'])->toBeTrue();
    $this->putJson($url.'/resolution', ['resolution' => [...$choice, 'qualifies' => false]])->assertUnprocessable();
    $saved = $this->putJson($url.'/resolution', ['resolution' => $choice])->assertOk()->json('data');
    expect($saved['progress_percentage'])->toBe(67)
        ->and(journeyApplications($saved['plan']))->toBe(['Photo ID', 'Qualified target']);
    $saved = $this->putJson($url.'/completion', [...$milestone, 'completed' => false])->assertOk()->json('data');
    $owner = collect($saved['plan']['steps'])->firstWhere('name', 'Qualified target');
    expect($saved['progress_percentage'])->toBe(0)
        ->and($owner['confirmed_preparation'][0]['preparation_status'])->toBe('planned')
        ->and($resident->ownedGovernmentIds()->count())->toBe(0);
});

it('combines confirmed Inventory and approved acquisition within a Choose N way', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Choose two']);
    $owned = Document::create(['name' => 'Owned proof']);
    $planned = Document::create(['name' => 'Planned proof']);
    $resident->ownedDocuments()->attach($owned);
    journeyGroup(journeySet($target), [['count' => 2, 'items' => [$owned, $planned, $planned]]]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    $plan = $planner->build($resident, [$target->id], [], journeyChoose($pending, $pending['suggestions'][0]));
    expect(journeyPending($plan)[0]['remaining_count'])->toBe(1);
    $plan = $planner->build($resident, [$target->id], [], journeyItem(journeyPending($plan)[0], 'Owned proof'));
    expect(journeyPending($plan)[0]['preparation_status'])->toBe('planned')
        ->and(journeyApplications($plan))->toBe(['Planned proof', 'Choose two']);
});


it('does not pool planned items across OR ways or count a duplicate twice', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $a = Document::create(['name' => 'A']);
    $b = Document::create(['name' => 'B']);
    $c = Document::create(['name' => 'C']);
    $d = Document::create(['name' => 'D']);
    journeyGroup(journeySet($target), [['count' => 2, 'items' => [$a, $a, $b]], ['count' => 2, 'items' => [$c, $d]]]);
    $plan = app(RoadmapPlanner::class)->build($resident, [$target->id], [$a->id, $c->id]);
    expect(journeyPending($plan))->toHaveCount(1);
    $inJourney = array_column(array_filter(journeyPending($plan)[0]['suggestions'], fn ($option) => $option['in_journey']), 'name');
    expect($inJourney)->toBe(['A', 'C']);
});

it('never automatically chooses an included option that depends on its owner', function () {
    $resident = User::factory()->create();
    $a = GovernmentId::create(['name' => 'Target A']);
    $b = GovernmentId::create(['name' => 'Target B']);
    $proof = Document::create(['name' => 'Safe proof']);
    journeyGroup(journeySet($a), [['items' => [$b, $proof]]]);
    journeyGroup(journeySet($b), [['items' => [$a]]]);
    $plan = app(RoadmapPlanner::class)->build($resident, [$a->id, $b->id], [$proof->id]);
    $pending = collect(journeyPending($plan))->firstWhere('owner_key', 'government_id:'.$a->id);
    expect($plan['blocked'])->toBeFalse()->and(journeyPending($plan))->toHaveCount(2)
        ->and(array_column($pending['suggestions'], 'name'))->toBe(['Safe proof']);
});

it('checks the graph after each approved choice to prevent mutual cycles', function () {
    $resident = User::factory()->create();
    $a = GovernmentId::create(['name' => 'Target A']);
    $b = GovernmentId::create(['name' => 'Target B']);
    $x = Document::create(['name' => 'Extra X']);
    $y = Document::create(['name' => 'Extra Y']);
    journeyGroup(journeySet($a), [['items' => [$b, $x]]]);
    journeyGroup(journeySet($b), [['items' => [$a, $y]]]);
    $plan = app(RoadmapPlanner::class)->build($resident, [$a->id, $b->id]);
    $pending = collect(journeyPending($plan))->firstWhere('owner_key', 'government_id:'.$a->id);
    $option = collect($pending['suggestions'])->firstWhere('name', 'Target B');
    $plan = app(RoadmapPlanner::class)->build($resident, [$a->id, $b->id], [], journeyChoose($pending, $option));
    $remaining = collect(journeyPending($plan))->firstWhere('owner_key', 'government_id:'.$b->id);
    expect($plan['blocked'])->toBeFalse()
        ->and(array_column($remaining['suggestions'], 'name'))->toBe(['Extra Y']);
});

it('marks shared prerequisites as already in the roadmap even when a Choose N group remains unresolved', function () {
    $resident = User::factory()->create();
    $a = GovernmentId::create(['name' => 'A']);
    $b = GovernmentId::create(['name' => 'B']);
    $e = Document::create(['name' => 'Shared proof']);
    $x = Document::create(['name' => 'Extra proof']);
    journeyGroup(journeySet($a), [['items' => [$e]]]);
    journeyGroup(journeySet($b), [['count' => 2, 'items' => [$e, $x, 'Manual evidence']]]);
    $plan = app(RoadmapPlanner::class)->build($resident, [$a->id, $b->id], [$e->id]);
    $pending = collect(journeyPending($plan))->firstWhere('owner_key', 'government_id:'.$b->id);
    $option = collect($pending['suggestions'])->firstWhere('name', 'Shared proof');
    expect($option['in_journey'])->toBeTrue()->and($option['already_owned'])->toBeFalse();
});

it('keeps birth evidence and custom photo evidence together without merging OR ways', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Combined target']);
    $birth = Document::create(['name' => 'Birth evidence']);
    $alternate = GovernmentId::create(['name' => 'Primary ID']);
    $resident->ownedDocuments()->attach($birth);
    journeyGroup(journeySet($target), [
        ['count' => 2, 'items' => [$birth, 'Government-issued photo ID with signature']],
        ['items' => [$alternate]],
    ]);
    $planner = app(RoadmapPlanner::class);
    $pending = journeyPending($planner->build($resident, [$target->id]))[0];
    $plan = $planner->build($resident, [$target->id], [], journeyItem($pending, 'Birth evidence'));
    $remaining = journeyPending($plan)[0];
    expect($remaining['remaining_count'])->toBe(1)
        ->and(array_column($remaining['suggestions'], 'name'))->toContain('Primary ID');
    $plan = $planner->build($resident, [$target->id], [], journeyItem($remaining, 'Government-issued photo ID with signature'));
    expect(journeyPending($plan))->toBe([])
        ->and($resident->ownedGovernmentIds()->count())->toBe(0);
});


it('encodes any valid government ID and offers eligible Inventory and requires valid-ID confirmation', function (string $model, string $route) {
    $resident = User::factory()->create();
    $target = $model::create(['name' => 'PhilHealth membership']);
    $nationalId = GovernmentId::create(['name' => 'Philippine Identification System (PhilSys National ID)']);
    $permit = GovernmentId::create(['name' => 'Business Permit']);
    $sss = GovernmentId::create(['name' => 'MySSS Card', 'category' => 'Sector-Specific ID']);
    $tin = GovernmentId::create(['name' => 'TIN ID', 'category' => 'Tax ID']);
    $driver = GovernmentId::create(['name' => 'Driver License', 'category' => 'Driving Credential']);
    $birth = Document::create(['name' => 'Birth Certificate']);
    $editor = User::factory()->create(['role' => 'researcher']);

    $this->actingAs($editor)->postJson("/admin/{$route}/{$target->id}/checklists", [
        'application_type' => 'new', 'applicant_type' => 'all',
        'groups' => [[
            'title' => 'Proof of Identity', 'rule' => 'choose_one', 'condition_type' => 'always',
            'items' => [
                ['type' => 'any_valid_id', 'submission_format' => 'photocopy', 'copies' => 1],
                ['type' => 'document', 'document_id' => $birth->id, 'submission_format' => 'not_specified'],
            ],
        ]],
    ])->assertCreated()->assertJsonPath('checklist.groups.0.items.0.name', 'Any valid government-issued ID');

    $build = fn () => app(RoadmapPlanner::class)->build(
        $resident, $target instanceof GovernmentId ? [$target->id] : [],
        $target instanceof Document ? [$target->id] : [],
    );
    $pending = journeyPending($build())[0];
    $names = array_column($pending['suggestions'], 'name');
    expect($names)->toContain($birth->name, $nationalId->name, $sss->name, $tin->name, $driver->name)
        ->not->toContain($permit->name, $target->name);
    expect($names[0])->toBe($birth->name);
    $choice = collect($pending['suggestions'])->first(fn ($option) => $option['type'] === 'government_id' && $option['id'] === $tin->id);
    $selected = app(RoadmapPlanner::class)->build(
        User::factory()->create(), $target instanceof GovernmentId ? [$target->id] : [],
        $target instanceof Document ? [$target->id] : [],
        journeyChoose($pending, $choice),
    );
    expect(array_column($selected['steps'], 'name'))->toContain($tin->name, $target->name);
    $resident->ownedGovernmentIds()->attach($permit);
    expect(journeyPending($build()))->toHaveCount(1);

    $resident->ownedGovernmentIds()->attach($nationalId);
    $pending = journeyPending($build())[0];
    $way = $pending['accepted_ways'][0];
    $generic = collect($way['items'])->firstWhere('type', 'any_valid_id');
    expect(array_column($generic['inventory_candidates'], 'id'))->toBe([$nationalId->id])
        ->and($generic['submission_label'])->toContain('Photocopy');
    $choice = journeyItem($pending, $generic['name'], attributes: ['evidence_id' => $nationalId->id, 'qualifies' => true]);
    $confirmed = app(RoadmapPlanner::class)->build(
        $resident, $target instanceof GovernmentId ? [$target->id] : [],
        $target instanceof Document ? [$target->id] : [], $choice,
    );
    expect(journeyPending($confirmed))->toBe([]);
    $resident->ownedGovernmentIds()->detach($nationalId);
    expect(journeyPending($build()))->toHaveCount(1);
})->with([
    'government ID' => [GovernmentId::class, 'government-ids'],
    'document' => [Document::class, 'documents'],
]);
