<?php

use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function preparationItem($owner, array $attributes = [], $set = null)
{
    $set ??= $owner->requirementSets()->create(['application_type' => 'new', 'applicant_type' => 'all']);
    $group = $set->groups()->create(['title' => 'Supporting requirement', 'rule' => 'all']);
    $way = $group->ways()->create(['required_count' => 1]);
    $item = $group->items()->make([
        'requirement_way_id' => $way->id, 'type' => 'custom', 'custom_name' => 'Application form', ...$attributes,
    ]);
    $item->requirement_way_id = $way->id;
    $item->save();

    return $item;
}

dataset('preparation targets', [
    'ID' => [GovernmentId::class, 'government_id', 'resident_id_preparations'],
    'document' => [Document::class, 'document', 'resident_document_preparations'],
]);

it('autosaves preparation while preserving other inventory, applications and residents', function ($model, $type, $table) {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $target = $model::create(['name' => 'Target']);
    $another = $model::create(['name' => 'Another application']);
    $credential = GovernmentId::create(['name' => 'Owned credential']);
    $doc = Document::create(['name' => 'Owned document']);
    $user->ownedGovernmentIds()->attach($credential);
    $user->ownedDocuments()->attach($doc);
    $item = preparationItem($target);
    $linked = preparationItem($target, ['type' => 'government_id', 'government_id_id' => $credential->id]);
    $foreign = preparationItem($another);
    $url = "/api/auth/requirement-preparation/$type/$target->id";
    $token = $user->createToken('test')->plainTextToken;
    $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('data.items.0.item_id', $linked->id)->assertJsonPath('data.items.0.prepared', true);
    expect(DB::table($table)->count())->toBe(0);
    foreach ([true, false, true] as $prepared) {
        $this->putJson($url, ['item_id' => $item->id, 'prepared' => $prepared])
            ->assertOk()->assertJsonPath('data.items.0.prepared', $prepared);
    }
    $this->putJson($url, ['item_id' => $linked->id, 'prepared' => true])->assertOk();
    $this->putJson($url, ['item_id' => $linked->id, 'prepared' => false])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.0.prepared', true);
    expect(DB::table($table)->where('user_id', $user->id)->count())->toBe(2)
        ->and($user->ownedGovernmentIds()->pluck('government_ids.id')->all())->toBe([$credential->id])
        ->and($user->ownedDocuments()->pluck('documents.id')->all())->toBe([$doc->id]);
    $this->putJson($url, ['item_id' => $foreign->id, 'prepared' => true])->assertUnprocessable();
    $this->putJson($url, ['item_id' => $item->id, 'prepared' => true, 'user_id' => $other->id])->assertUnprocessable();
    $this->getJson("/api/auth/requirement-preparation/$type/$another->id")->assertOk()->assertJsonPath('data.items', []);
    app('auth')->forgetGuards();
    $this->withToken($other->createToken('test')->plainTextToken)->getJson($url)
        ->assertOk()->assertJsonPath('data.items', []);
})->with('preparation targets');

it('checking linked requirements adds both IDs and documents to My IDs and Docs and updates journeys', function ($model, $type, $table) {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $target = $model::create(['name' => 'Application target']);
    $credential = GovernmentId::create(['name' => 'Supporting ID']);
    $document = Document::create(['name' => 'Supporting document']);
    $idItem = preparationItem($target, ['type' => 'government_id', 'government_id_id' => $credential->id]);
    $set = $idItem->group->requirementSet;
    $docItem = preparationItem($target, ['type' => 'document', 'document_id' => $document->id], $set);
    $custom = preparationItem($target, [], $set);
    $payload = [$type === 'document' ? 'target_document_ids' : 'target_government_id_ids' => [$target->id]];
    $this->actingAs($user);
    $saved = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    $url = "/api/auth/requirement-preparation/$type/$target->id";
    foreach ([$idItem, $docItem] as $item) {
        $this->putJson($url, ['item_id' => $item->id, 'prepared' => true, 'add_to_inventory' => true])
            ->assertOk()->assertJsonPath('data.inventory_updated', true);
        $this->putJson($url, ['item_id' => $item->id, 'prepared' => true, 'add_to_inventory' => true])
            ->assertOk()->assertJsonPath('data.inventory_updated', false);
    }
    $inventory = $this->getJson('/api/auth/inventory')->assertOk()->json('data');
    expect(collect($inventory['government_ids'])->firstWhere('id', $credential->id)['owned'])->toBeTrue()
        ->and(collect($inventory['documents'])->firstWhere('id', $document->id)['owned'])->toBeTrue()
        ->and($other->ownedGovernmentIds()->count())->toBe(0)
        ->and($other->ownedDocuments()->count())->toBe(0);
    $updated = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    expect($updated['id'])->toBe($saved['id'])
        ->and($updated['completed_step_identities'])->toBe([])
        ->and($updated['progress_percentage'])->toBeLessThan(100);
    $owner = collect($updated['plan']['steps'])->first(fn ($step) => $step['type'] === $type && $step['id'] === $target->id);
    expect($owner['preparation_readiness']['prepared'])->toBe(2);
    $preview = $this->postJson('/api/auth/roadmap-plan', $payload)->assertOk()->json('data');
    $owner = collect($preview['steps'])->first(fn ($step) => $step['type'] === $type && $step['id'] === $target->id);
    expect($owner['preparation_readiness']['prepared'])->toBe(2);
    $this->putJson($url, ['item_id' => $idItem->id, 'prepared' => false])->assertOk()->assertJsonPath('data.inventory_updated', false);
    expect($user->ownedGovernmentIds()->whereKey($credential->id)->exists())->toBeTrue();
    $this->putJson($url, ['item_id' => $custom->id, 'prepared' => true])->assertOk()->assertJsonPath('data.inventory_updated', false);
    expect($user->ownedGovernmentIds()->count())->toBe(1)->and($user->ownedDocuments()->count())->toBe(1);
})->with('preparation targets');

it('requires an authenticated active resident and valid record/item inputs', function () {
    $target = GovernmentId::create(['name' => 'Target']);
    $url = "/api/auth/requirement-preparation/government_id/$target->id";
    $this->getJson($url)->assertUnauthorized();
    foreach ([['role' => 'researcher'], ['is_active' => false]] as $attributes) {
        $user = User::factory()->create($attributes);
        app('auth')->forgetGuards();
        $this->withToken($user->createToken('test')->plainTextToken)->getJson($url)->assertForbidden();
        $this->putJson($url, ['item_id' => 1, 'prepared' => true])->assertForbidden();
    }
    $user = User::factory()->create();
    app('auth')->forgetGuards();
    $this->withToken($user->createToken('test')->plainTextToken);
    $this->getJson('/api/auth/requirement-preparation/unknown/1')->assertNotFound();
    $this->getJson('/api/auth/requirement-preparation/government_id/999999')->assertNotFound();
    foreach ([[], ['item_id' => 999999, 'prepared' => true], ['item_id' => 1, 'prepared' => 'invalid']] as $data) {
        $this->putJson($url, $data)->assertUnprocessable();
    }
});

it('refreshes other saved journeys when a checked requirement becomes an owned target', function () {
    $user = User::factory()->create();
    $application = GovernmentId::create(['name' => 'Application']);
    $credential = GovernmentId::create(['name' => 'Supporting ID']);
    $item = preparationItem($application, ['type' => 'government_id', 'government_id_id' => $credential->id]);
    $this->actingAs($user);
    $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$application->id]])->assertCreated();
    $this->postJson('/api/auth/journeys', ['target_government_id_ids' => [$credential->id]])->assertCreated();
    $this->putJson("/api/auth/requirement-preparation/government_id/$application->id", [
        'item_id' => $item->id, 'prepared' => true, 'add_to_inventory' => true,
    ])->assertOk()->assertJsonPath('data.inventory_updated', true);
    $rows = $this->getJson('/api/auth/journeys')->assertOk()->json('data');
    $applicationStep = collect($rows[0]['plan']['steps'])->firstWhere('id', $application->id);
    expect($applicationStep['preparation_readiness']['prepared'])->toBe(1)
        ->and($rows[0]['completed_step_identities'])->toBe([])
        ->and($rows[1]['plan']['steps'][0]['already_owned'])->toBeTrue();
    $preview = $this->postJson('/api/auth/roadmap-plan', ['target_government_id_ids' => [$credential->id]])->assertOk()->json('data');
    expect($preview['steps'][0]['already_owned'])->toBeTrue();
});

it('keeps a checked linked requirement in the journey without adding it to inventory when declined', function () {
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Application']);
    $evidence = Document::create(['name' => 'Birth certificate']);
    $item = preparationItem($target, ['type' => 'document', 'document_id' => $evidence->id]);
    $this->actingAs($user);
    $payload = ['target_government_id_ids' => [$target->id]];
    $saved = $this->postJson('/api/auth/journeys', $payload)->assertCreated()->json('data');
    $url = "/api/auth/requirement-preparation/government_id/$target->id";
    $this->putJson($url, ['item_id' => $item->id, 'prepared' => true, 'add_to_inventory' => false])
        ->assertOk()->assertJsonPath('data.inventory_updated', false);
    expect($user->ownedDocuments()->count())->toBe(0);
    $updated = $this->getJson('/api/auth/journeys')->assertOk()->json('data.0');
    $owner = collect($updated['plan']['steps'])->firstWhere('id', $target->id);
    expect($updated['id'])->toBe($saved['id'])
        ->and($owner['preparation_readiness']['prepared'])->toBe(1)
        ->and($updated['completed_step_identities'])->toBe([]);
    $this->putJson($url, ['item_id' => $item->id, 'prepared' => false, 'add_to_inventory' => true])
        ->assertOk()->assertJsonPath('data.inventory_updated', false);
    expect($user->ownedDocuments()->count())->toBe(0);
});

it('uses separate foreign-keyed item namespaces and cascades preparation cleanup', function () {
    $user = User::factory()->create();
    $id = GovernmentId::create(['name' => 'ID target']);
    $doc = Document::create(['name' => 'Document target']);
    $idItem = preparationItem($id);
    $docItem = preparationItem($doc);
    app('auth')->forgetGuards();
    $this->withToken($user->createToken('test')->plainTextToken);
    $this->putJson("/api/auth/requirement-preparation/government_id/$id->id", ['item_id' => $idItem->id, 'prepared' => true])->assertOk();
    $this->getJson("/api/auth/requirement-preparation/document/$doc->id")->assertOk()->assertJsonPath('data.items', []);
    $this->putJson("/api/auth/requirement-preparation/document/$doc->id", ['item_id' => $docItem->id, 'prepared' => true])->assertOk();
    $idItem->delete();
    expect(DB::table('resident_id_preparations')->count())->toBe(0)
        ->and(DB::table('resident_document_preparations')->count())->toBe(1);
    $user->delete();
    expect(DB::table('resident_document_preparations')->count())->toBe(0);
});

it('rolls back only preparation tables and can recreate them without changing inventory', function () {
    $user = User::factory()->create();
    $id = GovernmentId::create(['name' => 'Owned ID']);
    $user->ownedGovernmentIds()->attach($id);
    $migration = require database_path('migrations/2026_11_03_000000_create_resident_requirement_preparation_tables.php');
    $migration->down();
    expect(Schema::hasTable('resident_id_preparations'))->toBeFalse()
        ->and(Schema::hasTable('resident_document_preparations'))->toBeFalse()
        ->and($user->ownedGovernmentIds()->pluck('government_ids.id')->all())->toBe([$id->id]);
    $migration->up();
    expect(Schema::hasTable('resident_id_preparations'))->toBeTrue()
        ->and(DB::table('resident_id_preparations')->count())->toBe(0);
});

it('checks linked owned documents by default and preserves explicit unchecked choices', function () {
    $user = User::factory()->create();
    $target = GovernmentId::create(['name' => 'Application']);
    $document = Document::create(['name' => 'Birth certificate']);
    $user->ownedDocuments()->attach($document);
    $item = preparationItem($target, ['type' => 'document', 'document_id' => $document->id]);
    $url = "/api/auth/requirement-preparation/government_id/$target->id";
    $this->withToken($user->createToken('test')->plainTextToken)->getJson($url)
        ->assertOk()->assertJsonPath('data.items.0.item_id', $item->id)->assertJsonPath('data.items.0.prepared', true);
    $this->putJson($url, ['item_id' => $item->id, 'prepared' => true])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.prepared', true);
    $this->putJson($url, ['item_id' => $item->id, 'prepared' => false])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.prepared', false);
    expect($user->ownedDocuments()->pluck('documents.id')->all())->toBe([$document->id]);
});
