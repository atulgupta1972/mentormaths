<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\SetAssignment;
use App\Models\SyllabusChapter;
use App\Services\ChapterTermMapGate;
use App\Services\ClassCoverageService;
use App\Services\ExamPlanService;
use App\Services\SetAssignmentService;
use App\Support\Utf8;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClassCoverageController extends Controller
{
    public function __construct(
        private ClassCoverageService $coverageService,
        private ExamPlanService $examPlanService,
        private SetAssignmentService $assignmentService,
        private ChapterTermMapGate $chapterTermMapGate,
    ) {}

    public function show(Request $request): Response
    {
        $enrollment = $request->user()->student?->currentEnrollment();
        $enrollment?->loadMissing(['gradeLevel:id,name', 'board:id,name']);
        $examPlans = ['upcoming' => [], 'past' => []];
        $classCoverage = $this->coverageService->forEnrollment($enrollment);
        $chapterTermMapGate = ['required' => false, 'satisfied' => true, 'message' => null];

        try {
            if ($enrollment) {
                $plans = $this->examPlanService->plansForEnrollment($enrollment);
                $split = $this->examPlanService->splitPlansByTiming($plans);
                $examPlans = [
                    'upcoming' => $split['upcoming']->values()->all(),
                    'past' => $split['past']->values()->all(),
                ];
            }
            $chapterTermMapGate = $this->chapterTermMapGate->statusForEnrollment($enrollment);
        } catch (\Throwable $e) {
            report($e);
            $classCoverage['load_error'] = $classCoverage['load_error'] ?: 'Could not load every study-plan detail.';
        }

        return Inertia::render('Student/SchoolStudyPlan', Utf8::scrub([
            'classCoverage' => $classCoverage,
            'upcomingExams' => $examPlans['upcoming'],
            'chapterTermMapGate' => $chapterTermMapGate,
            'context' => [
                'grade_name' => $enrollment?->gradeLevel?->name,
                'board_name' => $enrollment?->board?->name,
            ],
        ]));
    }

    public function update(Request $request, SyllabusChapter $syllabusChapter): RedirectResponse
    {
        $enrollment = $request->user()->student?->currentEnrollment();

        if (! $enrollment) {
            return back()->with('error', 'No active enrollment for this year.');
        }

        $validated = $request->validate([
            'status' => ['required', 'in:studied,under_study,none'],
        ]);

        match ($validated['status']) {
            'under_study' => $this->coverageService->markUnderStudy($enrollment, $syllabusChapter),
            'studied' => $this->coverageService->markStudied($enrollment, $syllabusChapter),
            'none' => $this->coverageService->clearCoverage($enrollment, $syllabusChapter),
        };

        $message = match ($validated['status']) {
            'under_study', 'studied' => 'Study plan updated. Chapter sets are due today — open them from To do or drill down.',
            default => 'School study plan updated.',
        };

        return back()->with('success', $message);
    }

    public function updateTerms(Request $request): RedirectResponse
    {
        $enrollment = $request->user()->student?->currentEnrollment();

        if (! $enrollment) {
            return back()->with('error', 'No active enrollment for this year.');
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.chapter_id' => ['required', 'integer', 'exists:syllabus_chapters,id'],
            'items.*.term' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $this->coverageService->setChapterTerms($enrollment, $validated['items']);

        $gate = $this->chapterTermMapGate->statusForEnrollment($enrollment);
        if ($gate['required'] && $gate['satisfied']) {
            return back()->with('success', 'All chapters mapped to Term 1 and Term 2 — you can start sums now.');
        }

        if ($gate['required'] && ! $gate['satisfied']) {
            return back()->with('success', 'Chapter terms saved. '.$gate['message']);
        }

        return back()->with('success', 'Chapter terms saved.');
    }

    /**
     * Move an assigned sheet into a home syllabus chapter, or leave it in Additional (null).
     */
    public function updateAssignmentChapter(Request $request, SetAssignment $assignment): RedirectResponse
    {
        $enrollment = $request->user()->student?->currentEnrollment();

        if (! $enrollment || (int) $assignment->student_enrollment_id !== (int) $enrollment->id) {
            abort(403, 'This assignment is not on your study plan.');
        }

        $validated = $request->validate([
            'effective_syllabus_chapter_id' => ['nullable', 'integer', 'exists:syllabus_chapters,id'],
        ]);

        try {
            $this->assignmentService->updateEffectiveChapter(
                $assignment,
                isset($validated['effective_syllabus_chapter_id'])
                    ? (int) $validated['effective_syllabus_chapter_id']
                    : null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $moved = isset($validated['effective_syllabus_chapter_id']);

        return back()->with(
            'success',
            $moved
                ? 'Sheet moved to that chapter on your study plan.'
                : 'Sheet left in Additional.',
        );
    }
}
