<?php

namespace App\Services;

use App\Models\Student;
use App\Models\StudentEnrollment;
use Barryvdh\DomPDF\Facade\Pdf;

class StudyPlanPerformancePdfService
{
    public function __construct(
        private ClassCoverageService $coverageService,
    ) {}

    /**
     * @param  array<string, mixed>  $summary
     */
    public function render(array $summary): string
    {
        return Pdf::loadView('reports.study-plan-performance-pdf', [
            'summary' => $summary,
        ])->setPaper('a4', 'landscape')->output();
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function filename(Student $student, array $summary): string
    {
        $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($student->name)) ?: 'student';
        $asOf = preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) ($summary['as_of_label'] ?? now()->toDateString()))) ?: 'today';

        return "study-plan-{$slug}-{$asOf}.pdf";
    }

    /**
     * Build chapter table rows from coverage for Studied / Under study chapters.
     *
     * @return list<array<string, mixed>>
     */
    public function chapterRowsForEnrollment(StudentEnrollment $enrollment): array
    {
        $coverage = $this->coverageService->forEnrollment($enrollment);
        $rows = [];

        foreach ($coverage['chapters'] ?? [] as $chapter) {
            if (! ($chapter['studied'] ?? false) && ! ($chapter['under_study'] ?? false)) {
                continue;
            }

            $performance = is_array($chapter['performance'] ?? null) ? $chapter['performance'] : [];
            $concept = is_array($chapter['concept_learn'] ?? null) ? $chapter['concept_learn'] : null;
            $number = trim((string) ($chapter['chapter_number'] ?? ''));
            $chLabel = $number !== ''
                ? (str_starts_with(strtolower($number), 'ch') ? $number : 'Ch '.$number)
                : '—';

            $completionPct = $performance['completionPct'] ?? $performance['completion_pct'] ?? null;
            $scorePct = $performance['scorePct'] ?? $performance['score_pct'] ?? null;
            $done = (int) ($performance['done'] ?? 0);
            $total = (int) ($performance['total'] ?? 0);
            $correct = (int) ($performance['correct'] ?? $performance['scoredCount'] ?? $performance['scored_count'] ?? 0);

            $revisionDone = (int) ($performance['revisionDone'] ?? $performance['revision_done'] ?? 0);
            $revisionTotal = (int) ($performance['revisionTotal'] ?? $performance['revision_total'] ?? 0);
            $revisionCorrect = (int) ($performance['revisionCorrect'] ?? $performance['revision_correct'] ?? 0);
            $revisionCompletionPct = $performance['revisionCompletionPct'] ?? $performance['revision_completion_pct'] ?? null;
            $revisionScorePct = $performance['revisionScorePct'] ?? $performance['revision_score_pct'] ?? null;

            $term = $chapter['term'] ?? null;
            $conceptLabel = 'Not done';
            if ($concept) {
                $cardsDone = (int) ($concept['cards_completed'] ?? 0);
                $cardsTotal = (int) ($concept['cards_total'] ?? 0);
                if (($concept['status'] ?? '') === 'completed') {
                    $conceptLabel = 'Done';
                } elseif ($cardsTotal > 0) {
                    $conceptLabel = $cardsDone.'/'.$cardsTotal;
                } elseif (filled($concept['status_label'] ?? null)) {
                    $conceptLabel = (string) $concept['status_label'];
                }
            }

            $rows[] = [
                'chapter_number' => $chLabel,
                'name' => (string) ($chapter['name'] ?? 'Chapter'),
                'topics' => (string) ($chapter['topics_label'] ?? $chapter['topic_summary'] ?? ''),
                'completion_label' => $this->pctFraction($completionPct, $done, $total),
                'score_label' => $this->pctFraction($scorePct, $correct, $done),
                'revision_completion_label' => $this->pctFraction($revisionCompletionPct, $revisionDone, $revisionTotal),
                'revision_score_label' => $this->pctFraction($revisionScorePct, $revisionCorrect, $revisionDone),
                'concept_label' => $conceptLabel,
                'studied_label' => ($chapter['studied'] ?? false) ? 'Studied' : 'Under study',
                'term_label' => $term === 1 ? '1st' : ($term === 2 ? '2nd' : '—'),
            ];
        }

        return $rows;
    }

    private function pctFraction(mixed $pct, int $num, int $den): string
    {
        $pctLabel = $pct !== null && $pct !== '' ? ((int) $pct).'%' : '—';

        return $pctLabel.' '.$num.'/'.$den;
    }
}
