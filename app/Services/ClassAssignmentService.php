<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\SetAssignment;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SyllabusChapter;
use App\Models\SyllabusVersion;
use App\Models\User;
use App\Models\Worksheet;
use App\Support\AssignmentProgress;
use App\Support\PracticeSetScope;
use App\Support\WorksheetDeliveryMode;

class ClassAssignmentService
{
    public function __construct(private SetAssignmentService $setAssignmentService) {}

    public function syllabusForGrade(GradeLevel $gradeLevel, ?int $boardId = null): ?SyllabusVersion
    {
        $activeYear = AcademicYear::active();
        $maths = Subject::query()->where('code', 'MATHS')->first();

        if (! $activeYear || ! $maths) {
            return null;
        }

        return SyllabusVersion::query()
            ->with([
                'board:id,code,name',
                'gradeLevel:id,name',
                'subject:id,code,name',
                'academicYear:id,name',
            ])
            ->where('academic_year_id', $activeYear->id)
            ->where('grade_level_id', $gradeLevel->id)
            ->where('subject_id', $maths->id)
            ->when($boardId, fn ($query) => $query->where('board_id', $boardId))
            ->first();
    }

    /**
     * @return list<array{id: int, code: string, name: string, label: string, students_count: int}>
     */
    public function boardsForGrade(GradeLevel $gradeLevel): array
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return [];
        }

        $maths = Subject::query()->where('code', 'MATHS')->first();

        $enrollmentCounts = StudentEnrollment::query()
            ->where('academic_year_id', $activeYear->id)
            ->where('grade_level_id', $gradeLevel->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->selectRaw('board_id, count(*) as students_count')
            ->groupBy('board_id')
            ->pluck('students_count', 'board_id');

        $syllabusBoardIds = $maths
            ? SyllabusVersion::query()
                ->where('academic_year_id', $activeYear->id)
                ->where('grade_level_id', $gradeLevel->id)
                ->where('subject_id', $maths->id)
                ->pluck('board_id')
            : collect();

        $boardIds = $enrollmentCounts->keys()->merge($syllabusBoardIds)->unique()->filter();

        if ($boardIds->isEmpty()) {
            return [];
        }

        return Board::query()
            ->whereIn('id', $boardIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Board $board) => [
                'id' => $board->id,
                'code' => $board->code,
                'name' => $board->name,
                'label' => $board->name,
                'students_count' => (int) ($enrollmentCounts[$board->id] ?? 0),
            ])
            ->values()
            ->all();
    }

    public function defaultBoardIdForGrade(GradeLevel $gradeLevel): ?int
    {
        $boards = $this->boardsForGrade($gradeLevel);

        if ($boards === []) {
            return null;
        }

        usort($boards, fn (array $left, array $right) => $right['students_count'] <=> $left['students_count']);

        return $boards[0]['id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function assignableChapters(SyllabusVersion $syllabusVersion): array
    {
        $syllabusVersion->loadMissing('gradeLevel:id,name');
        $viewingGrade = $syllabusVersion->gradeLevel;

        $chapters = SyllabusChapter::query()
            ->where('syllabus_version_id', $syllabusVersion->id)
            ->orderBy('sort_order')
            ->get(['id', 'chapter_number', 'name', 'sort_order']);

        return $chapters
            ->map(fn (SyllabusChapter $chapter) => $this->assignableChapterBlock($chapter, $viewingGrade))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function assignableChapterBlock(SyllabusChapter $chapter, ?GradeLevel $viewingGrade): array
    {
        $topicSets = Worksheet::query()
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->where('scope', PracticeSetScope::TOPIC)
            ->whereHas('topic', fn ($query) => $query->where('syllabus_chapter_id', $chapter->id))
            ->with('topic:id,name')
            ->withCount('questions')
            ->orderBy('set_number')
            ->get()
            ->map(fn (Worksheet $set) => $this->worksheetSummary($set, 'Practice', $viewingGrade))
            ->values()
            ->all();

        $chapterScopeSets = Worksheet::query()
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->where('scope', PracticeSetScope::CHAPTER)
            ->where('syllabus_chapter_id', $chapter->id)
            ->withCount('questions')
            ->orderBy('set_number')
            ->get();

        $mmwpSets = $chapterScopeSets
            ->filter(fn (Worksheet $set) => $set->isMmwp())
            ->sortBy(fn (Worksheet $set) => (int) ($set->mmwp_test_number ?: 1))
            ->values()
            ->map(fn (Worksheet $set) => $this->worksheetSummary($set, 'MMWP', $viewingGrade))
            ->all();

        $chapterTests = $chapterScopeSets
            ->reject(fn (Worksheet $set) => $set->isMmwp())
            ->values()
            ->map(fn (Worksheet $set) => $this->worksheetSummary($set, 'Test', $viewingGrade))
            ->all();

        return [
            'chapter_id' => $chapter->id,
            'chapter_label' => ExamPlanService::chapterLabel($chapter),
            'topic_sets' => $topicSets,
            'mmwp_sets' => $mmwpSets,
            'chapter_tests' => $chapterTests,
        ];
    }

    /**
     * Holiday assignments use the same published-set rules as class assign.
     *
     * @return list<array<string, mixed>>
     */
    public function holidayWorksheetOptionsForChapter(SyllabusChapter $chapter): array
    {
        $chapter->loadMissing(['syllabusVersion.gradeLevel']);
        $viewingGrade = $chapter->syllabusVersion?->gradeLevel;

        $block = $this->assignableChapterBlock($chapter, $viewingGrade);

        $rows = [];

        $append = function (array $sets, string $category, string $kind) use (&$rows): void {
            foreach ($sets as $set) {
                $rows[] = [
                    'id' => $set['id'],
                    'set_code' => $set['set_code'],
                    'tier_label' => $set['tier_label'],
                    'scope_label' => PracticeSetScope::label($set['scope'] ?? PracticeSetScope::TOPIC),
                    'category' => $category,
                    'is_mmwp' => (bool) ($set['is_mmwp'] ?? false),
                    'mmwp_test_number' => $set['mmwp_test_number'] ?? null,
                    'kind' => $kind,
                    'question_count' => (int) ($set['questions_count'] ?? 0),
                    'chapter_name' => null,
                ];
            }
        };

        $append($block['topic_sets'] ?? [], 'practice', 'Practice');
        $append($block['mmwp_sets'] ?? [], 'mmwp', 'MMWP word problems');
        $append($block['chapter_tests'] ?? [], 'chapter_test', 'Chapter test');

        $order = ['practice' => 1, 'mmwp' => 2, 'chapter_test' => 3, 'written' => 4];

        return collect($rows)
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

    /**
     * @param  list<int>  $worksheetIds
     * @return array{
     *     assigned: int,
     *     skipped: int,
     *     errors: list<string>,
     *     worksheets_assigned: int,
     *     students_notified: list<Student>,
     *     worksheets_by_student: array<int, list<Worksheet>>
     * }
     */
    public function assignWorksheetsToClass(
        GradeLevel $gradeLevel,
        array $worksheetIds,
        User $assigner,
        string $dueDate,
        ?string $notes = null,
        ?int $boardId = null,
        ?array $studentEnrollmentIds = null,
    ): array {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            throw new \InvalidArgumentException('No active academic year.');
        }

        $worksheetIds = array_values(array_unique(array_map('intval', $worksheetIds)));

        $worksheets = Worksheet::query()
            ->whereIn('id', $worksheetIds)
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->with(['topic:id,name,syllabus_chapter_id', 'chapter:id,name'])
            ->withCount('questions')
            ->get()
            ->keyBy('id');

        if ($worksheets->count() !== count($worksheetIds)) {
            throw new \InvalidArgumentException('One or more selected sheets are missing or not published.');
        }

        $enrollments = $this->resolveAssignEnrollments(
            $gradeLevel,
            $activeYear->id,
            $boardId,
            $studentEnrollmentIds,
        );

        if ($enrollments->isEmpty()) {
            throw new \InvalidArgumentException('No active students matched this class and selection.');
        }

        $assigned = 0;
        $skipped = 0;
        $errors = [];
        $worksheetsByStudent = [];

        foreach ($worksheetIds as $worksheetId) {
            $worksheet = $worksheets->get($worksheetId);

            if (! $worksheet) {
                continue;
            }

            $result = $this->setAssignmentService->assignBulk(
                $worksheet,
                $enrollments,
                $assigner,
                $dueDate,
                $notes,
            );

            $assigned += $result['assigned'];
            $skipped += $result['skipped'];
            array_push($errors, ...$result['errors']);

            foreach ($result['assignedStudents'] ?? [] as $student) {
                $worksheetsByStudent[$student->id]['student'] = $student;
                $worksheetsByStudent[$student->id]['worksheets'][] = $worksheet;
            }
        }

        $studentsNotified = collect($worksheetsByStudent)
            ->map(fn (array $row) => $row['student'])
            ->values()
            ->all();

        return [
            'assigned' => $assigned,
            'skipped' => $skipped,
            'errors' => $errors,
            'worksheets_assigned' => count($worksheetIds),
            'students_notified' => $studentsNotified,
            'worksheets_by_student' => collect($worksheetsByStudent)
                ->mapWithKeys(fn (array $row, int $studentId) => [$studentId => $row['worksheets']])
                ->all(),
        ];
    }

    public function activeStudentsCount(GradeLevel $gradeLevel, ?int $boardId = null): int
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return 0;
        }

        $query = StudentEnrollment::query()
            ->where('academic_year_id', $activeYear->id)
            ->where('grade_level_id', $gradeLevel->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where('board_id', $boardId);
        }

        return $query->count();
    }

    /**
     * @return list<array{id: int, name: string, board_code: ?string}>
     */
    public function studentOptionsForGrade(GradeLevel $gradeLevel, ?int $boardId = null): array
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return [];
        }

        $query = StudentEnrollment::query()
            ->with(['student:id,name', 'board:id,code'])
            ->where('academic_year_id', $activeYear->id)
            ->where('grade_level_id', $gradeLevel->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where('board_id', $boardId);
        }

        return $query
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment) => mb_strtolower($enrollment->student?->name ?? 'zzz'))
            ->values()
            ->map(fn (StudentEnrollment $enrollment) => [
                'id' => $enrollment->id,
                'name' => $enrollment->student?->name ?? 'Student',
                'board_code' => $enrollment->board?->code,
            ])
            ->all();
    }

    /**
     * @param  list<int>|null  $studentEnrollmentIds
     * @return \Illuminate\Support\Collection<int, StudentEnrollment>
     */
    private function resolveAssignEnrollments(
        GradeLevel $gradeLevel,
        int $academicYearId,
        ?int $boardId,
        ?array $studentEnrollmentIds,
    ) {
        $query = StudentEnrollment::query()
            ->with('student')
            ->where('academic_year_id', $academicYearId)
            ->where('grade_level_id', $gradeLevel->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where('board_id', $boardId);
        }

        if ($studentEnrollmentIds !== null && $studentEnrollmentIds !== []) {
            $query->whereIn('id', $studentEnrollmentIds);
        }

        return $query
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment) => mb_strtolower($enrollment->student?->name ?? 'zzz'))
            ->values();
    }

    /**
     * Chapter-wise practice/test sets with per-student status for a class.
     *
     * @return array{students: list<array<string, mixed>>, chapters: list<array<string, mixed>>}
     */
    public function classSetStatusBoard(GradeLevel $gradeLevel, ?int $chapterId = null, ?int $boardId = null): array
    {
        $syllabusVersion = $this->syllabusForGrade($gradeLevel, $boardId);

        if (! $syllabusVersion) {
            return ['students' => [], 'chapters' => []];
        }

        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return ['students' => [], 'chapters' => []];
        }

        $enrollments = StudentEnrollment::query()
            ->with('student:id,name')
            ->where('academic_year_id', $activeYear->id)
            ->where('grade_level_id', $gradeLevel->id)
            ->when($boardId, fn ($query) => $query->where('board_id', $boardId))
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->whereHas('student')
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment) => $enrollment->student->name)
            ->values();

        $students = $enrollments->map(fn (StudentEnrollment $enrollment) => [
            'id' => $enrollment->student_id,
            'enrollment_id' => $enrollment->id,
            'name' => $enrollment->student->name,
            'label' => $enrollment->student->name,
        ])->values()->all();

        $chapters = collect($this->assignableChapters($syllabusVersion));

        if ($chapterId) {
            $chapters = $chapters->where('chapter_id', $chapterId)->values();
        }

        $worksheetIds = $chapters
            ->flatMap(function (array $chapter) {
                return collect($chapter['topic_sets'] ?? [])
                    ->pluck('id')
                    ->merge(collect($chapter['chapter_tests'] ?? [])->pluck('id'));
            })
            ->unique()
            ->values();

        $assignmentsGrouped = $enrollments->isEmpty()
            ? collect()
            : SetAssignment::query()
                ->whereIn('student_enrollment_id', $enrollments->pluck('id'))
                ->where('status', '!=', SetAssignment::STATUS_CANCELLED)
                ->with([
                    'practiceSet' => fn ($query) => $query->withCount('questions'),
                    'attempts' => fn ($query) => $query->orderByDesc('attempt_number'),
                    'writtenSubmissions' => fn ($query) => $query->orderByDesc('id')->with('items'),
                ])
                ->orderByDesc('id')
                ->get()
                ->groupBy(fn (SetAssignment $assignment) => "{$assignment->worksheet_id}:{$assignment->student_enrollment_id}");

        $chapterRows = $chapters->map(function (array $chapter) use ($enrollments, $assignmentsGrouped, $gradeLevel) {
            $sets = [];

            foreach (array_merge($chapter['topic_sets'] ?? [], $chapter['chapter_tests'] ?? []) as $set) {
                $sets[] = $this->buildSetStatusRow($set, $chapter['chapter_label'], $enrollments, $assignmentsGrouped, $gradeLevel);
            }

            return [
                'chapter_id' => $chapter['chapter_id'],
                'chapter_label' => $chapter['chapter_label'],
                'is_extra' => false,
                'sets' => $sets,
            ];
        })->values()->all();

        $extraChapter = $this->extraAssignmentChapter(
            $enrollments,
            $assignmentsGrouped,
            $worksheetIds,
            $gradeLevel,
            $chapterId,
        );

        if ($extraChapter !== null) {
            $chapterRows[] = $extraChapter;
        }

        return [
            'students' => $students,
            'chapters' => $chapterRows,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $setSummary
     * @param  \Illuminate\Support\Collection<int, StudentEnrollment>  $enrollments
     * @param  \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, SetAssignment>>  $assignmentsGrouped
     * @return array<string, mixed>
     */
    private function buildSetStatusRow(
        array $setSummary,
        string $chapterLabel,
        $enrollments,
        $assignmentsGrouped,
        GradeLevel $viewingGrade,
    ): array {
        $studentRows = $enrollments->map(function (StudentEnrollment $enrollment) use ($setSummary, $assignmentsGrouped) {
            $assignment = $this->resolveCurrentAssignment(
                $assignmentsGrouped->get("{$setSummary['id']}:{$enrollment->id}", collect()),
            );
            $latest = $assignment?->attempts->first();
            $progress = $assignment
                ? ($assignment->practiceSet?->isWritten()
                    ? AssignmentProgress::formatWrittenAssignmentSummary($assignment)
                    : AssignmentProgress::formatAssignmentSummary($assignment, $latest))
                : null;

            return [
                'student_id' => $enrollment->student_id,
                'student_name' => $enrollment->student->name,
                'progress' => $progress,
            ];
        })->values()->all();

        return [
            ...$setSummary,
            'chapter_label' => $chapterLabel,
            'students' => $studentRows,
            'assigned_count' => collect($studentRows)->filter(
                fn (array $row) => $row['progress'] !== null
                    && in_array($row['progress']['assignment_status'] ?? null, [
                        SetAssignment::STATUS_ASSIGNED,
                        SetAssignment::STATUS_IN_PROGRESS,
                        SetAssignment::STATUS_COMPLETED,
                    ], true),
            )->count(),
            'completed_count' => collect($studentRows)->filter(
                fn (array $row) => ($row['progress']['assignment_status'] ?? null) === SetAssignment::STATUS_COMPLETED,
            )->count(),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, StudentEnrollment>  $enrollments
     * @param  \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, SetAssignment>>  $assignmentsGrouped
     * @param  \Illuminate\Support\Collection<int, int>  $syllabusWorksheetIds
     * @return array<string, mixed>|null
     */
    private function extraAssignmentChapter(
        $enrollments,
        $assignmentsGrouped,
        $syllabusWorksheetIds,
        GradeLevel $viewingGrade,
        ?int $chapterId,
    ): ?array {
        if ($chapterId) {
            return null;
        }

        $extraWorksheetIds = $assignmentsGrouped
            ->flatMap(fn ($group) => $group)
            ->pluck('worksheet_id')
            ->unique()
            ->diff($syllabusWorksheetIds)
            ->values();

        if ($extraWorksheetIds->isEmpty()) {
            return null;
        }

        $worksheets = Worksheet::query()
            ->whereIn('id', $extraWorksheetIds)
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->with([
                'topic:id,name,syllabus_chapter_id',
                'topic.chapter:id,name,chapter_number,syllabus_version_id',
                'topic.chapter.syllabusVersion.gradeLevel:id,name',
                'chapter:id,name,chapter_number,syllabus_version_id',
                'chapter.syllabusVersion.gradeLevel:id,name',
                'catchUpParent.topic.chapter.syllabusVersion.gradeLevel:id,name',
                'catchUpParent.chapter.syllabusVersion.gradeLevel:id,name',
            ])
            ->withCount('questions')
            ->orderBy('set_code')
            ->get();

        if ($worksheets->isEmpty()) {
            return null;
        }

        $sets = $worksheets->map(function (Worksheet $worksheet) use ($enrollments, $assignmentsGrouped, $viewingGrade) {
            $summary = $this->worksheetSummary($worksheet, null, $viewingGrade);
            $chapterLabel = $this->worksheetChapterLabel($worksheet);

            return $this->buildSetStatusRow($summary, $chapterLabel, $enrollments, $assignmentsGrouped, $viewingGrade);
        })->values()->all();

        return [
            'chapter_id' => null,
            'chapter_label' => 'Other grade & extra sheets',
            'is_extra' => true,
            'sets' => $sets,
        ];
    }

    private function worksheetChapterLabel(Worksheet $worksheet): string
    {
        if ($worksheet->isCatchUp()) {
            $parent = $worksheet->catchUpParent;
            if ($parent) {
                return $this->worksheetChapterLabel($parent).' · Catch-up';
            }

            return 'Catch-up set';
        }

        $chapter = $worksheet->isChapterScope()
            ? $worksheet->chapter
            : $worksheet->topic?->chapter;

        if (! $chapter) {
            return 'Extra sheet';
        }

        return ExamPlanService::chapterLabel($chapter);
    }

    private function worksheetGradeLevel(Worksheet $worksheet, int $depth = 0): ?GradeLevel
    {
        if ($depth > 5) {
            return null;
        }

        if ($worksheet->isCatchUp()) {
            $worksheet->loadMissing([
                'catchUpParent.topic.chapter.syllabusVersion.gradeLevel',
                'catchUpParent.chapter.syllabusVersion.gradeLevel',
            ]);

            if ($worksheet->catchUpParent) {
                return $this->worksheetGradeLevel($worksheet->catchUpParent, $depth + 1);
            }
        }

        $chapter = $worksheet->isChapterScope()
            ? $worksheet->chapter
            : $worksheet->topic?->chapter;

        return $chapter?->syllabusVersion?->gradeLevel;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SetAssignment>  $assignments
     */
    private function resolveCurrentAssignment($assignments): ?SetAssignment
    {
        if ($assignments->isEmpty()) {
            return null;
        }

        $active = $assignments
            ->whereIn('status', [SetAssignment::STATUS_ASSIGNED, SetAssignment::STATUS_IN_PROGRESS])
            ->sortByDesc('id')
            ->first();

        if ($active) {
            return $active;
        }

        return $assignments
            ->where('status', SetAssignment::STATUS_COMPLETED)
            ->sortByDesc('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function worksheetSummary(Worksheet $set, ?string $kindLabel = null, ?GradeLevel $viewingGrade = null): array
    {
        $sheetGrade = $this->worksheetGradeLevel($set);
        $resolvedKind = $kindLabel
            ?? ($set->isCatchUp() ? 'Catch-up' : ($set->isChapterTest() ? 'Test' : 'Practice'));

        return [
            'id' => $set->id,
            'set_code' => $set->set_code,
            'tier_label' => $set->tier_label,
            'topic_name' => $set->topic?->name,
            'questions_count' => $set->questions_count,
            'kind_label' => $resolvedKind,
            'delivery_mode' => $set->delivery_mode ?? WorksheetDeliveryMode::ONLINE,
            'scope' => $set->scope ?? PracticeSetScope::TOPIC,
            'is_catch_up' => $set->isCatchUp(),
            'is_mmwp' => $set->isMmwp(),
            'mmwp_test_number' => $set->mmwp_test_number ? (int) $set->mmwp_test_number : null,
            'title' => $set->title,
            'sheet_grade_level_id' => $sheetGrade?->id,
            'sheet_grade_name' => $sheetGrade?->name,
            'is_cross_grade' => $sheetGrade && $viewingGrade && $sheetGrade->id !== $viewingGrade->id,
        ];
    }
}
