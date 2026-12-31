<?php

namespace App\Services;

use App\Models\ContentQuestionCorrection;
use App\Models\ContentUploadTask;
use App\Models\TextbookChapter;
use App\Models\User;
use App\Support\ConceptPathStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ContentUploaderDashboardService
{
    public function __construct(
        private TextbookChapterBookService $bookService,
        private ContentVerificationService $verificationService,
    ) {}

    /**
     * @return array{
     *     tasks: Collection<int, array<string, mixed>>,
     *     summary: array{upload_pending: int, review_pending: int, convert_pending: int, concept_pending: int, corrections_pending: int, gemini_pending: int, gemini_done: int, total_active: int},
     *     uploadPending: Collection<int, array<string, mixed>>,
     *     reviewPending: Collection<int, array<string, mixed>>,
     *     convertPending: Collection<int, array<string, mixed>>,
     *     conceptPending: Collection<int, array<string, mixed>>,
     *     correctionsPending: Collection<int, array<string, mixed>>,
     *     geminiPending: Collection<int, array<string, mixed>>,
     *     geminiDone: Collection<int, array<string, mixed>>
     * }
     */
    public function forUser(User $user): array
    {
        try {
            return $this->buildUploaderDashboard($user);
        } catch (Throwable $e) {
            Log::error('Content uploader dashboard failed to load.', [
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);

            return $this->emptyUploaderDashboard($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUploaderDashboard(User $user): array
    {
        $taskModels = ContentUploadTask::query()
            ->where('assigned_to_user_id', $user->id)
            ->where('status', '!=', ContentUploadTask::STATUS_CANCELLED)
            ->with([
                'textbookChapter.textbook.gradeLevel',
                'textbookChapter.syllabusChapter.chapterHead',
                'additionalBookTask',
            ])
            ->latest()
            ->get();

        $progressByTask = $this->verificationService->progressForTasks($taskModels, $user);

        $tasks = $taskModels
            ->map(fn (ContentUploadTask $task) => $this->serializeTask(
                $task,
                $progressByTask[(int) $task->id] ?? null,
            ));

        $uploadPending = $tasks->filter(fn (array $task) => $task['bucket'] === 'upload_pending')->values();
        $reviewPending = $tasks->filter(fn (array $task) => $task['bucket'] === 'review_pending')->values();
        $convertPending = $tasks->filter(fn (array $task) => $task['bucket'] === 'convert_pending')->values();
        $conceptPending = $tasks->filter(fn (array $task) => $task['bucket'] === 'concept_pending')->values();
        $correctionsPending = $this->pendingCorrectionsForUser($user);

        $geminiPending = $tasks->filter(fn (array $task) =>
            ! ($task['is_concept_path_build'] ?? false)
            && ($task['gemini_progress']['can_gemini'] ?? false)
            && (int) ($task['gemini_progress']['pending'] ?? 0) > 0,
        )->values();

        $geminiDone = $tasks->filter(fn (array $task) =>
            ! ($task['is_concept_path_build'] ?? false)
            && ($task['gemini_progress']['can_gemini'] ?? false)
            && (int) ($task['gemini_progress']['pending'] ?? 0) === 0
            && (int) ($task['gemini_progress']['total'] ?? 0) > 0,
        )->values();

        return [
            'tasks' => $tasks,
            'summary' => [
                'upload_pending' => $uploadPending->count(),
                'review_pending' => $reviewPending->count(),
                'convert_pending' => $convertPending->count(),
                'concept_pending' => $conceptPending->count(),
                'corrections_pending' => $correctionsPending->count(),
                'gemini_pending' => $geminiPending->count(),
                'gemini_done' => $geminiDone->count(),
                'total_active' => $uploadPending->count() + $reviewPending->count() + $convertPending->count() + $conceptPending->count() + $geminiPending->count(),
            ],
            'uploadPending' => $uploadPending,
            'reviewPending' => $reviewPending,
            'convertPending' => $convertPending,
            'conceptPending' => $conceptPending,
            'correctionsPending' => $correctionsPending,
            'geminiPending' => $geminiPending,
            'geminiDone' => $geminiDone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyUploaderDashboard(string $loadError): array
    {
        $empty = collect();

        return [
            'tasks' => $empty,
            'summary' => [
                'upload_pending' => 0,
                'review_pending' => 0,
                'convert_pending' => 0,
                'concept_pending' => 0,
                'corrections_pending' => 0,
                'gemini_pending' => 0,
                'gemini_done' => 0,
                'total_active' => 0,
            ],
            'uploadPending' => $empty,
            'reviewPending' => $empty,
            'convertPending' => $empty,
            'conceptPending' => $empty,
            'correctionsPending' => $empty,
            'geminiPending' => $empty,
            'geminiDone' => $empty,
            'loadError' => 'Your task list could not be loaded. Please try again or contact Mentor Maths.',
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function pendingCorrectionsForUser(User $user): Collection
    {
        return ContentQuestionCorrection::query()
            ->where('status', ContentQuestionCorrection::STATUS_PENDING)
            ->whereHas('task', fn ($query) => $query
                ->where('assigned_to_user_id', $user->id)
                ->where('status', '!=', ContentUploadTask::STATUS_CANCELLED))
            ->with(['task.textbookChapter.textbook.gradeLevel'])
            ->latest()
            ->get()
            ->map(function (ContentQuestionCorrection $correction) {
                $chapter = $correction->task?->textbookChapter;

                return [
                    'id' => $correction->id,
                    'task_id' => $correction->content_upload_task_id,
                    'question_id' => $correction->question_id,
                    'question_number' => $correction->question_number,
                    'question_text' => $correction->question_text,
                    'remark' => $correction->remark,
                    'chapter_label' => $chapter
                        ? trim(
                            ($chapter->textbook?->gradeLevel?->name ? $chapter->textbook->gradeLevel->name.' · ' : '')
                            .($chapter->textbook?->name ? $chapter->textbook->name.' · ' : '')
                            .$chapter->displayChapterNumber().' — '.$chapter->displayTitle(),
                        )
                        : 'Chapter',
                ];
            })
            ->values();
    }

    /**
     * @param  array<string, mixed>|null  $geminiProgress
     * @return array<string, mixed>
     */
    public function serializeTask(ContentUploadTask $task, ?array $geminiProgress = null): array
    {
        $chapter = $task->textbookChapter;
        $hasPdf = $chapter ? $this->bookService->hasStoredPdf($chapter) : false;

        return [
            'id' => $task->id,
            'work_type' => $task->work_type ?: ContentUploadTask::WORK_TYPE_MCQ_UPLOAD,
            'work_type_label' => $task->workTypeLabel(),
            'is_fill_blank_conversion' => $task->isFillBlankConversion(),
            'is_concept_path_build' => $task->isConceptPathBuild(),
            'concept_path_url' => $task->isConceptPathBuild() && $chapter && $hasPdf
                ? route('content.textbooks.concept-path', $chapter)
                : null,
            'status' => $task->status,
            'status_label' => $this->displayStatusLabel($task, $chapter, $hasPdf),
            'next_step_label' => $task->isConceptPathBuild()
                ? $this->conceptNextStepLabel($task, $chapter, $hasPdf)
                : null,
            'rate_basis' => $task->rate_basis,
            'rate_basis_label' => $task->rateBasisLabel(),
            'rate_description' => $task->rateDescription(),
            'calculation_label' => $task->calculationLabel(),
            'payable_amount_inr' => $task->payableAmountInr(),
            'payable_question_count' => $task->payableQuestionCount(),
            'skipped_question_count' => $task->skippedQuestionCount(),
            'uploaded_question_count' => $task->uploadedQuestionCount(),
            'offered_amount_inr' => $task->offered_amount_inr,
            'agreed_amount_inr' => $task->agreed_amount_inr,
            'agreed_at' => $task->agreed_at?->toIso8601String(),
            'submitted_at' => $task->submitted_at?->toIso8601String(),
            'bucket' => $task->uploaderBucket(),
            'bucket_label' => $task->uploaderBucketLabel(),
            'can_change_book' => $chapter && $task->assignee
                ? $this->bookService->uploaderCanChangeBook($chapter, $task->assignee)
                : false,
            'has_pdf' => $hasPdf,
            'gemini_progress' => $geminiProgress,
            'needs_gemini_check' => ! $task->isConceptPathBuild()
                && (bool) ($geminiProgress['can_gemini'] ?? false)
                && (int) ($geminiProgress['pending'] ?? 0) > 0,
            'chapter' => $chapter ? [
                'id' => $chapter->id,
                'chapter_number' => $chapter->displayChapterNumber(),
                'title' => $chapter->displayTitle(),
                'syllabus_label' => $chapter->displaySyllabusLabel(),
                'chapter_head_name' => $chapter->displayChapterHeadName(),
                'textbook_name' => $chapter->textbook?->name,
                'textbook_code' => $chapter->textbook?->code,
                'grade_name' => $chapter->textbook?->gradeLevel?->name,
                'pdf_url' => $chapter->pdfUrl(),
                'has_pdf' => $hasPdf,
            ] : null,
        ];
    }

    private function displayStatusLabel(ContentUploadTask $task, ?TextbookChapter $chapter, bool $hasPdf): string
    {
        if (! $task->isConceptPathBuild() || in_array($task->status, [
            ContentUploadTask::STATUS_PENDING_AGREEMENT,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_PUBLISHED,
            ContentUploadTask::STATUS_CANCELLED,
        ], true)) {
            return $task->statusLabel();
        }

        if (! $hasPdf) {
            return 'Upload chapter PDF';
        }

        if ($chapter?->concept_path_status === ConceptPathStatus::APPROVED) {
            return 'Check done — run full cards';
        }

        return 'Prompt → generate → check';
    }

    private function conceptNextStepLabel(ContentUploadTask $task, ?TextbookChapter $chapter, bool $hasPdf): string
    {
        if ($task->status === ContentUploadTask::STATUS_PENDING_AGREEMENT) {
            return 'Agree concept →';
        }

        if (! $hasPdf) {
            return 'Upload PDF →';
        }

        if ($chapter?->concept_path_status === ConceptPathStatus::APPROVED) {
            return 'Run full cards →';
        }

        return 'Prompt & check →';
    }
}
