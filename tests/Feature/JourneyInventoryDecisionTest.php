<?php

use App\Models\Document;
use App\Models\Barangay;
use App\Models\GovernmentId;
use App\Models\User;
use App\Services\CatalogPrerequisites;
use Illuminate\Support\Facades\DB;

it('saves individual target guide progress and lets the resident undo it', function () {
    $resident = User::factory()->create();
    $other = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Passport']);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $first = $set->applicationSteps()->create(['title' => 'Book appointment']);
    $second = $set->applicationSteps()->create(['title' => 'Visit the office']);
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $path = '/api/auth/journeys/'.$journey['id'].'/completion';
    $identity = 'government_id:'.$target->id.':guide:'.$first->id;
    expect($journey['total_steps'])->toBe(2);
    $this->putJson($path, ['step_identity' => $identity])->assertOk()->assertJsonPath('data.progress_percentage', 50);
    $this->putJson($path, ['step_identity' => 'government_id:'.$target->id.':guide:'.$second->id])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    $this->putJson($path, ['step_identity' => $identity, 'completed' => false])->assertOk()->assertJsonPath('data.progress_percentage', 50);
    $this->putJson($path, ['step_identity' => 'government_id:'.$target->id.':guide:999999'])->assertUnprocessable();
    $this->actingAs($other)->putJson($path, ['step_identity' => $identity])->assertNotFound();
});

it('keeps guide progress history while a prerequisite is undone and restores it when completed again', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Passport']);
    $document = Document::create(['name' => 'Birth certificate']);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['rule' => 'all', 'title' => 'Birth certificate']);
    $way = $group->ways()->create(['required_count' => 1, 'qualification_type' => 'none']);
    $item = $group->items()->make(['type' => 'document', 'document_id' => $document->id]);
    $item->requirement_way_id = $way->id;
    $item->save();
    $guide = $set->applicationSteps()->create(['title' => 'Book appointment']);
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $path = '/api/auth/journeys/'.$journey['id'].'/completion';
    $documentId = 'document:'.$document->id;
    $guideId = 'government_id:'.$target->id.':guide:'.$guide->id;
    $this->putJson($path, ['step_identity' => $guideId])->assertUnprocessable();
    $this->putJson($path, ['step_identity' => $documentId])->assertOk();
    $this->putJson($path, ['step_identity' => $guideId])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    $undone = $this->putJson($path, ['step_identity' => $documentId, 'completed' => false])->assertOk()->json('data');
    expect($undone['progress_percentage'])->toBe(0)->and($undone['completed_step_identities'])->not->toContain($guideId);
    $restored = $this->putJson($path, ['step_identity' => $documentId])->assertOk()->json('data');
    expect($restored['progress_percentage'])->toBe(100)->and($restored['completed_step_identities'])->toContain($guideId);
});

it('tracks guide steps for an additional ID before unlocking the target', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Passport']);
    $supporting = GovernmentId::create(['name' => 'Supporting ID']);
    $supportingSet = $supporting->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $first = $supportingSet->applicationSteps()->create(['title' => 'Prepare documents']);
    $second = $supportingSet->applicationSteps()->create(['title' => 'Visit office']);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['rule' => 'all', 'title' => 'Valid ID']);
    $way = $group->ways()->create(['required_count' => 1, 'qualification_type' => 'none']);
    $item = $group->items()->make(['type' => 'government_id', 'government_id_id' => $supporting->id]);
    $item->requirement_way_id = $way->id;
    $item->save();
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $path = '/api/auth/journeys/'.$journey['id'].'/completion';
    expect($journey['total_steps'])->toBe(3);
    DB::table('resident_journey_completions')->insert(['resident_journey_id' => $journey['id'], 'step_identity' => 'government_id:'.$supporting->id, 'completed_at' => now()]);
    $legacy = collect($this->getJson('/api/auth/journeys')->assertOk()->json('data'))->firstWhere('id', $journey['id']);
    expect($legacy['total_steps'])->toBe(2)->and($legacy['completed_steps'])->toBe(1);
    $this->putJson($path, ['step_identity' => 'government_id:'.$supporting->id, 'completed' => false])->assertOk()->assertJsonPath('data.total_steps', 3);
    $this->putJson($path, ['step_identity' => 'government_id:'.$target->id])->assertUnprocessable();
    $this->putJson($path, ['step_identity' => 'government_id:'.$supporting->id.':guide:'.$first->id])->assertOk();
    $this->putJson($path, ['step_identity' => 'government_id:'.$supporting->id.':guide:'.$second->id])->assertOk();
    $this->putJson($path, ['step_identity' => 'government_id:'.$target->id])->assertOk()->assertJsonPath('data.progress_percentage', 100);
});

it('allows any complete request method to finish a document without choosing a method', function () {
    $resident = User::factory()->create();
    $document = Document::create(['name' => 'Birth certificate']);
    $online = $document->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all', 'request_channel' => ['label' => 'Online']]);
    $walkin = $document->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all', 'request_channel' => ['label' => 'Walk-in']]);
    $onlineFirst = $online->applicationSteps()->create(['title' => 'Order online']);
    $onlineSecond = $online->applicationSteps()->create(['title' => 'Receive copy']);
    $walkinStep = $walkin->applicationSteps()->create(['title' => 'Visit office']);
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_document_ids' => [$document->id]])->assertCreated()->json('data');
    expect($journey['total_steps'])->toBe(1)->and($journey['plan']['steps'][0]['request_method_guides'])->toHaveCount(2);
    $path = '/api/auth/journeys/'.$journey['id'].'/completion';
    $identity = fn ($set, $step) => 'document:'.$document->id.':method:'.$set->id.':guide:'.$step->id;
    $this->putJson($path, ['step_identity' => $identity($online, $onlineFirst)])->assertOk()->assertJsonPath('data.progress_percentage', 0);
    $this->putJson($path, ['step_identity' => $identity($online, $walkinStep)])->assertUnprocessable();
    $this->putJson($path, ['step_identity' => $identity($walkin, $walkinStep)])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    $this->putJson($path, ['step_identity' => $identity($walkin, $walkinStep), 'completed' => false])->assertOk()->assertJsonPath('data.progress_percentage', 0);
    $this->putJson($path, ['step_identity' => $identity($online, $onlineSecond)])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    $document->update(['research_metadata' => ['hidden_sections' => ['guide']]]);
    $fresh = app(\App\Services\RoadmapPlanner::class)->build($resident, [], [$document->id]);
    expect($fresh['steps'][0]['request_method_guides'])->toBe([]);
});

function inventoryDecisionGroup($target, array $items, int $count = 1): void
{
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['rule' => 'all', 'title' => 'Accepted evidence']);
    $way = $group->ways()->create(['required_count' => $count, 'qualification_type' => 'none']);
    foreach ($items as $item) {
        $row = $group->items()->make(['type' => 'document', 'document_id' => $item->id]);
        $row->requirement_way_id = $way->id;
        $row->save();
    }
}

it('keeps owned evidence in the journey until the resident decides and revalidates removal', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $evidence = Document::create(['name' => 'Required evidence']);
    $unrelated = Document::create(['name' => 'Unrelated']);
    app(CatalogPrerequisites::class)->save($target, [['type' => 'document', 'document_id' => $evidence->id]]);
    $resident->ownedDocuments()->attach([$evidence->id, $unrelated->id]);
    $this->actingAs($resident);
    $payload = ['target_government_id_ids' => [$target->id]];
    $plan = $this->postJson('/api/auth/roadmap-plan', $payload)->assertOk()->json('data');
    expect(array_column($plan['steps'], 'name'))->toBe(['Required evidence', 'Target']);
    expect($plan['steps'][0]['inventory_available'])->toBeTrue();
    expect($plan['steps'][0]['inventory_decision'])->toBeNull();
    $journey = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    expect($journey['progress_percentage'])->toBe(0);
    $identity = 'document:'.$evidence->id;
    $path = '/api/auth/journeys/'.$journey['id'];
    $this->putJson($path.'/completion', ['step_identity' => 'government_id:'.$target->id])->assertUnprocessable();
    $yes = $this->putJson($path.'/inventory-decision', ['step_identity' => $identity, 'use_inventory' => true])->assertOk()->json('data');
    expect($yes['progress_percentage'])->toBe(50)->and($yes['completed_step_identities'])->toContain($identity);
    expect($this->getJson('/api/auth/journeys')->assertOk()->json('data.0.progress_percentage'))->toBe(50);
    $no = $this->putJson($path.'/inventory-decision', ['step_identity' => $identity, 'use_inventory' => false])->assertOk()->json('data');
    expect($no['progress_percentage'])->toBe(0)->and($no['completed_step_identities'])->not->toContain($identity);
    expect($resident->ownedDocuments()->whereKey($evidence->id)->exists())->toBeTrue();
    $this->putJson($path.'/inventory-decision', ['step_identity' => $identity, 'use_inventory' => true])->assertOk();
    $this->putJson('/api/auth/inventory', ['government_id_ids' => [], 'document_ids' => [$unrelated->id]])->assertOk();
    $afterRemoval = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($afterRemoval['progress_percentage'])->toBe(0)->and($afterRemoval['completed_step_identities'])->not->toContain($identity);
    $this->putJson('/api/auth/inventory', ['government_id_ids' => [], 'document_ids' => [$evidence->id, $unrelated->id]])->assertOk();
    $afterReadding = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($afterReadding['progress_percentage'])->toBe(0)->and($afterReadding['plan']['steps'][0]['inventory_decision'])->toBeNull();
});

it('requires acquisition of declined owned evidence even when excluded from ordinary sequencing', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $evidence = Document::create(['name' => 'Owned proof', 'include_in_smart_sequencing' => false]);
    inventoryDecisionGroup($target, [$evidence]);
    $resident->ownedDocuments()->attach($evidence);
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $path = '/api/auth/journeys/'.$journey['id'];
    $result = $this->putJson($path.'/inventory-decision', [
        'step_identity' => 'document:'.$evidence->id, 'use_inventory' => false,
    ])->assertOk()->json('data');
    $step = collect($result['plan']['steps'])->firstWhere('name', 'Owned proof');
    expect($step)->not->toBeNull()->and($step['inventory_decision'])->toBeFalse();
    $this->putJson($path.'/completion', ['step_identity' => 'government_id:'.$target->id])->assertUnprocessable();
});

it('keeps decisions independent between journeys and unlocks only after confirmation', function () {
    $resident = User::factory()->create();
    $first = GovernmentId::create(['name' => 'First target']);
    $second = GovernmentId::create(['name' => 'Second target']);
    $evidence = Document::create(['name' => 'Shared evidence']);
    app(CatalogPrerequisites::class)->save($first, [['type' => 'document', 'document_id' => $evidence->id]]);
    app(CatalogPrerequisites::class)->save($second, [['type' => 'document', 'document_id' => $evidence->id]]);
    $resident->ownedDocuments()->attach($evidence);
    $this->actingAs($resident);
    $a = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$first->id]])->assertCreated()->json('data');
    $b = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$second->id]])->assertCreated()->json('data');
    $aPath = '/api/auth/journeys/'.$a['id'];
    $this->putJson($aPath.'/inventory-decision', ['step_identity' => 'document:'.$evidence->id, 'use_inventory' => true])->assertOk();
    $this->putJson($aPath.'/completion', ['step_identity' => 'government_id:'.$first->id])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    $journeys = $this->getJson('/api/auth/journeys')->assertOk()->json('data');
    expect($journeys[1]['progress_percentage'])->toBe(0)->and($journeys[1]['plan']['steps'][0]['inventory_decision'])->toBeNull();
    $changed = $this->putJson($aPath.'/inventory-decision', ['step_identity' => 'document:'.$evidence->id, 'use_inventory' => false])->assertOk()->json('data');
    expect($changed['progress_percentage'])->toBe(0)->and($changed['completed_step_identities'])->not->toContain('government_id:'.$first->id);
});

it('retains owned structured alternatives and recalculates after declining them', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    $alternative = Document::create(['name' => 'Alternative proof']);
    inventoryDecisionGroup($target, [$owned, $alternative]);
    $resident->ownedDocuments()->attach($owned);
    $this->actingAs($resident);
    $payload = ['target_government_id_ids' => [$target->id]];
    $plan = $this->postJson('/api/auth/roadmap-plan', $payload)->assertOk()->json('data');
    expect(array_column($plan['steps'], 'name'))->toBe(['Owned proof', 'Target']);
    $journey = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    $result = $this->putJson('/api/auth/journeys/'.$journey['id'].'/inventory-decision', [
        'step_identity' => 'document:'.$owned->id, 'use_inventory' => false,
    ])->assertOk()->json('data');
    $choice = collect($result['plan']['steps'])->firstWhere('type', 'unresolved_requirement');
    expect($choice)->not->toBeNull()->and(array_column($choice['suggestions'], 'name'))->toContain('Alternative proof');
    expect($result['progress_percentage'])->toBe(0);
    expect($resident->ownedDocuments()->whereKey($owned->id)->exists())->toBeTrue();
    $option = collect($choice['suggestions'])->firstWhere('name', 'Alternative proof');
    $resolved = $this->putJson('/api/auth/journeys/'.$journey['id'].'/resolution', ['resolution' => [
        'key' => $choice['resolution_key'], 'type' => $option['type'], 'id' => $option['id'], 'way_id' => $option['way_id'],
    ]])->assertOk()->json('data');
    expect(array_column($resolved['plan']['steps'], 'name'))->toContain('Alternative proof');
    $changed = $this->putJson('/api/auth/journeys/'.$journey['id'].'/inventory-decision', [
        'step_identity' => 'document:'.$owned->id, 'use_inventory' => true,
    ])->assertOk()->json('data');
    expect($changed['progress_percentage'])->toBe(50)
        ->and(array_column($changed['plan']['steps'], 'name'))->toBe(['Owned proof', 'Target'])
        ->and(array_column($changed['plan']['saved_choices'], 'selected'))->not->toContain('Alternative proof');
});

it('shows shared owned IDs once and does not plan their own acquisition until declined', function () {
    $resident = User::factory()->create();
    $first = GovernmentId::create(['name' => 'First']);
    $second = GovernmentId::create(['name' => 'Second']);
    $owned = GovernmentId::create(['name' => 'Existing ID']);
    $prerequisite = Document::create(['name' => 'Evidence for the existing ID']);
    $catalog = app(CatalogPrerequisites::class);
    $catalog->save($first, [['type' => 'government_id', 'government_id_id' => $owned->id]]);
    $catalog->save($second, [['type' => 'government_id', 'government_id_id' => $owned->id]]);
    $catalog->save($owned, [['type' => 'document', 'document_id' => $prerequisite->id]]);
    $resident->ownedGovernmentIds()->attach($owned);
    $this->actingAs($resident);
    $journey = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$first->id, $second->id]])->assertCreated()->json('data');
    expect(array_count_values(array_column($journey['plan']['steps'], 'name'))['Existing ID'])->toBe(1)
        ->and(array_column($journey['plan']['steps'], 'name'))->not->toContain('Evidence for the existing ID');
    $path = '/api/auth/journeys/'.$journey['id'].'/inventory-decision';
    $declined = $this->putJson($path, ['step_identity' => 'government_id:'.$owned->id, 'use_inventory' => false])->assertOk()->json('data');
    expect(array_column($declined['plan']['steps'], 'name'))->toContain('Evidence for the existing ID')
        ->and(array_count_values(array_column($declined['plan']['steps'], 'name'))['Existing ID'])->toBe(1);
});

it('shows a partially satisfied choose-two way without mixing alternatives', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    $other = Document::create(['name' => 'Other proof']);
    $third = Document::create(['name' => 'Third proof']);
    inventoryDecisionGroup($target, [$owned, $other, $third], 2);
    $resident->ownedDocuments()->attach($owned);
    $this->actingAs($resident);
    $plan = $this->postJson('/api/auth/roadmap-plan', ['target_government_id_ids' => [$target->id]])->assertOk()->json('data');
    $choice = collect($plan['steps'])->firstWhere('type', 'unresolved_requirement');
    expect(array_column($plan['steps'], 'name'))->toContain('Owned proof')
        ->and($choice['remaining_count'])->toBe(1)
        ->and(array_column($choice['suggestions'], 'name'))->toContain('Other proof', 'Third proof');
    expect(collect($plan['steps'])->firstWhere('name', 'Owned proof')['inventory_decision'])->toBeNull();
});

it('rejects inventory decisions from another account and unrelated items', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    $unrelated = Document::create(['name' => 'Unrelated proof']);
    app(CatalogPrerequisites::class)->save($target, [['type' => 'document', 'document_id' => $owned->id]]);
    $owner->ownedDocuments()->attach([$owned->id, $unrelated->id]);
    $journey = $this->actingAs($owner)->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $path = '/api/auth/journeys/'.$journey['id'].'/inventory-decision';
    $this->putJson($path, ['step_identity' => 'document:'.$unrelated->id, 'use_inventory' => true])->assertUnprocessable();
    $this->actingAs($other)->putJson($path, ['step_identity' => 'document:'.$owned->id, 'use_inventory' => true])->assertNotFound();
});

it('persists choices made while previewing and ignores unrelated inventory decisions', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    $unrelated = Document::create(['name' => 'Unrelated']);
    app(CatalogPrerequisites::class)->save($target, [['type' => 'document', 'document_id' => $owned->id]]);
    $resident->ownedDocuments()->attach([$owned->id, $unrelated->id]);
    $this->actingAs($resident);
    $payload = ['target_government_id_ids' => [$target->id], 'inventory_decisions' => [
        'document:'.$owned->id => true, 'document:'.$unrelated->id => true,
    ]];
    $preview = $this->postJson('/api/auth/roadmap-plan', $payload)->assertOk()->json('data');
    expect($preview['inventory_decisions'])->toBe(['document:'.$owned->id => true]);
    $journey = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    expect($journey['progress_percentage'])->toBe(50)
        ->and($journey['completed_step_identities'])->toBe(['document:'.$owned->id]);
    $reopened = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($reopened['progress_percentage'])->toBe(50)
        ->and($reopened['plan']['inventory_decisions'])->toBe(['document:'.$owned->id => true]);
});

it('invalidates saved confirmations when profile setup removes an inventory item', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    app(CatalogPrerequisites::class)->save($target, [['type' => 'document', 'document_id' => $owned->id]]);
    $resident->ownedDocuments()->attach($owned);
    $this->actingAs($resident);
    $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id],
        'inventory_decisions' => ['document:'.$owned->id => true]])->assertCreated();
    $setup = ['name' => 'Resident', 'date_of_birth' => '2000-01-01',
        'barangay_id' => Barangay::create(['name' => 'Test Barangay'])->id,
        'government_id_ids' => [], 'document_ids' => []];
    $this->postJson('/api/auth/profile-setup', $setup)->assertOk();
    $setup['document_ids'] = [$owned->id];
    $this->postJson('/api/auth/profile-setup', $setup)->assertOk();
    $journey = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($journey['progress_percentage'])->toBe(0)
        ->and($journey['plan']['steps'][0]['inventory_decision'])->toBeNull();
});

it('does not silently rebuild catalog guidance when inventory has not changed', function () {
    $resident = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Target']);
    $owned = Document::create(['name' => 'Owned proof']);
    $newEvidence = Document::create(['name' => 'New catalog evidence']);
    $catalog = app(CatalogPrerequisites::class);
    $catalog->save($target, [['type' => 'document', 'document_id' => $owned->id]]);
    $resident->ownedDocuments()->attach($owned);
    $this->actingAs($resident);
    $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id],
        'inventory_decisions' => ['document:'.$owned->id => true]])->assertCreated();
    $catalog->save($target, [
        ['type' => 'document', 'document_id' => $owned->id],
        ['type' => 'document', 'document_id' => $newEvidence->id],
    ]);
    $journey = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect(array_column($journey['plan']['steps'], 'name'))->not->toContain('New catalog evidence')
        ->and($journey['progress_percentage'])->toBe(50);
});
