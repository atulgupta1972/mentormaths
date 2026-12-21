<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\SyllabusChapter;
use App\Services\AdminGradeContext;
use App\Services\ClassCoverageService;
use App\Services\ExamPlanService;
use App\Services\StudentMentorService;
use App\Services\StudyPlanReminderEmailService;
use App\Services\StudyPlanWhatsAppReportService;
use App\Support\Utf8;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SchoolStudyPlanController extends Controller
{
    public function __construct(
        private ClassCoverageService $coverageService,
        private AdminGradeContext $gradeContext,
        private StudyPlanReminderEmailService $reminderEmails,
        private ExamPlanService $examPlanService,
        private StudentMentorService $mentorService,
        private StudyPlanWhatsAppReportService $studyPlanWhatsApp,
    ) {}

    public function index(Request $request): Response
    {
        $activeYear = AcademicYear::active();
        $gradeLevel = $this->gradeContext->resolve($request);
        $studentId = $request->integer('student_id') ?: null;
        $user = $request->user();
        $mentorScoped = $user?->isMentor() && ! $user->isAdmin();
        $allowedStudentIds = $mentorScoped
            ? $this->mentorService->studentIdsForUser($user)
            : null;

        if ($studentId && $mentorScoped) {
            $this->mentorService->assertCanAccessStudent($user, $studentId);
        }

        $emptyBreakdown = [
            'students' => [],
            'with_plan' => [],
            'without_plan' => [],
            'summary' => [
                'total' => 0,
                'with_plan' => 0,
                'without_plan' => 0,
                'without_plan_with_email' => 0,
                'without_plan_no_email' => 0,
            ],
        ];

        try {
            $breakdown = $gradeLevel
                ? $this->reminderEmails->classBreakdown($gradeLevel, $activeYear, $allowedStudentIds)
                : $emptyBreakdown;
        } catch (\Throwable $e) {
            report($e);
            $breakdown = $emptyBreakdown;
        }

        $students = collect($breakdown['students']);

        $selectedStudent = null;
        $classCoverage = ['chapters' => [], 'under_study_chapter_id' => null];
        $context = null;
        $examPlans = [];
        $upcomingExams = [];
        $syllabusChapters = [];

        if ($studentId) {
            $enrollment = StudentEnrollment::query()
                ->with(['student:id,name', 'gradeLevel:id,name', 'board:id,name'])
                ->where('student_id', $studentId)
                ->when($activeYear, fn ($q) => $q->where('academic_year_id', $activeYear->id))
                ->when(
                    $gradeLevel && ! $mentorScoped,
                    fn ($q) => $q->where('grade_level_id', $gradeLevel->id),
                )
                ->where('status', StudentEnrollment::STATUS_ACTIVE)
                ->first();

            if ($enrollment) {
                $selectedStudent = [
                    'id' => $enrollment->student_id,
                    'name' => $enrollment->student?->name,
                ];
                try {
                    $classCoverage = $this->coverageService->forEnrollment($enrollment);
                    $context = [
                        'grade_name' => $enrollment->gradeLevel?->name,
                        'board_name' => $enrollment->board?->name,
                    ];

                    $examPlans = $this->examPlanService->plansForEnrollment($enrollment, true)->values()->all();
                    $split = $this->examPlanService->splitPlansByTiming(collect($examPlans));
                    $upcomingExams = $split['upcoming']->values()->all();
                    $syllabusChapters = $this->examPlanService->chapterOptionsForEnrollment($enrollment)->values()->all();
                } catch (\Throwable $e) {
                    report($e);
                    $classCoverage = \App\Services\ClassCoverageService::emptyPayload();
                    $classCoverage['load_error'] = $e->getMessage();
                }
            }
        }

        return Inertia::render('Admin/SchoolStudyPlan/Index', Utf8::scrub([
            'gradeLevel' => $gradeLevel?->only(['id', 'name']),
            'students' => $students,
            'withPlanStudents' => $breakdown['with_plan'],
            'withoutPlanStudents' => $breakdown['without_plan'],
            'summary' => $breakdown['summary'],
            'filters' => [
                'student_id' => $selectedStudent['id'] ?? null,
            ],
            'selectedStudent' => $selectedStudent,
            'classCoverage' => $classCoverage,
            'context' => $context,
            'examPlans' => $examPlans,
            'upcomingExams' => $upcomingExams,
            'syllabusChapters' => $syllabusChapters,
            'examTypeOptions' => $this->examPlanService->examTypeOptions(),
        ]));
    }

    public function sendReminders(Request $request): RedirectResponse
    {
        $gradeLevel = $this->gradeContext->resolve($request);

        abort_unless($gradeLevel, 422, 'Select a class from the top bar first.');

        $user = $request->user();
        $onlyStudentIds = ($user?->isMentor() && ! $user->isAdmin())
            ? $this->mentorService->studentIdsForUser($user)
            : null;

        $counts = $this->reminderEmails->sendToMissingInGrade($gradeLevel, $onlyStudentIds);

        if ($counts['sent'] === 0 && $counts['failed'] === 0) {
            if ($counts['already_planned'] > 0 && ($counts['skipped'] === 0)) {
                return back()->with('warning', 'Everyone in this class already has a school study plan marked.');
            }

            return back()->with('warning', 'No emails sent — students without a plan may be missing email addresses.');
        }

        $parts = [];

        if ($counts['sent'] > 0) {
            $parts[] = "{$counts['sent']} sent";
        }

        if ($counts['skipped'] > 0) {
            $parts[] = "{$counts['skipped']} skipped (no email)";
        }

        if ($counts['failed'] > 0) {
            $parts[] = "{$counts['failed']} failed";
        }

        $tone = $counts['failed'] > 0 ? 'warning' : 'success';

        return back()->with($tone, 'Study plan reminders: '.implode(', ', $parts).'.');
    }

    public function sendWhatsApp(Request $request, Student $student): RedirectResponse
    {
        $user = $request->user();
        if ($user?->isMentor() && ! $user->isAdmin()) {
            $this->mentorService->assertCanAccessStudent($user, $student->id);
        }

        $enrollment = $this->activeEnrollmentFor($request, $student);
        abort_unless($enrollment, 404, 'No active enrollment for this student.');

        if (! WhatsAppSender::canAutoSend()) {
            return back()->with('warning', 'WhatsApp is not ready to send. Check the server WhatsApp settings.');
        }

        $result = $this->studyPlanWhatsApp->sendForEnrollment($enrollment, force: true, actor: $user);

        if (($result['error'] ?? null) === 'no_recipients') {
            return back()->with(
                'warning',
                'No WhatsApp recipients — add a mentor mobile and/or tick Notify on a parent mobile, then Save notification settings.',
            );
        }

        if ($result['sent_count'] > 0) {
            $pdfNote = ($result['pdf_attached'] ?? false) ? ' (PDF attached)' : ' (text only — PDF media upload skipped)';

            return back()->with(
                'success',
                "Study plan WhatsApp sent to {$result['sent_count']} recipient(s){$pdfNote}.",
            );
        }

        if ($result['failed_count'] > 0) {
            return back()->with(
                'warning',
                "{$result['failed_count']} WhatsApp message(s) failed — check WhatsApp outbox.",
            );
        }

        return back()->with('warning', 'Nothing was sent.');
    }

    public function update(Request $request, Student $student, SyllabusChapter $syllabusChapter): RedirectResponse
    {
        $user = $request->user();
        if ($user?->isMentor() && ! $user->isAdmin()) {
            $this->mentorService->assertCanAccessStudent($user, $student->id);
        }

        $activeYear = AcademicYear::active();
        $gradeLevel = $this->gradeContext->resolve($request);
        $mentorScoped = $user?->isMentor() && ! $user->isAdmin();

        $enrollment = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->when($activeYear, fn ($q) => $q->where('academic_year_id', $activeYear->id))
            ->when(
                $gradeLevel && ! $mentorScoped,
                fn ($q) => $q->where('grade_level_id', $gradeLevel->id),
            )
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->first();

        abort_unless($enrollment, 404, 'No active enrollment for this student.');

        $validated = $request->validate([
            'status' => ['required', 'in:studied,under_study,none'],
        ]);

        match ($validated['status']) {
            'under_study' => $this->coverageService->markUnderStudy($enrollment, $syllabusChapter),
            'studied' => $this->coverageService->markStudied($enrollment, $syllabusChapter),
            'none' => $this->coverageService->clearCoverage($enrollment, $syllabusChapter),
        };

        $message = match ($validated['status']) {
            'under_study', 'studied' => 'Study plan updated. Chapter sets are due today.',
            default => 'School study plan updated.',
        };

        return redirect()
            ->route('admin.school-study-plan.index', ['student_id' => $student->id])
            ->with('success', $message);
    }

    public function updateTerms(Request $request, Student $student): RedirectResponse
    {
        $user = $request->user();
        if ($user?->isMentor() && ! $user->isAdmin()) {
            $this->mentorService->assertCanAccessStudent($user, $student->id);
        }

        $enrollment = $this->activeEnrollmentFor($request, $student);
        abort_unless($enrollment, 404, 'No active enrollment for this student.');

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.chapter_id' => ['required', 'integer', 'exists:syllabus_chapters,id'],
            'items.*.term' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $this->coverageService->setChapterTerms($enrollment, $validated['items']);

        return back()->with('success', 'Chapter terms saved for this student.');
    }

    private function activeEnrollmentFor(Request $request, Student $student): ?StudentEnrollment
    {
        $activeYear = AcademicYear::active();
        $gradeLevel = $this->gradeContext->resolve($request);
        $user = $request->user();
        $mentorScoped = $user?->isMentor() && ! $user->isAdmin();

        return StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->when($activeYear, fn ($q) => $q->where('academic_year_id', $activeYear->id))
            ->when(
                $gradeLevel && ! $mentorScoped,
                fn ($q) => $q->where('grade_level_id', $gradeLevel->id),
            )
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->first();
    }
}
