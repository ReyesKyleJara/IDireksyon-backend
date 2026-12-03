<?php

use App\Models\Barangay;
use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\User;
use App\Models\Agency;

test('inventory exposes encoded issuing agencies without inventing missing names', function () {
    $resident = User::factory()->create();
    $agency = Agency::create(['name' => 'Encoded issuing agency']);
    $id = GovernmentId::create(['name' => 'Agency ID', 'agency_id' => $agency->id]);
    $document = Document::create(['name' => 'Agency document', 'agency_id' => $agency->id]);
    $legacy = Document::create(['name' => 'Legacy document', 'issued_by' => 'Encoded legacy issuer']);
    $missing = GovernmentId::create(['name' => 'No issuer']);
    $data = $this->actingAs($resident)->getJson('/api/auth/inventory')->assertOk()->json('data');
    $ids = collect($data['government_ids'])->keyBy('id');
    $documents = collect($data['documents'])->keyBy('id');
    expect($ids[$id->id]['issued_by'])->toBe($agency->name)
        ->and($documents[$document->id]['issued_by'])->toBe($agency->name)
        ->and($documents[$legacy->id]['issued_by'])->toBe('Encoded legacy issuer')
        ->and($ids[$missing->id]['issued_by'])->toBeNull();
});

test('inventory includes public catalog image URLs for IDs and documents', function () {
    $resident = User::factory()->create();
    $id = GovernmentId::create(['name' => 'Image ID']);
    $document = Document::create(['name' => 'Image document']);
    $id->forceFill(['image_path' => 'catalog-images/id-example.png'])->save();
    $document->forceFill(['image_path' => 'catalog-images/doc-example.png'])->save();
    $resident->ownedGovernmentIds()->attach($id);
    $resident->ownedDocuments()->attach($document);

    $response = $this->actingAs($resident)->getJson('/api/auth/inventory')->assertOk();
    $ids = collect($response->json('data.government_ids'))->keyBy('id');
    $documents = collect($response->json('data.documents'))->keyBy('id');
    expect($ids[$id->id]['image_url'])->toBe($id->image_url)
        ->and($documents[$document->id]['image_url'])->toBe($document->image_url)
        ->and($ids[$id->id])->not->toHaveKey('image_path')
        ->and($documents[$document->id])->not->toHaveKey('image_path');
});

test('resident setup persists only the authenticated users inventory', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $passport = GovernmentId::create([
        'name' => 'Passport',
    ]);

    $nationalId = GovernmentId::create([
        'name' => 'National ID',
    ]);

    $birthCertificate = Document::create([
        'name' => 'PSA Birth Certificate',
    ]);

    $token = $user->createToken('test')->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/auth/profile-setup', [
            'name' => 'Test Resident',
            'date_of_birth' => '2000-01-01',
            'barangay_id' => Barangay::create(['name' => 'Test Barangay'])->id,
            'government_id_ids' => [
                $passport->id,
                $nationalId->id,
            ],
            'document_ids' => [
                $birthCertificate->id,
            ],

            // Must not allow choosing another user.
            'user_id' => $other->id,
        ])
        ->assertOk();

    expect(
        $user->fresh()
            ->ownedGovernmentIds()
            ->pluck('government_ids.id')
            ->sort()
            ->values()
            ->all()
    )->toBe(
        collect([$passport->id, $nationalId->id])
            ->sort()
            ->values()
            ->all()
    );

    expect(
        $user->fresh()
            ->ownedDocuments()
            ->pluck('documents.id')
            ->values()
            ->all()
    )->toBe([$birthCertificate->id]);

    expect($user->fresh()->profile_setup_completed_at)
        ->not->toBeNull();

    expect($other->fresh()->profile_setup_completed_at)
        ->toBeNull();

    expect($other->ownedGovernmentIds()->count())
        ->toBe(0);

    expect($other->ownedDocuments()->count())
        ->toBe(0);
});

test('setup permits skipping both inventory steps and rejects invalid selections', function () {
    $user = User::factory()->create();

    $this->withToken(
        $user->createToken('test')->plainTextToken
    );

    $profile = [
        'name' => 'Test Resident',
        'date_of_birth' => '2000-01-01',
        'barangay_id' => Barangay::create(['name' => 'Test Barangay'])->id,
    ];

    $this->postJson('/api/auth/profile-setup', array_merge($profile, [
        'government_id_ids' => [999999],
        'document_ids' => [],
    ]))->assertUnprocessable()->assertJsonValidationErrors('government_id_ids.0');

    $this->postJson('/api/auth/profile-setup', array_merge($profile, [
        'government_id_ids' => [],
        'document_ids' => [],
    ]))->assertOk();

    expect($user->fresh()->ownedGovernmentIds()->count())
        ->toBe(0);

    expect($user->fresh()->ownedDocuments()->count())
        ->toBe(0);

    expect($user->fresh()->profile_setup_completed_at)
        ->not->toBeNull();
});

test('setup requires an active resident', function () {
    $this->postJson('/api/auth/profile-setup', [
        'government_id_ids' => [],
        'document_ids' => [],
    ])->assertUnauthorized();

    $user = User::factory()->create([
        'is_active' => false,
    ]);

    $this->withToken(
        $user->createToken('test')->plainTextToken
    )
        ->postJson('/api/auth/profile-setup', [
            'government_id_ids' => [],
            'document_ids' => [],
        ])
        ->assertForbidden();
});

test('profile responses use current inventory relationships without rewriting legacy resident data', function () {
    $user = User::factory()->create([
        'owned_ids' => ['Stale ID'],
        'owned_documents' => ['Stale document'],
        'password' => 'password123',
    ]);
    $other = User::factory()->create();
    $old = GovernmentId::create(['name' => 'Old selection']);
    $current = GovernmentId::create(['name' => 'Current ID']);
    $document = Document::create(['name' => 'Current document']);
    $user->ownedGovernmentIds()->attach($old);
    $other->ownedGovernmentIds()->attach($old);
    $this->actingAs($user);

    $this->putJson('/api/auth/inventory', [
        'government_id_ids' => [$current->id], 'document_ids' => [$document->id],
    ])->assertOk();
    $current->update(['name' => 'Renamed current ID']);

    $this->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('user.owned_ids', ['Renamed current ID'])
        ->assertJsonPath('user.owned_documents', ['Current document']);
    $this->postJson('/api/auth/login', ['identifier' => $user->email, 'password' => 'password123'])->assertOk()
        ->assertJsonPath('user.owned_ids', ['Renamed current ID'])
        ->assertJsonPath('user.owned_documents', ['Current document']);

    $this->putJson('/api/auth/inventory', ['government_id_ids' => [], 'document_ids' => []])->assertOk();
    $this->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('user.owned_ids', [])->assertJsonPath('user.owned_documents', []);
    expect($user->fresh()->owned_ids)->toBe(['Stale ID'])
        ->and($user->fresh()->owned_documents)->toBe(['Stale document'])
        ->and($other->ownedGovernmentIds()->pluck('government_ids.id')->all())->toBe([$old->id]);
});
