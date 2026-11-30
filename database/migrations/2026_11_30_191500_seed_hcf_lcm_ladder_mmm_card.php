<?php

use App\Support\ConceptBranch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('mmm_cards')->where('slug', 'hcf-lcm-ladder')->exists()) {
            return;
        }

        $now = now();
        $headId = $this->headId($now);

        $cardId = DB::table('mmm_cards')->insertGetId([
            'slug' => 'hcf-lcm-ladder',
            'title' => 'HCF & LCM — ladder method',
            'heading' => 'HCF & LCM — ladder method',
            'chapter_head_id' => $headId,
            'sub_heading' => 'HCF & LCM',
            'kind' => 'hcf_lcm_ladder',
            'status' => 'published',
            'accent' => 'teal',
            'method_blurb' => 'Write both numbers. Divide by a common factor (prefer the smallest common prime). Write both quotients. Repeat until the bottom pair has no common factor — mark No common. HCF = product of the left-side divisors. LCM = left divisors × the two bottom numbers. One ladder gives both answers.',
            'table_schema' => json_encode(['columns' => [], 'rows' => []]),
            'sort_order' => 42,
            'created_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $rows = [];
        foreach ($this->exercises() as $index => $exercise) {
            $rows[] = [
                'mmm_card_id' => $cardId,
                'sort_order' => $index + 1,
                'difficulty' => $exercise['demo'] ? 'demo' : 'easy',
                'is_demo' => $exercise['demo'],
                'question_text' => $exercise['title'],
                'answers' => json_encode([
                    'mode' => 'hcf_lcm_ladder',
                    'play' => $exercise['play'],
                    'check' => $exercise['check'],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('mmm_card_exercises')->insert($rows);

        if (DB::getSchemaBuilder()->hasTable('mmm_card_grade_level') && DB::getSchemaBuilder()->hasTable('grade_levels')) {
            $grades = DB::table('grade_levels')->get(['id', 'name']);
            $gradeIds = $grades
                ->filter(function ($row) {
                    $name = trim((string) $row->name);

                    return preg_match('/\b(?:class|grade|std\.?|standard)\s*([5-8]|[Vv][Ii]{0,3}|[IVX]{1,4})\b/i', $name) === 1
                        || preg_match('/^(?:[5-8]|VIII|VII|VI|V)$/i', $name) === 1;
                })
                ->pluck('id')
                ->all();
            // If names do not match, still attach every grade so students can open the method.
            if ($gradeIds === []) {
                $gradeIds = $grades->pluck('id')->all();
            }
            foreach ($gradeIds as $gradeId) {
                DB::table('mmm_card_grade_level')->insert([
                    'mmm_card_id' => $cardId,
                    'grade_level_id' => $gradeId,
                ]);
            }
        }
    }

    /**
     * @return list<array{demo: bool, title: string, play: array<string, mixed>, check: array<string, int>}>
     */
    private function exercises(): array
    {
        $make = function (
            bool $demo,
            string $title,
            int $a,
            int $b,
            string $story,
            ?string $dividePrompt = null,
        ): array {
            $hcf = $this->gcd($a, $b);
            $lcm = intdiv($a, $hcf) * $b;

            return [
                'demo' => $demo,
                'title' => $title,
                'play' => [
                    'numbers' => [$a, $b],
                    'story' => $story,
                    'divide_prompt' => $dividePrompt
                        ?? 'Write a common factor on the left (smallest common prime is best), then both quotients.',
                    'stop_prompt' => 'Bottom numbers share no factor greater than 1. Tap No common.',
                    'hcf_prompt' => 'HCF = multiply the circled left-side divisors. Write the HCF.',
                    'lcm_prompt' => 'LCM = left divisors × the two bottom numbers. Write the LCM.',
                    'divide_ok' => 'That row is right. Keep going until there is no common factor.',
                    'stop_ok' => 'No common factor left. Now multiply the left side for HCF.',
                    'hcf_ok' => 'HCF done. Now multiply left side × bottom numbers for LCM.',
                    'lcm_ok' => 'One ladder — both answers. Well done.',
                ],
                'check' => [
                    'hcf' => $hcf,
                    'lcm' => $lcm,
                ],
            ];
        };

        return [
            $make(
                true,
                'Demo — 12 and 18',
                12,
                18,
                'Find HCF and LCM of 12 and 18 with one ladder. Example path: ÷2 → 6, 9 then ÷3 → 2, 3 → No common. HCF = 2 × 3. LCM = 2 × 3 × 2 × 3.',
                'Smallest common prime of 12 and 18? Write it on the left, then both quotients.',
            ),
            $make(false, '8 and 12', 8, 12, 'Ladder for 8 and 12. Find HCF and LCM.'),
            $make(false, '10 and 15', 10, 15, 'Ladder for 10 and 15. Find HCF and LCM.'),
            $make(false, '16 and 24', 16, 24, 'Ladder for 16 and 24. Find HCF and LCM.'),
            $make(false, '9 and 12', 9, 12, 'Ladder for 9 and 12. Find HCF and LCM.'),
            $make(false, '14 and 21', 14, 21, 'Ladder for 14 and 21. Find HCF and LCM.'),
            $make(false, '18 and 24', 18, 24, 'Ladder for 18 and 24. Find HCF and LCM.'),
            $make(false, '20 and 30', 20, 30, 'Ladder for 20 and 30. Find HCF and LCM.'),
            $make(false, '36 and 48', 36, 48, 'Ladder for 36 and 48. A longer ladder — keep dividing until No common.'),
            $make(
                false,
                'Bells — 12 and 18 minutes',
                12,
                18,
                'Two bells ring every 12 and 18 minutes. Use the ladder: HCF is the greatest time-block that fits both; LCM is when they next ring together.',
            ),
        ];
    }

    private function gcd(int $a, int $b): int
    {
        $a = abs($a);
        $b = abs($b);
        while ($b !== 0) {
            $t = $b;
            $b = $a % $b;
            $a = $t;
        }

        return $a;
    }

    private function headId($now): int
    {
        $head = DB::table('chapter_heads')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->first(function ($row) {
                $name = (string) $row->name;

                return preg_match('/hcf|lcm|factor|multiple|number system|prime/i', $name) === 1;
            });

        if ($head) {
            return (int) $head->id;
        }

        $name = 'HCF & LCM';

        return (int) DB::table('chapter_heads')->insertGetId([
            'name' => $name,
            'branch' => ConceptBranch::guessFromName($name),
            'sort_order' => ((int) DB::table('chapter_heads')->max('sort_order')) + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $cardId = DB::table('mmm_cards')->where('slug', 'hcf-lcm-ladder')->value('id');
        if (! $cardId) {
            return;
        }

        DB::table('student_mmm_progress')->where('mmm_card_id', $cardId)->delete();
        DB::table('mmm_card_syllabus_chapter')->where('mmm_card_id', $cardId)->delete();
        if (DB::getSchemaBuilder()->hasTable('mmm_card_grade_level')) {
            DB::table('mmm_card_grade_level')->where('mmm_card_id', $cardId)->delete();
        }
        DB::table('mmm_card_exercises')->where('mmm_card_id', $cardId)->delete();
        DB::table('mmm_cards')->where('id', $cardId)->delete();
    }
};
