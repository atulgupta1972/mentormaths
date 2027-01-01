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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HolidayAssignmentService
{
    public function __construct(
        private SetAssignmentService $setAssignments,
        private HolidayAssignmentWhatsAppService $whatsApp,
        private ClassAssignmentService $classAssignments,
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

        /** @var list<array{recipient: HolidayAssignmentRecipient, student: \App\Models\Student, worksheets: list<Worksheet>}> $announceQueue */
        $announceQueue = [];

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
            &$announceQueue,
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
                    );

                    HolidayAssignmentLink::query()->create([
                        'holiday_assignment_recipient_id' => $recipient->id,
                        'worksheet_id' => $worksheet->id,
                        'set_assignment_id' => $assignment->id,
                        'completed_at' => $assignment->status === SetAssignment::STATUS_COMPLETED ? now() : null,
                    ]);

                    $assignedSets[] = $worksheet;
                }

                $student = $enrollment->student;
                if ($student) {
                    $announceQueue[] = [
                        'recipient' => $recipient,
                        'student' => $student,
                        'worksheets' => $assignedSets,
                    ];
                }
            }

            return $holiday;
        });

        $whatsappSummary = [
            'sent_count' => 0,
            'failed_count' => 0,
            'skipped_count' => 0,
            'results' => [],
        ];

        if ($sendWhatsApp) {
            $holidayForMessage = $holiday->fresh(['syllabusChapter', 'gradeLevel', 'board']);

            foreach ($announceQueue as $row) {
                try {
                    $result = $this->whatsApp->sendAnnounce(
                        $holidayForMessage,
                        $row['student'],
                        $row['worksheets'],
                        $dueDate,
                        $notes,
                    );
                    $whatsappSummary['sent_count'] += (int) ($result['sent_count'] ?? 0);
                    $whatsappSummary['failed_count'] += (int) ($result['failed_count'] ?? 0);
                    $whatsappSummary['skipped_count'] += (int) ($result['skipped_count'] ?? 0);
                    array_push($whatsappSummary['results'], ...($result['results'] ?? []));

                    if (($result['sent_count'] ?? 0) > 0) {
                        $row['recipient']->update(['last_reminder_at' => now()]);
                    }
                } catch (\Throwable $exception) {
                    Log::warning('holiday-assignment: WhatsApp announce failed', [
                        'holiday_assignment_id' => $holiday->id,
                        'student_id' => $row['student']->id,
                        'message' => $exception->getMessage(),
                    ]);
                    $whatsappSummary['failed_count']++;
                }
            }
        }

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

        $table = (new StudentEnrollment)->getTable();

        $query = StudentEnrollment::query()
            ->with(['student:id,name,email,user_id'])
            ->where("{$table}.academic_year_id", $academicYearId)
            ->where("{$table}.grade_level_id", $gradeLevelId)
            ->where("{$table}.status", StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where("{$table}.board_id", $boardId);
        }

        if ($studentEnrollmentIds !== null && $studentEnrollmentIds !== []) {
            $query->whereIn("{$table}.id", $studentEnrollmentIds);
        }

        return $query
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment) => mb_strtolower($enrollment->student?->name ?? 'zzz'))
            ->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function publishedWorksheetsForChapter(?int $gradeLevelId, ?int $syllabusChapterId): array
    {
        if (! $syllabusChapterId) {
            return [];
        }

        $chapter = SyllabusChapter::query()->find($syllabusChapterId);

        if (! $chapter) {
            return [];
        }

        return $this->classAssignments->holidayWorksheetOptionsForChapter($chapter);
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