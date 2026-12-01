<?php

use App\Models\GovernmentId;
use App\Models\ResidentJourney;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('asks once for old completed targets and respects the response', function (bool $acquired) {
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Old ID']);
    $journey = ResidentJourney::create(['user_id' => $user->id, 'journey_key' => str_repeat('b', 64), 'plan' => [
        'target_government_id_ids' => [$target->id], 'target_document_ids' => [],
        'steps' => [['type' => 'government_id', 'id' => $target->id, 'name' => 'Old ID']],
    ]]);
    $identity = 'government_id:'.$target->id;
    DB::table('resident_journey_completions')->insert(['resident_journey_id' => $journey->id, 'step_identity' => $identity, 'completed_at' => now()]);
    Schema::drop('journey_inventory_reviews');
    (require database_path('migrations/2026_12_01_000000_create_journey_inventory_reviews.php'))->up();
    $this->actingAs($user)->getJson('/api/auth/journeys')->assertOk()->assertJsonPath('data.0.inventory_review_pending', [$identity]);
    $url = '/api/auth/journeys/'.$journey->id.'/inventory-review';
    $other = User::factory()->create();
    $this->actingAs($other)->putJson($url, ['step_identity' => $identity, 'acquired' => true])->assertNotFound();
    $this->actingAs($user)->putJson($url, ['step_identity' => $identity, 'acquired' => $acquired])
        ->assertOk()->assertJsonPath('data.inventory_review_pending', [])->assertJsonPath('inventory_updated', $acquired)
        ->assertJsonPath('data.progress_percentage', $acquired ? 100 : 0);
    expect($user->ownedGovernmentIds()->whereKey($target->id)->exists())->toBe($acquired);
    $this->putJson($url, ['step_identity' => $identity, 'acquired' => true])->assertUnprocessable();
    $this->getJson('/api/auth/journeys')->assertJsonPath('data.0.inventory_review_pending', []);
})->with([true, false]);
