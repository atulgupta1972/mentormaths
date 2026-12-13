<?php

namespace App\Support;

use App\Models\BasicsDrillSession;
use App\Models\FormulaDrillSession;
use App\Models\MensurationMatchSession;
use App\Models\SetAssignment;
use App\Models\SetAttempt;
use App\Models\StudentConceptPathProgress;
use App\Models\StudentEnrollment;
use App\Models\UserLoginDay;
use App\Models\Worksheet;
use App\Models\WrittenSubmission;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class StudentLoginActivity
{
    /**
     * Work actually touched on login days. Finished worksheets are only those submitted.
     * Open worksheets still add their full timer to the report, which is why time spent
     * can be high while "worksheets done" stays zero.
     *
     * @return array{
     *     headline: string,
     *     note: string,
     *     days: list<array{
     *         date: string,
     *         date_label: string,
     *         logged_in: bool,
     *         items: list<array<string, mixed>>
     *     }>
     * }
     */
    public static function forEnrollment(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();

        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        /** @var array<string, array{logged_in: bool, items: list<array<string, mixed>>}> $days */
        $days = [];

        foreach (self::loginDates($enrollment, $from, $to) as $date) {
            $days[$date] = [
                'logged_in' => true,
                'items' => [],
            ];
        }

        $items = array_merge(
            self::worksheetItems($enrollment, $from, $to),
            self::writtenItems($enrollment, $from, $to),
            self::formulaItems($enrollment, $from, $to),
            self::basicsItems($enrollment, $from, $to),
            self::conceptItems($enrollment, $from, $to),
            self::mensurationItems($enrollment, $from, $to),
        );

        foreach ($items as $item) {
            $date = $item['date'];
            unset($item['date']);
            $days[$date] ??= [
                'logged_in' => false,
                'items' => [],
            ];
            $days[$date]['items'][] = $item;
        }

        krsort($days);

        $dayRows = [];
        $opened = 0;
        $submitted = 0;
        $other = 0;

        foreach ($days as $date => $day) {
            usort($day['items'], fn (array $a, array $b) => ($b['sort'] <=> $a['sort']));

            foreach ($day['items'] as &$item) {
                unset($item['sort']);

                if (($item['kind'] ?? '') === 'worksheet') {
                    $opened++;
                    if (($item['tone'] ?? '') === 'done') {
                        $submitted++;
                    }
                } else {
                    $other++;
                }
            }
            unset($item);

            $dayRows[] = [
                'date' => $date,
                'date_label' => DateLabels::formatDate($date) ?? $date,
                'logged_in' => $day['logged_in'],
                'items' => array_values($day['items']),
            ];
        }

        $loginDays = count(array_filter($dayRows, fn (array $day) => $day['logged_in']));

        return [
            'headline' => self::headline($loginDays, $opened, $submitted, $other),
            'note' => 'Time is the full timer on each worksheet touched in these dates, including ones left open. A worksheet counts as done only after it is submitted.',
            'days' => $dayRows,
        ];
    }

    /**
     * @return list<string>
     */
    private static function loginDates(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        $dates = [];
        $userId = $enrollment->student?->user_id;

        if ($userId && Schema::hasTable('user_login_days')) {
            $rows = UserLoginDay::query()
                ->where('user_id', $userId)
                ->whereDate('login_date', '>=', $from->toDateString())
                ->whereDate('login_date', '<=', $to->toDateString())
                ->pluck('login_date');

            foreach ($rows as $date) {
                $dates[Carbon::parse($date)->toDateString()] = true;
            }
        }

        $lastSeen = $enrollment->student?->user?->last_seen_at;
        if ($lastSeen && $lastSeen->between($from, $to)) {
            $dates[$lastSeen->toDateString()] = true;
        }

        $keys = array_keys($dates);
        sort($keys);

        return $keys;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function worksheetItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        $assignmentIds = SetAssignment::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('status', '!=', SetAssignment::STATUS_CANCELLED)
            ->pluck('id');

        if ($assignmentIds->isEmpty()) {
            return [];
        }

        $attempts = SetAttempt::query()
            ->with([
                'assignment.practiceSet' => fn ($query) => $query
                    ->withCount('questions')
                    ->with(['chapter:id,name', 'topic:id,name']),
            ])
            ->withCount('answers')
            ->whereIn('set_assignment_id', $assignmentIds)
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('started_at', [$from, $to])
                    ->orWhereBetween('completed_at', [$from, $to])
                    ->orWhere(function ($inner) use ($from, $to) {
                        $inner->where('status', SetAttempt::STATUS_IN_PROGRESS)
                            ->whereBetween('updated_at', [$from, $to]);
                    });
            })
            ->get();

        $items = [];

        foreach ($attempts as $attempt) {
            $worksheet = $attempt->assignment?->practiceSet;
            $submitted = $attempt->status === SetAttempt::STATUS_SUBMITTED && $attempt->completed_at !== null;
            $seconds = self::attemptSeconds($attempt, $from, $to);
            $timeLabel = $seconds > 0 ? StudentEngagementMetrics::formatDuration($seconds) : null;
            $anchor = $submitted
                ? $attempt->completed_at
                : ($attempt->updated_at && $attempt->updated_at->between($from, $to)
                    ? $attempt->updated_at
                    : $attempt->started_at);

            if (! $anchor) {
                continue;
            }

            $answered = (int) $attempt->answers_count;
            $questions = (int) ($worksheet?->questions_count ?? 0);
            $progress = $questions > 0
                ? "{$answered} of {$questions} answered"
                : ($answered > 0 ? "{$answered} answered" : 'No answers saved');

            if ($submitted && $attempt->max_score) {
                $progress .= ' · score '.$attempt->score.'/'.$attempt->max_score;
            }

            $notes = [];
            if ($attempt->started_at && $attempt->started_at->lt($from) && ! $submitted) {
                $notes[] = 'Opened before these dates. This report still counts the full timer'
                    .($timeLabel ? ' ('.$timeLabel.')' : '').'.';
            }

            if (
                ! $submitted
                && $attempt->active_session_started_at
                && $attempt->active_session_started_at->between($from, $to)
            ) {
                $notes[] = 'Clock still running since '.DateLabels::formatDateTime($attempt->active_session_started_at).'.';
            }

            $when = $submitted
                ? 'Submitted '.DateLabels::formatDateTime($attempt->completed_at)
                : 'Started '.DateLabels::formatDateTime($attempt->started_at);

            if (! $submitted && $attempt->updated_at && $attempt->started_at && $attempt->updated_at->gt($attempt->started_at)) {
                $when .= ' · last active '.DateLabels::formatDateTime($attempt->updated_at);
            }

            $items[] = [
                'date' => $anchor->toDateString(),
                'sort' => $anchor->getTimestamp(),
                'kind' => 'worksheet',
                'title' => $worksheet?->set_code ?: 'Worksheet',
                'detail' => self::worksheetDetail($worksheet, $attempt),
                'status' => $submitted ? 'Submitted' : 'Opened, not submitted',
                'tone' => $submitted ? 'done' : 'open',
                'progress' => $progress,
                'time_label' => $timeLabel,
                'when_label' => $when,
                'note' => $notes === [] ? null : implode(' ', $notes),
                'assignment_id' => $attempt->set_assignment_id,
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function writtenItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('written_submissions')) {
            return [];
        }

        $rows = WrittenSubmission::query()
            ->with([
                'assignment.practiceSet' => fn ($query) => $query->with(['chapter:id,name', 'topic:id,name']),
            ])
            ->whereBetween('uploaded_at', [$from, $to])
            ->whereHas('assignment', fn ($query) => $query
                ->where('student_enrollment_id', $enrollment->id)
                ->where('status', '!=', SetAssignment::STATUS_CANCELLED))
            ->get();

        $items = [];

        foreach ($rows as $row) {
            if (! $row->uploaded_at) {
                continue;
            }

            $worksheet = $row->assignment?->practiceSet;
            $graded = $row->status === WrittenSubmission::STATUS_GRADED;
            $items[] = [
                'date' => $row->uploaded_at->toDateString(),
                'sort' => $row->uploaded_at->getTimestamp(),
                'kind' => 'written',
                'title' => $worksheet?->set_code ?: 'Written sheet',
                'detail' => trim((string) ($worksheet?->chapter?->name ?: $worksheet?->topic?->name ?: 'Written work')),
                'status' => $graded ? 'Uploaded and graded' : 'Uploaded, not graded',
                'tone' => $graded ? 'done' : 'open',
                'progress' => $graded && $row->max_score ? 'Score '.$row->score.'/'.$row->max_score : null,
                'time_label' => null,
                'when_label' => 'Uploaded '.DateLabels::formatDateTime($row->uploaded_at),
                'note' => null,
                'assignment_id' => $row->set_assignment_id,
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function formulaItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('formula_drill_sessions')) {
            return [];
        }

        $rows = FormulaDrillSession::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->whereDate('drill_date', '>=', $from->toDateString())
            ->whereDate('drill_date', '<=', $to->toDateString())
            ->get();

        return $rows->map(function (FormulaDrillSession $row) {
            $done = $row->isComplete();
            $date = $row->drill_date?->toDateString() ?? $row->created_at?->toDateString();

            return [
                'date' => $date,
                'sort' => ($row->completed_at ?? $row->updated_at ?? $row->created_at)?->getTimestamp() ?? 0,
                'kind' => 'formula',
                'title' => 'Formula drill',
                'detail' => 'Daily formula practice',
                'status' => $done ? 'Finished' : 'Started, not finished',
                'tone' => $done ? 'done' : 'open',
                'progress' => ((int) $row->questions_total) > 0
                    ? $row->questions_completed.' of '.$row->questions_total.' questions'
                    : null,
                'time_label' => null,
                'when_label' => $date ? DateLabels::formatDate($date) : null,
                'note' => null,
                'assignment_id' => null,
            ];
        })->filter(fn (array $item) => filled($item['date']))->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function basicsItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('basics_drill_sessions')) {
            return [];
        }

        $rows = BasicsDrillSession::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->whereDate('drill_date', '>=', $from->toDateString())
            ->whereDate('drill_date', '<=', $to->toDateString())
            ->get();

        return $rows->map(function (BasicsDrillSession $row) {
            $done = $row->isComplete();
            $date = $row->drill_date?->toDateString() ?? $row->created_at?->toDateString();

            return [
                'date' => $date,
                'sort' => ($row->completed_at ?? $row->updated_at ?? $row->created_at)?->getTimestamp() ?? 0,
                'kind' => 'basics',
                'title' => 'Basics drill',
                'detail' => self::basicsPhase($row->phase),
                'status' => $done ? 'Finished' : 'Started, not finished',
                'tone' => $done ? 'done' : 'open',
                'progress' => null,
                'time_label' => null,
                'when_label' => $date ? DateLabels::formatDate($date) : null,
                'note' => null,
                'assignment_id' => null,
            ];
        })->filter(fn (array $item) => filled($item['date']))->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function conceptItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('student_concept_path_progress')) {
            return [];
        }

        $rows = StudentConceptPathProgress::query()
            ->with(['textbookChapter:id,title', 'syllabusChapter:id,name'])
            ->where('student_enrollment_id', $enrollment->id)
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('last_activity_at', [$from, $to])
                    ->orWhereBetween('started_at', [$from, $to])
                    ->orWhereBetween('completed_at', [$from, $to]);
            })
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $anchor = $row->last_activity_at ?? $row->completed_at ?? $row->started_at;
            if (! $anchor || ! $anchor->between($from, $to)) {
                continue;
            }

            $done = $row->isCompleted();
            $chapter = $row->syllabusChapter?->name ?: $row->textbookChapter?->title;
            $items[] = [
                'date' => $anchor->toDateString(),
                'sort' => $anchor->getTimestamp(),
                'kind' => 'concept',
                'title' => 'Concept cards',
                'detail' => $chapter ?: 'Chapter concepts',
                'status' => $done ? 'Finished' : 'Started, not finished',
                'tone' => $done ? 'done' : 'open',
                'progress' => ((int) $row->cards_total) > 0
                    ? $row->cards_completed.' of '.$row->cards_total.' cards'
                    : null,
                'time_label' => null,
                'when_label' => 'Last active '.DateLabels::formatDateTime($anchor),
                'note' => null,
                'assignment_id' => null,
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function mensurationItems(StudentEnrollment $enrollment, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('mensuration_match_sessions')) {
            return [];
        }

        $rows = MensurationMatchSession::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where(function ($query) use ($from, $to) {
                $query->where(function ($inner) use ($from, $to) {
                    $inner->whereDate('drill_date', '>=', $from->toDateString())
                        ->whereDate('drill_date', '<=', $to->toDateString());
                })->orWhereBetween('started_at', [$from, $to])
                    ->orWhereBetween('completed_at', [$from, $to]);
            })
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $anchor = $row->completed_at ?? $row->started_at ?? $row->drill_date;
            if (! $anchor) {
                continue;
            }

            $date = $anchor instanceof Carbon ? $anchor->toDateString() : Carbon::parse($anchor)->toDateString();
            $done = $row->status === MensurationMatchSession::STATUS_COMPLETED;
            $items[] = [
                'date' => $date,
                'sort' => $anchor instanceof Carbon ? $anchor->getTimestamp() : Carbon::parse($date)->getTimestamp(),
                'kind' => 'mensuration',
                'title' => 'Shape match',
                'detail' => 'Mensuration matching',
                'status' => $done ? 'Finished' : 'Started, not finished',
                'tone' => $done ? 'done' : 'open',
                'progress' => ((int) $row->total_items) > 0
                    ? $row->correct_count.' of '.$row->total_items.' correct'
                    : null,
                'time_label' => null,
                'when_label' => DateLabels::formatDate($date),
                'note' => null,
                'assignment_id' => null,
            ];
        }

        return $items;
    }

    private static function attemptSeconds(SetAttempt $attempt, Carbon $from, Carbon $to): int
    {
        $seconds = (int) ($attempt->active_seconds ?? 0);

        if ($seconds <= 0) {
            $seconds = (int) ($attempt->time_seconds ?? 0);
        }

        if (
            $attempt->status === SetAttempt::STATUS_IN_PROGRESS
            && $attempt->active_session_started_at
            && $attempt->active_session_started_at->between($from, $to)
        ) {
            $seconds += max(0, (int) $attempt->active_session_started_at->diffInSeconds(now(), true));
        }

        return $seconds;
    }

    private static function worksheetDetail(?Worksheet $worksheet, SetAttempt $attempt): string
    {
        if (! $worksheet) {
            return $attempt->isGuided() ? 'Guided practice' : 'Practice';
        }

        $place = $worksheet->isChapterTest()
            ? trim('Chapter test · '.($worksheet->chapter?->name ?? ''))
            : ($worksheet->topic?->name
                ?: $worksheet->chapter?->name
                ?: ($worksheet->isChapterScope() ? 'Chapter practice' : null));

        $kind = $attempt->isGuided() ? 'Guided' : self::worksheetKind($worksheet);

        if ($attempt->is_correction_practice) {
            $kind = 'Corrections · '.$kind;
        }

        return trim($place ? $place.' · '.$kind : $kind, ' ·');
    }

    private static function worksheetKind(Worksheet $worksheet): string
    {
        if ($worksheet->isWritten()) {
            return 'Written';
        }

        if ($worksheet->isExamPrep()) {
            return 'Exam prep';
        }

        if ($worksheet->isCatchUp()) {
            return 'Catch-up';
        }

        if ($worksheet->isFormula()) {
            return 'Formula set';
        }

        return $worksheet->isChapterTest() ? 'Test' : 'Practice';
    }

    private static function basicsPhase(?string $phase): string
    {
        return match (true) {
            str_starts_with((string) $phase, 'table') => 'Tables',
            str_starts_with((string) $phase, 'squares') => 'Squares',
            str_starts_with((string) $phase, 'cubes') => 'Cubes',
            $phase === BasicsDrillSession::PHASE_FINAL_CORRECTION => 'Corrections',
            $phase === BasicsDrillSession::PHASE_COMPLETED => 'Finished',
            default => 'Number basics',
        };
    }

    private static function headline(int $loginDays, int $opened, int $submitted, int $other): string
    {
        if ($loginDays === 0 && $opened === 0 && $other === 0) {
            return 'No login in these dates.';
        }

        $parts = [];

        if ($loginDays > 0) {
            $parts[] = 'Logged in '.$loginDays.' '.($loginDays === 1 ? 'day' : 'days').'.';
        }

        if ($opened === 0) {
            $parts[] = 'No worksheet was opened.';
        } else {
            $open = max(0, $opened - $submitted);
            $parts[] = 'Opened '.$opened.' '.($opened === 1 ? 'worksheet' : 'worksheets')
                .': '.$submitted.' submitted, '.$open.' still open.';
        }

        if ($other > 0) {
            $parts[] = 'Also '.$other.' '.($other === 1 ? 'other activity' : 'other activities')
                .' (drills or concept cards).';
        }

        return implode(' ', $parts);
    }
}
