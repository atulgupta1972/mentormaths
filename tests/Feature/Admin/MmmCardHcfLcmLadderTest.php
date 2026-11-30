<?php

namespace Tests\Feature\Admin;

use App\Models\MmmCard;
use App\Models\User;
use App\Services\MmmCardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MmmCardHcfLcmLadderTest extends TestCase
{
    use RefreshDatabase;

    public function test_hcf_lcm_ladder_card_checks_rows_then_answers(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $card = MmmCard::query()->where('slug', 'hcf-lcm-ladder')->firstOrFail();

        $this->assertSame(MmmCard::KIND_HCF_LCM_LADDER, $card->kind);
        $this->assertSame('HCF & LCM', $card->sub_heading);
        $this->assertCount(10, $card->exercises);

        $demo = $card->exercises()->where('sort_order', 1)->firstOrFail();
        $payload = app(MmmCardService::class)->exercisePayload($demo);
        $this->assertSame('hcf_lcm_ladder', $payload['play_kind']);
        $this->assertSame([12, 18], $payload['hcf_lcm_ladder']['numbers']);

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'divide',
                'values' => [
                    'rows' => [
                        ['d' => '2', 'a' => '6', 'b' => '9'],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('next_action', 'divide');

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'divide',
                'values' => [
                    'rows' => [
                        ['d' => '2', 'a' => '6', 'b' => '9'],
                        ['d' => '3', 'a' => '2', 'b' => '3'],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('next_action', 'stop');

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'stop',
                'value' => 'no_common',
                'values' => [
                    'rows' => [
                        ['d' => '2', 'a' => '6', 'b' => '9'],
                        ['d' => '3', 'a' => '2', 'b' => '3'],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('next_action', 'hcf');

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'hcf',
                'value' => '6',
                'values' => ['hcf' => '6'],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('next_action', 'lcm');

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'lcm',
                'value' => '36',
                'values' => ['lcm' => '36'],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('all_ok', true);

        $this->actingAs($admin)
            ->get(route('admin.mmm-cards.play', ['mmmCard' => $card, 'exercise' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/MmmCards/Play')
                ->where('exercise.play_kind', 'hcf_lcm_ladder'));
    }

    public function test_hcf_lcm_ladder_accepts_a_bigger_common_divisor_in_one_row(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $card = MmmCard::query()->where('slug', 'hcf-lcm-ladder')->firstOrFail();
        $demo = $card->exercises()->where('sort_order', 1)->firstOrFail();

        $this->actingAs($admin)
            ->postJson(route('admin.mmm-cards.check', $card), [
                'exercise_id' => $demo->id,
                'step_key' => 'divide',
                'values' => [
                    'rows' => [
                        ['d' => '6', 'a' => '2', 'b' => '3'],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('next_action', 'stop');
    }
}
