<?php

namespace Tests\Feature\Admin;

use App\Models\MmwpCase;
use App\Models\User;
use App\Services\MmwpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MmwpBankTest extends TestCase
{
    use RefreshDatabase;

    public function test_starter_bank_has_ten_case_studies(): void
    {
        $this->assertSame(10, MmwpCase::query()->count());
        $shepherd = MmwpCase::query()->where('slug', 'shepherd-and-the-three-gates')->firstOrFail();
        $this->assertCount(4, $shepherd->parts);
        $this->assertSame('90', $shepherd->parts()->where('part_label', '(iii)')->value('correct_answer'));
    }

    public function test_prompt_asks_for_five_cases_and_fill_blanks(): void
    {
        $prompt = app(MmwpService::class)->cursorPrompt(null, ['total' => 5]);

        $this->assertStringContainsString('exactly 5 MMWP cases', $prompt);
        $this->assertStringContainsString('____', $prompt);
        $this->assertStringContainsString('"cases"', $prompt);
    }

    public function test_admin_can_import_and_preview_a_case(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Imported tile case',
                        'topic' => 'HCF',
                        'difficulty' => 'Medium',
                        'stem' => 'A floor is 9 m by 6 m.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The largest tile side is ____ m.',
                                'answer_format' => 'integer',
                                'correct_answer' => '3',
                                'method_hint' => 'Use HCF.',
                                'explanation' => 'HCF of 9 and 6 is 3.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The number of tiles is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '6',
                                'method_hint' => 'Count tiles both ways.',
                                'explanation' => '3 by 2 tiles = 6.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $case = MmwpCase::query()->where('title', 'Imported tile case')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.mmwp.play', $case))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Play')
                ->has('case.parts', 2));

        $partIds = $case->parts()->pluck('id')->all();
        $this->actingAs($admin)
            ->postJson(route('admin.mmwp.check', $case), [
                'answers' => [
                    $partIds[0] => '3',
                    $partIds[1] => '6',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('all_ok', true);
    }
}
