<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\GradeLevel;
use App\Services\AdminGradeContext;
use App\Services\ClassAssignmentService;
use App\Support\AssignmentMailer;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClassAssignmentController extends Controller
{
    public function __construct(
        private AdminGradeContext $gradeContext,
        private ClassAssignmentService $classAssignmentService,
    ) {}

    public function show(Request $request, GradeLevel $gradeLevel): Response
    {
        if (! in_array($gradeLevel->sort_order, AdminGradeContext::CLASS_SORT_ORDERS, true)) {
            abort(404);
        }

        $this->gradeContext->persist($request, $gradeLevel->id);

        $boards = $this->classAssignmentService->boardsForGrade($gradeLevel);

        $boardIds = collect($boards)->pluck('id')->all();

        if ($request->filled('board_id')) {
            $boardId = $request->integer('board_id') ?: null;
            if ($boardId && ! in_array($boardId, $boardIds, true)) {
                $boardId = $this->classAssignmentService->defaultBoardIdForGrade($gradeLevel);
            }
            $this->gradeContext->persistBoard($request, $boardId);
        } else {
            $boardId = $this->gradeContext->resolveBoardId($request);
            if ($boardId && ! in_array($boardId, $boardIds, true)) {
                $boardId = null;
            }
            $boardId ??= $this->classAssignmentService->defaultBoardIdForGrade($gradeLevel);
        }

        $syllabusVersion = $boardId
            ? $this->classAssignmentService->syllabusForGrade($gradeLevel, $boardId)
            : $this->classAssignmentService->syllabusForGrade($gradeLevel);
        $assignableChapters = $syllabusVersion
            ? $this->classAssignmentService->assignableChapters($syllabusVersion)
            : [];

        $students = $this->classAssignmentService->studentOptionsForGrade($gradeLevel, $boardId);

        return Inertia::render('Admin/Classes/Assign', [
            'gradeLevel' => $gradeLevel->only(['id', 'name', 'sort_order']),
            'activeYear' => AcademicYear::active()?->only(['id', 'name']),
            'boards' => $boards,
            'selectedBoardId' => $boardId,
            'syllabusVersion' => $syllabusVersion ? [
                'id' => $syllabusVersion->id,
                'label' => $syllabusVersion->label(),
                'board' => $syllabusVersion->board?->only(['id', 'code', 'name']),
            ] : null,
            'assignableChapters' => $assignableChapters,
            'students' => $students,
            'studentsCount' => count($students),
            'gradeLevels' => $this->gradeContext->classLevels()->map->only(['id', 'name']),
            'filters' => [
                'board_id' => $boardId,
            ],
        ]);
    }

    public function store(Request $request, GradeLevel $gradeLevel): RedirectResponse
    {
        if (! in_array($gradeLevel->sort_order, AdminGradeContext::CLASS_SORT_ORDERS, true)) {
            abort(404);
        }

        $validated = $request->validate([
            'worksheet_ids' => ['required', 'array', 'min:1'],
            'worksheet_ids.*' => ['integer', 'exists:worksheets,id'],
            'target_date' => ['required', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            'board_id' => ['nullable', 'integer', 'exists:boards,id'],
            'student_enrollment_ids' => ['nullable', 'array'],
            'student_enrollment_ids.*' => ['integer', 'exists:student_enrollments,id'],
        ]);

        $enrollmentIds = collect($validated['student_enrollment_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();

        try {
            $result = $this->classAssignmentService->assignWorksheetsToClass(
                $gradeLevel,
                $validated['worksheet_ids'],
                $request->user(),
                $validated['target_date'],
                $validated['notes'] ?? null,
                $validated['board_id'] ?? null,
                $enrollmentIds === [] ? null : $enrollmentIds,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $sheetCount = $result['worksheets_assigned'];
        $studentCount = count($result['students_notified']);
        $message = "Assigned {$sheetCount} sheet".($sheetCount === 1 ? '' : 's')
            ." to {$gradeLevel->name} ({$studentCount} student".($studentCount === 1 ? '' : 's').")."
            ." Target: {$validated['target_date']}.";

        if ($result['skipped'] > 0) {
            $message .= " Skipped {$result['skipped']} duplicate assignment(s).";
        }

        $emailCounts = AssignmentMailer::sendClassMultiAssigned(
            $result['worksheets_by_student'],
            $validated['target_date'],
            $validated['notes'] ?? null,
        );

        $warnings = [];
        if ($result['errors']) {
            $warnings[] = implode(' ', array_slice($result['errors'], 0, 3));
        }

        $message .= AssignmentMailer::flashSuffixForBulk($emailCounts) ?? '';

        $manualWhatsApp = $emailCounts['whatsapp_manual'] ?? [];

        if (($emailCounts['whatsapp_sent'] ?? 0) === 0 && $manualWhatsApp === [] && $studentCount > 0) {
            $warnings[] = WhatsAppSender::canAutoSend()
                ? 'No WhatsApp sent — tick Notify on parent mobile(s) for each student and Save notification settings.'
                : 'WhatsApp auto-send is off on the server (WHATSAPP_ENABLED=true, WHATSAPP_DRIVER=meta). Use the green copy bar when it appears, or enable Meta on the server.';
        }

        if ($emailCounts['skipped'] > 0 && $emailCounts['sent'] === 0 && $studentCount > 0) {
            $warnings[] = 'Add student emails on student profiles to notify by email.';
        }

        $redirect = back()->with('success', $message);

        if ($warnings !== []) {
            $redirect = $redirect->with('warning', implode(' ', $warnings));
        }

        if ($manualWhatsApp !== []) {
            $redirect = $redirect->with('whatsapp_notifications', $manualWhatsApp);
        }

        return $redirect;
    }
}
