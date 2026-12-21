<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('mmwp_cases')->exists()) {
            return;
        }

        $now = now();
        $gradeId = DB::table('grade_levels')
            ->get(['id', 'name'])
            ->first(fn ($row) => preg_match('/\b(?:class|grade)\s*4\b/i', (string) $row->name) === 1
                || trim((string) $row->name) === '4')
            ?->id;

        $sort = 0;
        foreach ($this->cases() as $case) {
            $sort++;
            $slug = Str::slug($case['title']);
            $caseId = DB::table('mmwp_cases')->insertGetId([
                'slug' => $slug,
                'grade_level_id' => $gradeId,
                'syllabus_chapter_id' => null,
                'class_label' => 'Class 4',
                'chapter_label' => $case['chapter_label'],
                'topic' => $case['topic'],
                'title' => $case['title'],
                'stem' => $case['stem'],
                'difficulty' => $case['difficulty'],
                'status' => 'published',
                'sort_order' => $sort,
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $partRows = [];
            foreach ($case['parts'] as $index => $part) {
                $partRows[] = [
                    'mmwp_case_id' => $caseId,
                    'part_label' => $part['label'],
                    'question_text' => $part['question'],
                    'answer_format' => $part['answer_format'],
                    'correct_answer' => $part['correct_answer'],
                    'decimal_places' => $part['decimal_places'] ?? null,
                    'method_hint' => $part['method_hint'],
                    'explanation' => $part['explanation'],
                    'marks' => $part['marks'],
                    'sort_order' => $index + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('mmwp_parts')->insert($partRows);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cases(): array
    {
        return [
            ...$this->lcmCases(),
            ...$this->costumeCases(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lcmCases(): array
    {
        return [
            [
                'title' => 'Shepherd and the three gates',
                'topic' => 'LCM in equal groups',
                'chapter_label' => 'Factors and Multiples',
                'difficulty' => 'Hard',
                'stem' => 'A shepherd was taking his flock of sheep to graze in a nearby field. On the way he came across three successive crossings. The first crossing had 5 gates, the second had 3 gates, and the third had 2 gates. At each crossing the sheep were divided equally among all the gates, and no sheep was left behind.',
                'parts' => [
                    $this->part('(i)', 'The mathematical idea that gives the smallest possible flock is ____.', 'text', 'LCM', 'The smallest number that each group size divides exactly is the LCM.', 'Each gate count must divide the flock. The smallest such number is the LCM of 5, 3 and 2, so the idea is LCM.', 1),
                    $this->part('(ii)', 'Can the shepherd have 105 sheep? Write Yes or No: ____.', 'text', 'No', 'Check whether every gate count divides the flock.', '105 ÷ 5 = 21 and 105 ÷ 3 = 35, but 105 ÷ 2 = 52 remainder 1. So 105 cannot be divided equally at the last crossing. Answer: No.', 1),
                    $this->part('(iii)', 'If the flock has more than 70 sheep, the smallest possible number of sheep is ____.', 'integer', '90', 'List multiples of the LCM and pick the first one greater than 70.', 'LCM of 5, 3 and 2 is 30. Multiples: 30, 60, 90. The first greater than 70 is 90.', 2),
                    $this->part('(iv)', 'The smallest possible flock plus 10 sheep is divisible by 2, 3 and 5. Write Yes or No: ____.', 'text', 'No', 'Find the smallest flock first, add 10, then test each divisor.', 'Smallest flock is 30. 30 + 10 = 40. 40 ÷ 2 = 20, but 40 ÷ 3 leaves remainder 1. Answer: No.', 1),
                ],
            ],
            [
                'title' => 'Festival sweet boxes',
                'topic' => 'LCM in equal groups',
                'chapter_label' => 'Factors and Multiples',
                'difficulty' => 'Medium',
                'stem' => 'A sweet shop packs laddoos in boxes of 6, jalebis in boxes of 8, and barfis in boxes of 12. For a school stall, the teacher wants the same number of each sweet, using only full boxes and leaving none loose.',
                'parts' => [
                    $this->part('(i)', 'The smallest number of each sweet needed is ____.', 'integer', '24', 'The same count must be a multiple of each pack size. Use the LCM.', 'LCM of 6, 8 and 12 is 24. So 24 of each sweet is the smallest common count.', 1),
                    $this->part('(ii)', 'For 24 laddoos, the number of boxes of 6 is ____.', 'integer', '4', 'Divide the total by the pack size.', '24 ÷ 6 = 4 boxes.', 1),
                    $this->part('(iii)', 'If the teacher buys 48 of each sweet, the total number of boxes used is ____.', 'integer', '18', 'Find boxes for each sweet, then add.', '48 ÷ 6 = 8 laddoo boxes. 48 ÷ 8 = 6 jalebi boxes. 48 ÷ 12 = 4 barfi boxes. Total boxes = 8 + 6 + 4 = 18.', 2),
                ],
            ],
            [
                'title' => 'Three school bells',
                'topic' => 'LCM of time intervals',
                'chapter_label' => 'Factors and Multiples',
                'difficulty' => 'Medium',
                'stem' => 'In a school, the library bell rings every 12 minutes, the sports bell every 18 minutes, and the music bell every 24 minutes. All three bells rang together at 9:00 a.m.',
                'parts' => [
                    $this->part('(i)', 'The bells next ring together after ____ minutes.', 'integer', '72', 'The next common ringing time is the LCM of the three intervals.', '12 = 2 × 2 × 3. 18 = 2 × 3 × 3. 24 = 2 × 2 × 2 × 3. LCM = 2 × 2 × 2 × 3 × 3 = 72.', 1),
                    $this->part('(ii)', 'They next ring together at 10:____ a.m.', 'integer', '12', 'Add the LCM minutes to the start time.', '9:00 + 72 minutes = 10:12 a.m. The blank is 12.', 1),
                    $this->part('(iii)', 'From 9:00 a.m. to 12:00 noon, the bells ring together ____ times, counting 9:00 a.m.', 'integer', '3', 'Noon is 180 minutes after 9:00. Count how many 72-minute gaps fit, then include the start.', '180 ÷ 72 = 2 remainder 36. So they meet again at 72 and 144 minutes, plus the start at 0. Total times = 3.', 2),
                ],
            ],
            [
                'title' => 'Largest square tiles',
                'topic' => 'HCF for largest equal size',
                'chapter_label' => 'Factors and Multiples',
                'difficulty' => 'Medium',
                'stem' => 'A classroom floor is 12 m long and 8 m wide. The school wants to cover it with the largest possible square tiles of the same size, with no cutting.',
                'parts' => [
                    $this->part('(i)', 'The side of the largest square tile is ____ m.', 'integer', '4', 'The tile side must divide both the length and the breadth. Use the HCF.', 'HCF of 12 and 8 is 4. So the largest tile side is 4 m.', 1),
                    $this->part('(ii)', 'The number of tiles along the length is ____.', 'integer', '3', 'Divide the length by the tile side.', '12 ÷ 4 = 3 tiles.', 1),
                    $this->part('(iii)', 'The total number of tiles needed is ____.', 'integer', '6', 'Tiles along length × tiles along breadth.', 'Along breadth: 8 ÷ 4 = 2. Total tiles = 3 × 2 = 6.', 2),
                ],
            ],
            [
                'title' => 'Equal sports teams',
                'topic' => 'HCF for equal groups',
                'chapter_label' => 'Factors and Multiples',
                'difficulty' => 'Easy',
                'stem' => 'A coach has 18 footballs and 24 cones. She wants to make as many identical practice kits as possible. Each kit must have the same number of footballs and the same number of cones, and nothing should be left over.',
                'parts' => [
                    $this->part('(i)', 'The greatest number of identical kits is ____.', 'integer', '6', 'The greatest equal share is the HCF of the two counts.', 'HCF of 18 and 24 is 6. So she can make 6 kits.', 1),
                    $this->part('(ii)', 'Each kit gets ____ footballs.', 'integer', '3', 'Divide the footballs by the number of kits.', '18 ÷ 6 = 3 footballs in each kit.', 1),
                    $this->part('(iii)', 'Each kit gets ____ cones.', 'integer', '4', 'Divide the cones by the number of kits.', '24 ÷ 6 = 4 cones in each kit.', 1),
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function costumeCases(): array
    {
        return [
            [
                'title' => 'Costume rental for the class event',
                'topic' => 'Expressions and simple equations',
                'chapter_label' => 'Number Patterns and Expressions',
                'difficulty' => 'Hard',
                'stem' => 'A costume rental shop rents costumes for school events. The rent of one costume is ₹ (5x + 25). If 20 or more costumes are ordered, the owner gives a discount of ₹ 400 on the total rent. Delivery of any number of costumes costs ₹ (x − 6).',
                'parts' => [
                    $this->part('(i)', 'If the school orders 15 costumes, the rent expression excluding delivery is ____.', 'text', '75x+375', '15 is less than 20, so there is no discount. Multiply the rent of one costume by 15.', '15 × (5x + 25) = 75x + 375.', 1),
                    $this->part('(ii)', 'If x = 40, the rent of one costume is ₹ ____.', 'integer', '225', 'Substitute the given x into 5x + 25.', '5 × 40 + 25 = 200 + 25 = 225.', 1),
                    $this->part('(iii)', 'The school pays ₹ 2667 in all for 34 costumes, including delivery and the discount. The value of x is ____.', 'integer', '13', '34 costumes get the discount. Form the total: 34 rents − 400 + delivery = 2667.', '34(5x + 25) − 400 + (x − 6) = 2667. 170x + 850 − 400 + x − 6 = 2667. 171x + 444 = 2667. 171x = 2223. x = 13.', 2),
                    $this->part('(iv)', 'If the school pays ₹ 1825 in all for 10 costumes, including delivery and with no discount, the value of x is ____.', 'integer', '31', '10 costumes have no discount. Total = 10 rents + delivery.', '10(5x + 25) + (x − 6) = 1825. 50x + 250 + x − 6 = 1825. 51x + 244 = 1825. 51x = 1581. x = 31.', 2),
                ],
            ],
            [
                'title' => 'Notebook stall at the fair',
                'topic' => 'Expressions and simple equations',
                'chapter_label' => 'Number Patterns and Expressions',
                'difficulty' => 'Medium',
                'stem' => 'A fair stall sells notebooks for ₹ (2x + 5) each. If a class buys 12 or more notebooks, the stall gives a flat discount of ₹ 30. Packing the parcel costs ₹ (x − 2).',
                'parts' => [
                    $this->part('(i)', 'The cost of 8 notebooks, with no discount and no packing, is ____.', 'text', '16x+40', '8 is less than 12, so multiply the price of one notebook by 8.', '8 × (2x + 5) = 16x + 40.', 1),
                    $this->part('(ii)', 'If x = 10, one notebook costs ₹ ____.', 'integer', '25', 'Substitute x into 2x + 5.', '2 × 10 + 5 = 25.', 1),
                    $this->part('(iii)', 'A class pays ₹ 228 in all for 12 notebooks, including packing and the discount. The value of x is ____.', 'integer', '8', '12 notebooks get the discount. Total = 12 prices − 30 + packing.', '12(2x + 5) − 30 + (x − 2) = 228. 24x + 60 − 30 + x − 2 = 228. 25x + 28 = 228. 25x = 200. x = 8.', 2),
                ],
            ],
            [
                'title' => 'Lunch boxes for sports day',
                'topic' => 'Expressions and simple equations',
                'chapter_label' => 'Number Patterns and Expressions',
                'difficulty' => 'Medium',
                'stem' => 'A canteen sells lunch boxes for ₹ (3x + 10) each. If 15 or more boxes are ordered, the canteen gives a discount of ₹ 50 on the total. Delivery of the order costs ₹ (x + 2).',
                'parts' => [
                    $this->part('(i)', 'The cost of 10 lunch boxes, with no discount and no delivery, is ____.', 'text', '30x+100', '10 is less than 15, so multiply the price of one box by 10.', '10 × (3x + 10) = 30x + 100.', 1),
                    $this->part('(ii)', 'If x = 6, one lunch box costs ₹ ____.', 'integer', '28', 'Substitute x into 3x + 10.', '3 × 6 + 10 = 28.', 1),
                    $this->part('(iii)', 'The school pays ₹ 378 in all for 15 lunch boxes, including delivery and the discount. The value of x is ____.', 'integer', '6', '15 boxes get the discount. Total = 15 prices − 50 + delivery.', '15(3x + 10) − 50 + (x + 2) = 378. 45x + 150 − 50 + x + 2 = 378. 46x + 102 = 378. 46x = 276. x = 6.', 2),
                ],
            ],
            [
                'title' => 'Group bus tickets',
                'topic' => 'Expressions and simple equations',
                'chapter_label' => 'Number Patterns and Expressions',
                'difficulty' => 'Hard',
                'stem' => 'A travel desk sells bus tickets for ₹ (4x + 8) each. If 10 or more tickets are booked, the desk gives a discount of ₹ 40. A booking fee of ₹ (x − 1) is charged on every booking.',
                'parts' => [
                    $this->part('(i)', 'The cost of 6 tickets, with no discount and no booking fee, is ____.', 'text', '24x+48', '6 is less than 10, so multiply the ticket price by 6.', '6 × (4x + 8) = 24x + 48.', 1),
                    $this->part('(ii)', 'If x = 9, one ticket costs ₹ ____.', 'integer', '44', 'Substitute x into 4x + 8.', '4 × 9 + 8 = 44.', 1),
                    $this->part('(iii)', 'A group pays ₹ 408 in all for 10 tickets, including the booking fee and the discount. The value of x is ____.', 'integer', '9', '10 tickets get the discount. Total = 10 tickets − 40 + booking fee.', '10(4x + 8) − 40 + (x − 1) = 408. 40x + 80 − 40 + x − 1 = 408. 41x + 39 = 408. 41x = 369. x = 9.', 2),
                ],
            ],
            [
                'title' => 'Craft kits for the exhibition',
                'topic' => 'Expressions and simple equations',
                'chapter_label' => 'Number Patterns and Expressions',
                'difficulty' => 'Easy',
                'stem' => 'An art shop sells craft kits for ₹ (6x + 4) each. If 8 or more kits are bought, the shop gives a discount of ₹ 20. Wrapping the parcel costs ₹ (x + 3).',
                'parts' => [
                    $this->part('(i)', 'The cost of 5 kits, with no discount and no wrapping, is ____.', 'text', '30x+20', '5 is less than 8, so multiply the kit price by 5.', '5 × (6x + 4) = 30x + 20.', 1),
                    $this->part('(ii)', 'If x = 5, one kit costs ₹ ____.', 'integer', '34', 'Substitute x into 6x + 4.', '6 × 5 + 4 = 34.', 1),
                    $this->part('(iii)', 'A class pays ₹ 260 in all for 8 kits, including wrapping and the discount. The value of x is ____.', 'integer', '5', '8 kits get the discount. Total = 8 kits − 20 + wrapping.', '8(6x + 4) − 20 + (x + 3) = 260. 48x + 32 − 20 + x + 3 = 260. 49x + 15 = 260. 49x = 245. x = 5.', 2),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function part(
        string $label,
        string $question,
        string $format,
        string $answer,
        string $hint,
        string $explanation,
        int $marks,
    ): array {
        return [
            'label' => $label,
            'question' => $question,
            'answer_format' => $format,
            'correct_answer' => $answer,
            'method_hint' => $hint,
            'explanation' => $explanation,
            'marks' => $marks,
        ];
    }

    public function down(): void
    {
        $slugs = collect($this->cases())->map(fn ($case) => Str::slug($case['title']))->all();
        $ids = DB::table('mmwp_cases')->whereIn('slug', $slugs)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        DB::table('student_mmwp_progress')->whereIn('mmwp_case_id', $ids)->delete();
        DB::table('mmwp_parts')->whereIn('mmwp_case_id', $ids)->delete();
        DB::table('mmwp_cases')->whereIn('id', $ids)->delete();
    }
};
