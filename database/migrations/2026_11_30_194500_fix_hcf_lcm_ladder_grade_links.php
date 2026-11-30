<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $cardId = DB::table('mmm_cards')->where('slug', 'hcf-lcm-ladder')->value('id');
        if (! $cardId || ! DB::getSchemaBuilder()->hasTable('mmm_card_grade_level')) {
            return;
        }

        $gradeIds = $this->targetGradeIds();
        if ($gradeIds === []) {
            return;
        }

        $existing = DB::table('mmm_card_grade_level')
            ->where('mmm_card_id', $cardId)
            ->pluck('grade_level_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $rows = [];
        foreach ($gradeIds as $gradeId) {
            if (in_array((int) $gradeId, $existing, true)) {
                continue;
            }
            $rows[] = [
                'mmm_card_id' => $cardId,
                'grade_level_id' => (int) $gradeId,
            ];
        }

        if ($rows !== []) {
            DB::table('mmm_card_grade_level')->insert($rows);
        }
    }

    /**
     * @return list<int>
     */
    private function targetGradeIds(): array
    {
        if (! DB::getSchemaBuilder()->hasTable('grade_levels')) {
            return [];
        }

        $grades = DB::table('grade_levels')->get(['id', 'name']);

        $matched = $grades
            ->filter(function ($row) {
                $name = trim((string) $row->name);

                return preg_match('/\b(?:class|grade|std\.?|standard)\s*([5-8]|[Vv][Ii]{0,3}|[IVX]{1,4})\b/i', $name) === 1
                    || preg_match('/^(?:[5-8]|VIII|VII|VI|V)$/i', $name) === 1;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($matched !== []) {
            return $matched;
        }

        // Fallback: every active/known grade so the method is not invisible.
        return $grades->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function down(): void
    {
        // Keep class links; removing them would hide the method again.
    }
};
