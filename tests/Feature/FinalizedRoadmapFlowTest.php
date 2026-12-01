<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;
use App\Services\RoadmapPlanner;

function finalFlowFixture(): array
{
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Resident credential']);
    $birth = Document::create(['name' => 'Civil record copy', 'application_process' => 'Request the required copy using the encoded service instructions.']);
    $passport = GovernmentId::create(['name' => 'Travel evidence']);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['title' => 'Proof of identity', 'rule' => 'all']);
    $combo = $group->ways()->create(['required_count' => 2]);
    $other = $group->ways()->create(['required_count' => 1]);
    $items = [];
    foreach ([['document', $birth->id, $combo], ['custom', null, $combo], ['government_id', $passport->id, $other]] as [$type, $id, $way]) {
        $item = $group->items()->make([
            'type' => $type, 'document_id' => $type === 'document' ? $id : null,
            'government_id_id' => $type === 'government_id' ? $id : null,
            'custom_name' => $type === 'custom' ? 'Government-issued ID with photo and signature' : null,
            'submission_format' => 'original_photocopy',
        ]);
        $item->requirement_way_id = $way->id;
        $item->save();
        $items[] = $item;
    }

    return compact('user', 'target', 'birth', 'passport', 'group', 'combo', 'other', 'items') + [
        'key' => 'government_id:'.$target->id.':set:'.$set->id.':group:'.$group->id,
    ];
}

function finalFlowChoice(array $fixture, array $resolution): array
{
    return app(RoadmapPlanner::class)->build($fixture['user'], [$fixture['target']->id], [], ['key' => $fixture['key'], ...$resolution]);
}

function finalFlowGroup(array $plan, string $key): array
{
    return collect($plan['steps'])->flatMap(fn ($step) => [$step, ...($step['confirmed_preparation'] ?? [])])
        ->first(fn ($step) => ($step['resolution_key'] ?? $step['key'] ?? null) === $key);
}

it('persists both confirmed items regardless of confirmation order and carries them into the saved journey', function (bool $documentFirst) {
    $f = finalFlowFixture();
    $this->actingAs($f['user']);
    $payload = ['target_government_id_ids' => [$f['target']->id]];
    $this->postJson('/api/auth/journeys', $payload)->assertUnprocessable();
    finalFlowChoice($f, ['choose_way' => true, 'way_id' => $f['combo']->id]);
    $choices = [
        ['item_id' => $f['items'][0]->id, 'way_id' => $f['combo']->id, 'has_required_copy' => true],
        ['item_id' => $f['items'][1]->id, 'way_id' => $f['combo']->id],
    ];
    if (! $documentFirst) $choices = array_reverse($choices);
    finalFlowChoice($f, $choices[0]);
    $plan = finalFlowChoice($f, $choices[1]);
    expect(finalFlowGroup($plan, $f['key'])['prepared_count'])->toBe(2);
    $saved = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    expect($saved['total_steps'])->toBe(3)->and($saved['completed_steps'])->toBe(2);
    $this->getJson('/api/auth/journeys')->assertOk()->assertJsonPath('data.0.completed_steps', 2);
    $updated = $this->putJson('/api/auth/journeys/'.$saved['id'].'/resolution', ['resolution' => [
        'key' => $f['key'], 'item_id' => $f['items'][1]->id, 'unconfirm' => true,
    ]])->assertOk()->json('data');
    $group = finalFlowGroup($updated['plan'], $f['key']);
    expect($group['selected_way_id'])->toBe($f['combo']->id)
        ->and($group['prepared_count'])->toBe(1)
        ->and($group['preparation_items'][0]['confirmed'])->toBeTrue();
    expect($f['user']->ownedDocuments()->count())->toBe(0)
        ->and($f['user']->ownedGovernmentIds()->count())->toBe(0);
})->with([true, false]);

it('keeps a missing certified copy as a pending item without adding a document journey', function () {
    $f = finalFlowFixture();
    finalFlowChoice($f, ['choose_way' => true, 'way_id' => $f['combo']->id]);
    finalFlowChoice($f, ['item_id' => $f['items'][0]->id, 'way_id' => $f['combo']->id, 'has_required_copy' => false]);
    $plan = finalFlowChoice($f, ['item_id' => $f['items'][1]->id, 'way_id' => $f['combo']->id]);
    $group = finalFlowGroup($plan, $f['key']);
    expect($plan['planning_ready'])->toBeTrue()
        ->and($group['prepared_count'])->toBe(1)->and($group['required_count'])->toBe(2)
        ->and($group['preparation_items'][0]['request_guide']['record_id'])->toBe($f['birth']->id)
        ->and(collect($plan['steps'])->where('type', 'document')->count())->toBe(0);
    $saved = $this->actingAs($f['user'])->postJson('/api/auth/journeys', ['target_government_id_ids' => [$f['target']->id]])
        ->assertCreated()->json('data');
    expect($saved['completed_steps'])->toBe(1)->and($saved['total_steps'])->toBe(3);
    $this->putJson('/api/auth/journeys/'.$saved['id'].'/resolution', ['resolution' => [
        'key' => $f['key'], 'way_id' => $f['combo']->id, 'item_id' => $f['items'][0]->id, 'has_required_copy' => true,
    ]])->assertOk()->assertJsonPath('data.completed_steps', 2);
});

it('changes to the passport alternative without retaining unnecessary document tasks or unrelated completion loss', function () {
    $f = finalFlowFixture();
    finalFlowChoice($f, ['choose_way' => true, 'way_id' => $f['combo']->id]);
    finalFlowChoice($f, ['item_id' => $f['items'][0]->id, 'way_id' => $f['combo']->id, 'has_required_copy' => false]);
    $saved = $this->actingAs($f['user'])->postJson('/api/auth/journeys', ['target_government_id_ids' => [$f['target']->id]])
        ->assertCreated()->json('data');
    $url = '/api/auth/journeys/'.$saved['id'];
    $this->putJson($url.'/completion', ['step_identity' => 'government_id:'.$f['target']->id, 'acknowledge_order' => true])->assertOk();
    $saved = $this->putJson($url.'/resolution', ['resolution' => [
        'key' => $f['key'], 'choose_way' => true, 'way_id' => $f['other']->id,
    ]])->assertOk()->json('data');
    $group = finalFlowGroup($saved['plan'], $f['key']);
    expect(array_column($group['preparation_items'], 'name'))->toBe(['Travel evidence'])
        ->and($saved['completed_step_identities'])->toContain('government_id:'.$f['target']->id)
        ->and($saved['progress_percentage'])->toBeLessThan(100);
});

it('retains applicable document tasks and excludes nonapplicable conditions from preparation', function () {
    $f = finalFlowFixture();
    $f['group']->update(['condition_type' => 'custom', 'condition_custom' => 'Married applicant using spouse’s surname.']);
    $plan = finalFlowChoice($f, ['applies' => false]);
    expect($plan['planning_ready'])->toBeTrue();
    $group = finalFlowGroup($plan, $f['key']);
    expect($group['preparation_status'])->toBe('not_applicable');
    $journey = $this->actingAs($f['user'])->postJson('/api/auth/journeys', [
        'target_government_id_ids' => [$f['target']->id],
    ])->assertCreated()->json('data');
    $reloaded = collect($this->getJson('/api/auth/journeys')->assertOk()->json('data'))
        ->firstWhere('id', $journey['id']);
    expect(finalFlowGroup($reloaded['plan'], $f['key'])['preparation_status'])
        ->toBe('not_applicable')
        ->and($reloaded['total_steps'])->toBe(1);

    $plan = finalFlowChoice($f, ['applies' => true]);
    expect($plan['planning_ready'])->toBeFalse();
    $plan = finalFlowChoice($f, ['choose_way' => true, 'way_id' => $f['combo']->id]);
    expect(finalFlowGroup($plan, $f['key'])['prepared_count'])->toBe(0);
});


it('keeps a missing supporting ID pending through approval and acquisition until evidence is confirmed', function () {
    $f = finalFlowFixture();
    finalFlowChoice($f, ['choose_way' => true, 'way_id' => $f['other']->id]);
    $saved = $this->actingAs($f['user'])->postJson('/api/auth/journeys', [
        'target_government_id_ids' => [$f['target']->id],
    ])->assertCreated()->json('data');
    $group = finalFlowGroup($saved['plan'], $f['key']);
    expect($group['prepared_count'])->toBe(0)
        ->and(collect($saved['plan']['steps'])->where('type', 'government_id')->count())->toBe(1);
    $url = '/api/auth/journeys/'.$saved['id'];
    $approved = $this->putJson($url.'/resolution', ['resolution' => [
        'key' => $f['key'], 'type' => 'government_id', 'id' => $f['passport']->id, 'way_id' => $f['other']->id,
    ]])->assertOk()->json('data');
    expect(array_column(collect($approved['plan']['steps'])->where('type', 'government_id')->all(), 'name'))
        ->toBe(['Travel evidence', 'Resident credential']);
    expect(finalFlowGroup($approved['plan'], $f['key'])['prepared_count'])->toBe(0);
    $acquired = $this->putJson($url.'/completion', ['step_identity' => 'government_id:'.$f['passport']->id])
        ->assertOk()->json('data');
    $group = finalFlowGroup($acquired['plan'], $f['key']);
    expect($group['prepared_count'])->toBe(0)->and($group['preparation_items'][0]['can_confirm'])->toBeTrue();
    $confirmed = $this->putJson($url.'/resolution', ['resolution' => [
        'key' => $f['key'], 'way_id' => $f['other']->id, 'item_id' => $f['items'][2]->id,
    ]])->assertOk()->json('data');
    expect(finalFlowGroup($confirmed['plan'], $f['key'])['prepared_count'])->toBe(1)
        ->and($confirmed['progress_percentage'])->toBeLessThan(100)
        ->and($f['user']->ownedGovernmentIds()->count())->toBe(0);
});

it('recommends existing evidence without automatically selecting its alternative', function () {
    $f = finalFlowFixture();
    $f['user']->ownedGovernmentIds()->attach($f['passport']);
    $plan = app(RoadmapPlanner::class)->build($f['user'], [$f['target']->id]);
    $group = finalFlowGroup($plan, $f['key']);
    expect($group['recommended_way_id'])->toBe($f['other']->id)
        ->and($group['alternative_selected'])->toBeFalse()
        ->and($plan['planning_ready'])->toBeFalse()
        ->and($group['accepted_ways'])->toHaveCount(2);
});

it('keeps document acquisitions when their general process has linked dependencies', function () {
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $document = Document::create(['name' => 'Credential with acquisition prerequisites']);
    $dependency = GovernmentId::create(['name' => 'Prior credential']);
    app(\App\Services\CatalogPrerequisites::class)->save($document, [
        ['type' => 'government_id', 'government_id_id' => $dependency->id],
    ]);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['title' => 'Evidence', 'rule' => 'all']);
    $way = $group->ways()->create(['required_count' => 1]);
    $item = $group->items()->make(['type' => 'document', 'document_id' => $document->id]);
    $item->requirement_way_id = $way->id;
    $item->save();
    $planner = app(RoadmapPlanner::class);
    $plan = $planner->build($user, [$target->id]);
    $pending = collect($plan['steps'])->firstWhere('type', 'unresolved_requirement');
    expect($pending['preparation_items'][0]['requestable_copy'])->toBeFalse()
        ->and($pending['suggestions'][0]['type'])->toBe('document');
});

it('keeps age-ineligible evidence accepted but excludes its acquisition recommendation', function () {
    $f = finalFlowFixture();
    $f['user']->update(['date_of_birth' => now()->subYears(16)->format('Y-m-d')]);
    $f['passport']->update(['eligibility_age_type' => 'minimum', 'eligibility_min_age' => 18]);
    $plan = app(RoadmapPlanner::class)->build($f['user'], [$f['target']->id]);
    $group = finalFlowGroup($plan, $f['key']);
    expect($group['accepted_ways'])->toHaveCount(2)
        ->and(array_column($group['suggestions'], 'name'))->not->toContain('Travel evidence');
});
