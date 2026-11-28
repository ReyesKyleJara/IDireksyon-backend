<?php

use App\Models\ContentChangeLog;
use App\Models\Document;
use App\Models\GovernmentId;
use App\Models\Office;
use App\Models\OfficeSchedule;
use App\Models\User;
use App\Services\OfficeDeletion;
use Illuminate\Support\Facades\DB;

function deletableOffice(string $name = 'Duplicate branch'): Office
{
    $office = Office::create(['name' => $name]);
    $office->schedules()->create(['day_of_week' => 1, 'status' => 'open'])
        ->intervals()->create(['opens_at' => '08:00:00', 'closes_at' => '17:00:00']);

    return $office;
}

function officeVerificationRow(Office $office): void
{
    $record = GovernmentId::create(['name' => 'Verified Passport']);
    $user = User::factory()->create(['role' => 'researcher']);
    DB::table('catalog_agency_verifications')->insert([
        'verifiable_type' => GovernmentId::class,
        'verifiable_id' => $record->id,
        'agency_name' => 'Fixture Agency',
        'office_id' => $office->id,
        'method' => 'written_letter',
        'confirmed_aspects' => json_encode(['requirements']),
        'scope' => 'Fixture scope',
        'recorded_by' => $user->id,
        'recorded_by_name' => 'fixture-researcher',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function superAdmin(): User
{
    return User::factory()->create(['role' => 'super_admin']);
}

it('lets a super admin delete an unused office with its hours', function () {
    $office = deletableOffice();
    $this->actingAs(superAdmin());

    $this->delete(route('admin.offices.destroy', $office))
        ->assertRedirect(route('admin.offices.index'))
        ->assertSessionHas('success', 'Duplicate branch deleted.');

    expect(Office::find($office->id))->toBeNull()
        ->and(OfficeSchedule::where('office_id', $office->id)->exists())->toBeFalse()
        ->and(DB::table('office_schedule_intervals')->count())->toBe(0)
        ->and(ContentChangeLog::where('entity_type', 'office')->where('action', 'deleted')->where('entity_name', 'Duplicate branch')->exists())->toBeTrue();
});

it('offers Delete only to super admins', function (string $role, bool $sees) {
    $office = deletableOffice();
    $this->actingAs(User::factory()->create(['role' => $role]));

    foreach (['/admin/offices', "/admin/offices/{$office->id}/edit"] as $page) {
        $response = $this->get($page)->assertOk();
        $sees
            ? $response->assertSee('Delete')->assertSee(route('admin.offices.destroy', $office), false)
            : $response->assertDontSee('Delete');
    }
})->with([
    'super admin' => ['super_admin', true],
    'researcher' => ['researcher', true],
]);

it('lets researchers delete an office', function () {
    $office = deletableOffice();
    $this->actingAs(User::factory()->create(['role' => 'researcher']));
    $this->delete(route('admin.offices.destroy', $office))->assertSessionHasNoErrors();
    $this->assertModelMissing($office);
});

it('refuses guests', function () {
    $office = deletableOffice();

    $this->delete(route('admin.offices.destroy', $office))->assertRedirect();

    expect(Office::find($office->id))->not->toBeNull();
});

it('deletes a linked office and clears only its catalog references', function (string $type) {
    $office = deletableOffice();
    $record = $type === 'id' ? GovernmentId::create(['name' => 'Postal ID']) : Document::create(['name' => 'Birth Certificate']);
    $other = Office::create(['name' => 'Other branch']);
    $record->offices()->attach([$office->id, $other->id]);
    $set = $record->requirementSets()->create([
        'application_type' => 'new', 'applicant_type' => 'all',
        'request_channel' => ['office_ids' => [$office->id, $other->id], 'label' => 'Walk in'],
    ]);
    $record->update(['research_metadata' => [
        'status' => 'draft',
        'special_cases' => [['id' => 'fixture', 'office_ids' => [(string) $office->id]]],
    ]]);
    $this->actingAs(superAdmin());

    foreach (['/admin/offices', "/admin/offices/{$office->id}/edit"] as $page) {
        $this->get($page)->assertOk()
            ->assertSee('removes the office from linked IDs and documents')
            ->assertSee('Cancel')
            ->assertSee('Delete');
    }

    $this->delete(route('admin.offices.destroy', $office))
        ->assertRedirect(route('admin.offices.index'))
        ->assertSessionHasNoErrors();

    expect(Office::find($office->id))->toBeNull()
        ->and($record->fresh()->offices()->pluck('offices.id')->all())->toBe([$other->id])
        ->and($set->fresh()->request_channel)->toBe(['office_ids' => [$other->id], 'label' => 'Walk in'])
        ->and($record->fresh()->research_metadata['special_cases'][0]['office_ids'])->toBe([]);
})->with(['ID' => 'id', 'document' => 'document']);

it('removes links while keeping an office named in agency verification history', function () {
    $office = deletableOffice();
    officeVerificationRow($office);
    $record = GovernmentId::create(['name' => 'Linked ID']);
    $record->offices()->attach($office);
    $this->actingAs(User::factory()->create(['role' => 'researcher']));

    $this->delete(route('admin.offices.destroy', $office))->assertSessionHasNoErrors();
    $this->assertModelExists($office);
    expect($record->offices()->count())->toBe(0)
        ->and(DB::table('catalog_agency_verifications')->where('office_id', $office->id)->exists())->toBeTrue();
    $this->getJson('/api/offices')->assertJsonMissing(['name' => $office->name]);
});

it('stops showing a deleted office to residents', function () {
    $office = deletableOffice();
    $this->actingAs(superAdmin());
    $this->delete(route('admin.offices.destroy', $office))->assertRedirect();

    $this->getJson('/api/offices')->assertOk()->assertJsonMissing(['name' => 'Duplicate branch']);
});
