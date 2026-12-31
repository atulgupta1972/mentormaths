<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\HolidayAssignment;
use App\Models\HolidayAssignmentLink;
use App\Models\HolidayAssignmentRecipient;
use App\Models\SetAssignment;
use App\Models\StudentEnrollment;
use App\Models\SyllabusChapter;
use App\Models\User;
use App\Models\Worksheet;
use App\Support\WorksheetPurpose;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HolidayAssignmentService
{
    public function __construct(
        private SetAssignmentService $setAssignments,
        private HolidayAssignmentWhatsAppService $whatsApp,
    ) {}

    public function nextCode(): string
    {
        $latest = HolidayAssignment::query()->orderByDesc('id')->value('code');

        if (! $latest || ! preg_match('/^HA[-\s]?(\d+)$/i', $latest, $matches)) {
            return 'HA-01';
        }

        $n = (int) $matches[1] + 1;

        return 'HA-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  list<int>  $worksheetIds
     * @param  list<int>|null  $studentEnrollmentIds  null = whole class
     * @return array{holiday_assignment: HolidayAssignment, assigned_students: int, whatsapp: array<string, mixed>}
     */
    public function createAndDispatch(
        User $actor,
        string $code,
        ?string $title,
        int $gradeLevelId,
        ?int $boardId,
        ?int $syllabusChapterId,
        array $worksheetIds,
        string $dueDate,
        ?array $studentEnrollmentIds,
        ?string $notes,
        bool $sendWhatsApp,
    ): array {
        $activeYear = AcademicYear::active();
        $grade = GradeLevel::query()->findOrFail($gradeLevelId);
        $board = $boardId ? Board::query()->find($boardId) : null;
        $chapter = $syllabusChapterId ? SyllabusChapter::query()->find($syllabusChapterId) : null;

        $worksheets = Worksheet::query()
            ->whereIn('id', $worksheetIds)
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->orderBy('set_code')
            ->get();

        if ($worksheets->count() !== count(array_unique($worksheetIds))) {
            throw new \InvalidArgumentException('Select only published practice sets / tests.');
        }

        $enrollments = $this->resolveEnrollments($activeYear?->id, $gradeLevelId, $boardId, $studentEnrollmentIds);

        if ($enrollments->isEmpty()) {
            throw new \InvalidArgumentException('No active students matched this class selection.');
        }

        $campaignNotes = trim(implode(' ', array_filter([
            "Holiday Assignment {$code}",
            $notes,
        ])));

        $whatsappSummary = [
            'sent_count' => 0,
            'failed_count' => 0,
            'skipped_count' => 0,
        ];

        $holiday = DB::transaction(function () use (
            $actor,
            $code,
            $title,
            $activeYear,
            $grade,
            $board,
            $chapter,
            $worksheets,
            $enrollments,
            $dueDate,
            $campaignNotes,
            $sendWhatsApp,
            &$whatsappSummary,
        ) {
            $holiday = HolidayAssignment::query()->create([
                'code' => $code,
                'title' => $title ?: "Holiday Assignment {$code}",
                'academic_year_id' => $activeYear?->id,
                'grade_level_id' => $grade->id,
                'board_id' => $board?->id,
                'syllabus_chapter_id' => $chapter?->id,
                'notes' => $campaignNotes,
                'created_by' => $actor->id,
                'announced_at' => now(),
            ]);

            foreach ($worksheets->values() as $index => $worksheet) {
                $holiday->worksheets()->attach($worksheet->id, ['sort_order' => $index + 1]);
            }

            foreach ($enrollments as $enrollment) {
                $recipient = HolidayAssignmentRecipient::query()->create([
                    'holiday_assignment_id' => $holiday->id,
                    'student_enrollment_id' => $enrollment->id,
                    'due_date' => $dueDate,
                    'announced_at' => now(),
                ]);

                $assignedSets = [];

                foreach ($worksheets as $worksheet) {
                    $assignment = $this->setAssignments->assign(
                        $worksheet,
                        $enrollment,
                        $actor,
                        $dueDate,
                        $campaignNotes,
                        effectiveSyllabusChapterId: $chapter?->id,
                    );

                    HolidayAssignmentLink::query()->create([
                        'holiday_assignment_recipient_id' => $recipient->id,
                        'worksheet_id' => $worksheet->id,
                        'set_assignment_id' => $assignment->id,
                        'completed_at' => $assignment->status === SetAssignment::STATUS_COMPLETED ? now() : null,
                    ]);

                    $assignedSets[] = $worksheet;
                }

                if ($sendWhatsApp && $enrollment->student) {
                    $result = $this->whatsApp->sendAnnounce(
                        $holiday->fresh(['syllabusChapter', 'gradeLevel', 'board']),
                        $enrollment->student,
                        $assignedSets,
                        $dueDate,
                        $notes,
                    );
                    $whatsappSummary['sent_count'] += (int) ($result['sent_count'] ?? 0);
                    $whatsappSummary['failed_count'] += (int) ($result['failed_count'] ?? 0);
                    $whatsappSummary['skipped_count'] += (int) ($result['skipped_count'] ?? 0);

                    if (($result['sent_count'] ?? 0) > 0) {
                        $recipient->update(['last_reminder_at' => now()]);
                    }
                }
            }

            return $holiday;
        });

        return [
            'holiday_assignment' => $holiday->fresh(['gradeLevel', 'board', 'syllabusChapter', 'worksheets']),
            'assigned_students' => $enrollments->count(),
            'whatsapp' => $whatsappSummary,
        ];
    }

    /**
     * @param  list<int>|null  $studentEnrollmentIds
     * @return Collection<int, StudentEnrollment>
     */
    public function resolveEnrollments(
        ?int $academicYearId,
        int $gradeLevelId,
        ?int $boardId,
        ?array $studentEnrollmentIds,
    ): Collection {
        if (! $academicYearId) {
            throw new \InvalidArgumentException('Set an active academic year first.');
        }

        $query = StudentEnrollment::query()
            ->with(['student:id,name,email,user_id'])
            ->where('academic_year_id', $academicYearId)
            ->where('grade_level_id', $gradeLevelId)
            ->where('status', StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where('board_id', $boardId);
        }

        if ($studentEnrollmentIds !== null && $studentEnrollmentIds !== []) {
            $query->whereIn('id', $studentEnrollmentIds);
        }

        return $query
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->orderBy('students.name')
            ->select('student_enrollments.*')
            ->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function publishedWorksheetsForChapter(?int $gradeLevelId, ?int $syllabusChapterId): array
    {
        if (! $syllabusChapterId) {
            return [];
        }

        $query = Worksheet::query()
            ->with(['chapter:id,name', 'topic:id,name,syllabus_chapter_id'])
            ->withCount('questions')
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->where(function ($q) use ($syllabusChapterId) {
                $q->where('syllabus_chapter_id', $syllabusChapterId)
                    ->orWhereHas('topic', fn ($t) => $t->where('syllabus_chapter_id', $syllabusChapterId));
            })
            ->where(function ($q) {
                $q->whereNull('purpose')
                    ->orWhere('purpose', WorksheetPurpose::STANDARD);
            });

        if ($gradeLevelId) {
            $query->where(function ($q) use ($gradeLevelId) {
                $q->whereHas('chapter.syllabusVersion', fn ($v) => $v->where('grade_level_id', $gradeLevelId))
                    ->orWhereHas('topic.chapter.syllabusVersion', fn ($v) => $v->where('grade_level_id', $gradeLevelId));
            });
        }

        $rows = $query->get()->map(function (Worksheet $ws) {
            $category = match (true) {
                $ws->isMmwp() => 'mmwp',
                $ws->isWritten() => 'written',
                $ws->isChapterScope() => 'chapter_test',
                default => 'practice',
            };

            return [
                'id' => $ws->id,
                'set_code' => $ws->set_code,
                'tier_label' => $ws->tier_label,
                'scope_label' => $ws->scopeLabel(),
                'category' => $category,
                'is_mmwp' => $ws->isMmwp(),
                'mmwp_test_number' => $ws->mmwp_test_number ? (int) $ws->mmwp_test_number : null,
                'kind' => match ($category) {
                    'mmwp' => 'MMWP word problems',
                    'chapter_test' => 'Chapter test',
                    'written' => 'Written',
                    default => 'Practice',
                },
                'question_count' => (int) $ws->questions_count,
                'chapter_name' => $ws->chapter?->name ?? $ws->topic?->chapter?->name,
            ];
        });

        $order = ['practice' => 1, 'mmwp' => 2, 'chapter_test' => 3, 'written' => 4];

        return $rows
            ->sort(function (array $left, array $right) use ($order) {
                $byCategory = ($order[$left['category']] ?? 9) <=> ($order[$right['category']] ?? 9);
                if ($byCategory !== 0) {
                    return $byCategory;
                }

                if ($left['category'] === 'mmwp' && $right['category'] === 'mmwp') {
                    return ($left['mmwp_test_number'] ?? 1) <=> ($right['mmwp_test_number'] ?? 1);
                }

                return strcmp((string) $left['set_code'], (string) $right['set_code']);
            })
            ->values()
            ->all();
    }

    public function syncLinkFromAssignment(SetAssignment $assignment): void
    {
        if ($assignment->status !== SetAssignment::STATUS_COMPLETED) {
            return;
        }

        HolidayAssignmentLink::query()
            ->where('set_assignment_id', $assignment->id)
            ->whereNull('completed_at')
            ->update(['completed_at' => $assignment->attempts()->max('completed_at') ?? now()]);
    }
}