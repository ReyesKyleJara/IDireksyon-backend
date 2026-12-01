<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;

it('saves scoped guide progress and reopens a milestone when a guide step is undone', function ($model, $targetField) {
    $user = User::factory()->create();
    $owner = $model::create(['name' => 'Guided entry']);
    $set = $owner->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $first = $set->applicationSteps()->create(['title' => 'Prepare', 'type' => 'general', 'sort_order' => 0]);
    $second = $set->applicationSteps()->create(['title' => 'Finish', 'type' => 'general', 'sort_order' => 1]);
    $this->actingAs($user);
    $journey = $this->postJson('/api/auth/journeys', [$targetField => [$owner->id]])->assertCreated()->json('data');
    $step = $journey['plan']['steps'][0];
    expect($step['application_steps'])->toHaveCount(2);
    $parent = $step['type'].':'.$owner->id;
    $one = $parent.':guide:'.$first->id;
    $two = $parent.':guide:'.$second->id;
    $url = '/api/auth/journeys/'.$journey['id'].'/completion';
    $first->update(['title' => 'Changed in CMS']);
    $this->getJson('/api/auth/journeys')->assertOk()->assertJsonPath('data.0.plan.steps.0.application_steps.0.title', 'Prepare');
    $this->putJson($url, ['step_identity' => $parent])->assertUnprocessable();
    $this->putJson($url, ['step_identity' => $one])->assertOk()->assertJsonPath('data.progress_percentage', 33);
    $this->putJson($url, ['step_identity' => $one])->assertOk();
    $this->assertDatabaseCount('resident_journey_completions', 1);
    $this->putJson($url, ['step_identity' => $parent.':guide:999999'])->assertUnprocessable();
    $this->putJson($url, ['step_identity' => $two])->assertOk()
        ->assertJsonPath('data.progress_percentage', 67)->assertJsonPath('data.completed_at', null);
    $this->assertDatabaseCount('resident_government_ids', 0);
    $this->assertDatabaseCount('resident_documents', 0);
    $this->putJson($url, ['step_identity' => $parent])->assertOk()->assertJsonPath('data.progress_percentage', 100)->assertJsonPath('inventory_updated', true);
    $inventoryType = $model === GovernmentId::class ? 'government_ids' : 'documents';
    $inventory = $this->getJson('/api/auth/inventory')->assertOk()->json('data.'.$inventoryType);
    expect(collect($inventory)->firstWhere('id', $owner->id)['owned'])->toBeTrue();
    $this->putJson($url, ['step_identity' => $parent])->assertOk()->assertJsonPath('inventory_updated', false);
    $this->putJson($url, ['step_identity' => $one, 'completed' => false])->assertOk()->assertJsonPath('data.progress_percentage', 33);
    $this->getJson('/api/auth/journeys')->assertOk()->assertJsonPath('data.0.completed_step_identities', [$two]);
    $this->assertDatabaseCount('resident_government_ids', $model === GovernmentId::class ? 1 : 0);
    $this->assertDatabaseCount('resident_documents', $model === Document::class ? 1 : 0);
    $this->actingAs(User::factory()->create())->putJson($url, ['step_identity' => $two])->assertNotFound();
})->with([[GovernmentId::class, 'target_government_id_ids'], [Document::class, 'target_document_ids']]);

it('does not turn optional request methods into trackable application steps', function () {
    $document = Document::create(['name' => 'Request a copy']);
    $set = $document->requirementSets()->create(['application_type' => 'copy', 'applicant_type' => 'all', 'request_channel' => ['label' => 'Online', 'channel' => 'online']]);
    $set->applicationSteps()->create(['title' => 'Optional method guide', 'type' => 'general']);
    $this->actingAs(User::factory()->create());
    $step = $this->postJson('/api/auth/journeys', ['target_document_ids' => [$document->id]])->assertCreated()->json('data.plan.steps.0');
    expect($step)->not->toHaveKey('application_steps')->not->toHaveKey('journey_path');
});
