<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\TrainingTier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SystemSettingTierCapacityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guest_cannot_access_settings_or_update_tier_capacities(): void
    {
        $this->get('/settings')->assertRedirect('/login');
        $this->post('/settings/tier-capacities', [])->assertRedirect('/login');
    }

    public function test_non_admin_user_cannot_access_settings_or_update_tier_capacities(): void
    {
        $trainer = User::where('email', 'trainer.khordha@osdp.gov.in')->first();
        if (!$trainer) {
            $trainer = User::whereDoesntHave('roles', fn ($q) => $q->where('name', 'super-admin'))->first();
        }
        $this->assertNotNull($trainer);

        $this->actingAs($trainer)->get('/settings')->assertStatus(403);
        $this->actingAs($trainer)->post('/settings/tier-capacities', [
            'tier_batch_sizes' => [1 => 25],
        ])->assertStatus(403);
    }

    public function test_admin_can_view_tier_batch_capacity_card_on_settings_page(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $this->assertNotNull($admin);

        $response = $this->actingAs($admin)->get('/settings');
        $response->assertStatus(200);
        $response->assertSee('Batch Participant Count by Training Tier');

        foreach (TrainingTier::orderBy('id')->get() as $tier) {
            $response->assertSee($tier->name);
            $response->assertSee((string) $tier->target_batch_size);
        }
    }

    public function test_admin_can_update_batch_participant_count_by_tier(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $this->assertNotNull($admin);

        $tiers = TrainingTier::orderBy('id')->get();
        $this->assertNotEmpty($tiers);

        $payload = [];
        foreach ($tiers as $index => $tier) {
            $payload[$tier->id] = 35 + ($index * 5);
        }

        $response = $this->actingAs($admin)->post('/settings/tier-capacities', [
            'tier_batch_sizes' => $payload,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status', 'Batch participant counts by training tier updated successfully.');

        foreach ($tiers as $index => $tier) {
            $this->assertDatabaseHas('training_tiers', [
                'id' => $tier->id,
                'target_batch_size' => 35 + ($index * 5),
            ]);
        }

        $this->assertTrue(
            AuditLog::where('event', 'tier_batch_capacities_updated')
                ->where('user_id', $admin->id)
                ->exists()
        );
    }

    public function test_tier_batch_capacity_validation_rejects_invalid_counts(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $this->assertNotNull($admin);

        $tier = TrainingTier::first();
        $this->assertNotNull($tier);

        $response = $this->actingAs($admin)->post('/settings/tier-capacities', [
            'tier_batch_sizes' => [
                $tier->id => 0,
            ],
        ]);

        $response->assertSessionHasErrors("tier_batch_sizes.{$tier->id}");

        $responseMax = $this->actingAs($admin)->post('/settings/tier-capacities', [
            'tier_batch_sizes' => [
                $tier->id => 501,
            ],
        ]);

        $responseMax->assertSessionHasErrors("tier_batch_sizes.{$tier->id}");
    }
}
