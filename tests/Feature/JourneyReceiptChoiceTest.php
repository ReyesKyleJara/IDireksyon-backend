<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;

it('finishes a received ID or document independently of saving it to Inventory', function (string $model, string $field, bool $add) {
    $user = User::factory()->create();
    $target = $model::create(['name' => 'Received credential']);
    $set = $target->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $guide = $set->applicationSteps()->create(['title' => 'Submit application', 'type' => 'general', 'sort_order' => 0]);
    $this->actingAs($user);
    $saved = $this->postJson('/api/auth/journeys', [$field => [$target->id]])->assertCreated()->json('data');
    $identity = ($model === Document::class ? 'document:' : 'government_id:').$target->id;
    $url = '/api/auth/journeys/'.$saved['id'].'/completion';
    $this->putJson($url, ['step_identity' => $identity, 'add_to_inventory' => $add])->assertUnprocessable();
    $this->putJson($url, ['step_identity' => $identity.':guide:'.$guide->id, 'add_to_inventory' => true])->assertOk();
    $this->assertDatabaseCount('resident_government_ids', 0);
    $this->assertDatabaseCount('resident_documents', 0);
    $this->putJson($url, ['step_identity' => $identity, 'add_to_inventory' => $add])->assertOk()
        ->assertJsonPath('inventory_updated', $add)->assertJsonPath('data.progress_percentage', 100);
    $reopened = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($reopened['completed_at'])->not->toBeNull();
    expect($reopened['inventory_review_pending'])->toBe([]);
    expect($reopened['completed_step_identities'])->toContain($identity);
    $relation = $model === Document::class ? $user->ownedDocuments() : $user->ownedGovernmentIds();
    expect($relation->whereKey($target->id)->exists())->toBe($add);
    // Repeated receipt does not override the original Inventory decision.
    $this->putJson($url, ['step_identity' => $identity, 'add_to_inventory' => ! $add])->assertOk()
        ->assertJsonPath('inventory_updated', false)->assertJsonPath('data.progress_percentage', 100);
    expect($relation->whereKey($target->id)->exists())->toBe($add);
})->with([
    [GovernmentId::class, 'target_government_id_ids', true],
    [GovernmentId::class, 'target_government_id_ids', false],
    [Document::class, 'target_document_ids', true],
    [Document::class, 'target_document_ids', false],
]);

it('does not remove existing Inventory evidence when saving is declined', function () {
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Existing evidence']);
    $this->actingAs($user);
    $saved = $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$target->id]])->assertCreated()->json('data');
    $user->ownedGovernmentIds()->attach($target);
    $this->putJson('/api/auth/journeys/'.$saved['id'].'/completion', [
        'step_identity' => 'government_id:'.$target->id, 'add_to_inventory' => false,
    ])->assertOk()->assertJsonPath('data.progress_percentage', 100);
    expect($user->ownedGovernmentIds()->whereKey($target->id)->exists())->toBeTrue();
});
