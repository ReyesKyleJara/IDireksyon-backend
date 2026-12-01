<?php

use App\Models\ResidentJourney;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('journey_inventory_reviews', function (Blueprint $table) {
            $table->foreignId('resident_journey_id')->constrained()->cascadeOnDelete();
            $table->string('step_identity', 255);
            $table->primary(['resident_journey_id', 'step_identity']);
        });
        ResidentJourney::query()->with('user')->orderBy('id')->chunkById(100, function ($journeys) {
            foreach ($journeys as $journey) {
                $state = $journey->present();
                if (! $state['completed_at']) continue;
                $user = $journey->user;
                if (! $user) continue;
                foreach ($state['plan']['steps'] as $step) {
                    $type = $step['type'] ?? null;
                    $id = $step['id'] ?? null;
                    $targets = $type === 'government_id' ? ($journey->plan['target_government_id_ids'] ?? []) : ($journey->plan['target_document_ids'] ?? []);
                    if (! in_array($type, ['government_id', 'document'], true) || ! in_array($id, $targets) || ! in_array($type.':'.$id, $state['completed_step_identities'], true)) continue;
                    $owned = $type === 'government_id' ? $user->ownedGovernmentIds() : $user->ownedDocuments();
                    if (! $owned->whereKey($id)->exists()) {
                        DB::table('journey_inventory_reviews')->insertOrIgnore(['resident_journey_id' => $journey->id, 'step_identity' => $type.':'.$id]);
                    }
                }
            }
        });
    }

    public function down(): void { Schema::dropIfExists('journey_inventory_reviews'); }
};
