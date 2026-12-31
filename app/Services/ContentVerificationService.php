<?php

namespace App\Services;

use App\Models\ContentUploadTask;
use App\Models\ContentVerificationCheck;
use App\Models\ContentVerificationRun;
use App\Models\Question;
use App\Models\QuestionBlankAnswer;
use App\Models\QuestionOption;
use App\Models\User;
use App\Models\Worksheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ContentVerificationService
{
    public function __construct(
        private QuestionDiagramService $diagrams,
    ) {}
    /**
     * @return array{
     *     run: ContentVerificationRun,
     *     questions: list<array<string, mixed>>,
     *     summary: array{total: int, verified: int, unverified: int}
     * }
     */
    public function forTask(ContentUploadTask $task, User $user): array
    {
        $run = $this->resolveRun($task, $user);
        $questionMeta = $this->questionMetaForChapter($task);
        $questionIds = array_keys($questionMeta);

        foreach ($questionIds as $questionId) {
            ContentVerificationCheck::query()->firstOrCreate(
                [
                    'content_verification_run_id' => $run->id,
                    'question_id' => $questionId,
                ],
                ['diagram_note' => 'No diagram needed'],
            );
        }

        $this->reconcileHumanVerificationWithGemini($run);

        $checks = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->get()
            ->keyBy('question_id');

        $correctionRemarks = \App\Models\ContentQuestionCorrection::query()
            ->where('content_upload_task_id', $task->id)
            ->where('status', \App\Models\ContentQuestionCorrection::STATUS_PENDING)
            ->get()
            ->keyBy('question_id');

        $questions = $questionIds === []
            ? collect()
            : Question::query()
                ->with([
                    'options' => fn ($query) => $query->orderBy('sort_order'),
                    'blankAnswer',
                ])
                ->whereIn('id', $questionIds)
                ->get()
                ->sortBy(fn (Question $question) => array_search($question->id, $questionIds, true))
                ->values();

        $rows = $questions->map(function (Question $question, int $index) use ($checks, $questionMeta, $correctionRemarks) {
            $check = $checks->get($question->id);
            $meta = $questionMeta[$question->id] ?? [];
            $correction = $correctionRemarks->get($question->id);
            $isFillInBlank = $question->isFillInBlank();

            return [
                'number' => $index + 1,
                'question_id' => $question->id,
                'question_type' => $question->type,
                'is_fill_in_blank' => $isFillInBlank,
                'set_code' => $meta['set_code'] ?? null,
                'set_number' => $meta['set_number'] ?? null,
                'question_text' => $question->question_text,
                'explanation' => $question->explanation,
                'method_hint' => $question->method_hint,
                'difficulty' => $question->difficulty,
                'correct_answer' => $question->blankAnswer?->correct_answer,
                'answer_format' => $question->blankAnswer?->answer_format,
                'decimal_places' => $question->blankAnswer?->decimal_places,
                'diagram_url' => $question->diagram_url,
                'has_diagram' => filled($question->diagram_path),
                'needs_figure' => $this->questionNeedsFigure($question),
                'correction_remark' => $correction?->remark,
                'options' => $isFillInBlank ? [] : $question->options->values()->map(function (QuestionOption $option, int $optionIndex) {
                    return [
                        'id' => $option->id,
                        'letter' => chr(65 + $optionIndex),
                        'option_text' => $option->option_text,
                        'is_correct' => (bool) $option->is_correct,
                        'sort_order' => (int) $option->sort_order,
                    ];
                })->all(),
                'correct_letter' => $isFillInBlank ? null : (
                    $question->options
                        ->values()
                        ->search(fn (QuestionOption $option) => $option->is_correct) !== false
                        ? chr(65 + (int) $question->options->values()->search(fn (QuestionOption $option) => $option->is_correct))
                        : null
                ),
                'is_verified' => $check?->isCompleteFor($question) ?? false,
                'is_skipped' => (bool) ($check?->skipped),
                'skip_reason' => $check?->skip_reason,
                'ai_verdict' => $check?->ai_verdict,
                'ai_confidence' => $check?->ai_confidence,
                'ai_note' => $check?->ai_note,
                'ai_reviewed_at' => $check?->ai_reviewed_at?->toIso8601String(),
                'checks' => $check ? [
                    'check_text' => $check->check_text,
                    'check_options' => $check->check_options,
                    'check_correct' => $check->check_correct,
                    'check_hint' => $check->check_hint,
                    'check_explanation' => $check->check_explanation,
                    'check_difficulty' => $check->check_difficulty,
                    'check_diagram' => $check->check_diagram,
                    'diagram_note' => $check->diagram_note,
                    'skipped' => (bool) $check->skipped,
                    'skip_reason' => $check->skip_reason,
                    'is_complete' => $check->isCompleteFor($question),
                ] : null,
            ];
        })->values()->all();

        $verified = collect($rows)->filter(fn ($row) => $row['is_verified'] && ! $row['is_skipped'])->count();
        $skipped = collect($rows)->filter(fn ($row) => $row['is_skipped'])->count();
        $total = count($rows);
        $done = collect($rows)->filter(fn ($row) => $row['is_verified'])->count();

        return [
            'run' => $run->fresh(),
            'questions' => $rows,
            'summary' => [
                'total' => $total,
                'verified' => $verified,
                'skipped' => $skipped,
                'done' => $done,
                'unverified' => $total - $done,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function validationRulesForQuestion(Question $question): array
    {
        $base = [
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_id' => ['required', 'integer', 'exists:questions,id'],
            'question_text' => ['required', 'string', 'max:5000'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'method_hint' => ['nullable', 'string', 'max:2000'],
            'difficulty' => ['nullable', 'string', 'max:64'],
        ];

        if ($question->isFillInBlank()) {
            return array_merge($base, [
                'correct_answer' => ['required', 'string', 'max:500'],
                'answer_format' => ['required', 'string', Rule::in(QuestionBlankAnswer::formats())],
                'decimal_places' => ['nullable', 'integer', 'min:0', 'max:6'],
            ]);
        }

        return array_merge($base, [
            'options' => ['required', 'array', 'min:2', 'max:8'],
            'options.*.id' => ['nullable', 'integer'],
            'options.*.option_text' => ['required', 'string', 'max:2000'],
            'options.*.is_correct' => ['required', 'boolean'],
        ]);
    }

    /**
     * Save edited question content and mark it verified.
     *
     * @param  array<string, mixed>  $payload
     */
    public function saveQuestion(
        ContentVerificationRun $run,
        int $questionId,
        array $payload,
        User $user,
    ): ContentVerificationCheck {
        $this->assertCanEditRun($run, $user);

        $question = $this->questionForRun($run, $questionId);

        if ($question->isFillInBlank()) {
            return $this->saveFillBlankQuestion($run, $question, $payload, $user);
        }

        return $this->saveMcqQuestion($run, $question, $payload, $user);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveMcqQuestion(
        ContentVerificationRun $run,
        Question $question,
        array $payload,
        User $user,
    ): ContentVerificationCheck {
        $options = $payload['options'] ?? [];
        if (! is_array($options) || count($options) < 2) {
            throw new \InvalidArgumentException('Provide at least 2 options.');
        }

        $correctCount = collect($options)->filter(fn ($row) => (bool) ($row['is_correct'] ?? false))->count();
        if ($correctCount !== 1) {
            throw new \InvalidArgumentException('Mark exactly one option as the correct answer.');
        }

        return DB::transaction(function () use ($run, $question, $payload, $options, $user) {
            $question->update([
                'question_text' => trim((string) $payload['question_text']),
                'explanation' => trim((string) ($payload['explanation'] ?? '')) ?: null,
                'method_hint' => trim((string) ($payload['method_hint'] ?? '')) ?: null,
                'difficulty' => trim((string) ($payload['difficulty'] ?? '')) ?: null,
            ]);

            $existing = $question->options->keyBy('id');
            $keptIds = [];

            foreach (array_values($options) as $index => $row) {
                $optionId = isset($row['id']) ? (int) $row['id'] : 0;
                $text = trim((string) ($row['option_text'] ?? ''));
                $isCorrect = (bool) ($row['is_correct'] ?? false);

                if ($text === '') {
                    throw new \InvalidArgumentException('Option text cannot be empty.');
                }

                if ($optionId > 0 && $existing->has($optionId)) {
                    $existing[$optionId]->update([
                        'option_text' => $text,
                        'is_correct' => $isCorrect,
                        'sort_order' => $index + 1,
                    ]);
                    $keptIds[] = $optionId;
                } else {
                    $created = QuestionOption::query()->create([
                        'question_id' => $question->id,
                        'option_text' => $text,
                        'is_correct' => $isCorrect,
                        'sort_order' => $index + 1,
                    ]);
                    $keptIds[] = $created->id;
                }
            }

            $question->options()
                ->whereNotIn('id', $keptIds)
                ->delete();

            return $this->finalizeVerifiedQuestion($run, $question, $user);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveFillBlankQuestion(
        ContentVerificationRun $run,
        Question $question,
        array $payload,
        User $user,
    ): ContentVerificationCheck {
        $correctAnswer = trim((string) ($payload['correct_answer'] ?? ''));
        if ($correctAnswer === '') {
            throw new \InvalidArgumentException('Provide the correct answer.');
        }

        $answerFormat = (string) ($payload['answer_format'] ?? QuestionBlankAnswer::FORMAT_INTEGER);
        if (! in_array($answerFormat, QuestionBlankAnswer::formats(), true)) {
            throw new \InvalidArgumentException('Invalid answer format.');
        }

        return DB::transaction(function () use ($run, $question, $payload, $user, $correctAnswer, $answerFormat) {
            $question->update([
                'question_text' => trim((string) $payload['question_text']),
                'explanation' => trim((string) ($payload['explanation'] ?? '')) ?: null,
                'method_hint' => trim((string) ($payload['method_hint'] ?? '')) ?: null,
                'difficulty' => trim((string) ($payload['difficulty'] ?? '')) ?: null,
            ]);

            $question->blankAnswer()->updateOrCreate(
                ['question_id' => $question->id],
                [
                    'answer_format' => $answerFormat,
                    'correct_answer' => $correctAnswer,
                    'decimal_places' => $answerFormat === QuestionBlankAnswer::FORMAT_DECIMAL
                        ? ($payload['decimal_places'] ?? null)
                        : null,
                ],
            );

            return $this->finalizeVerifiedQuestion($run, $question->fresh(['blankAnswer']), $user);
        });
    }

    private function finalizeVerifiedQuestion(
        ContentVerificationRun $run,
        Question $question,
        User $user,
    ): ContentVerificationCheck {
        $check = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->where('question_id', $question->id)
            ->firstOrFail();

        $task = $run->task;
        $isFillInBlank = $question->isFillInBlank();
        // Fill-in-blanks: human verify after Gemini clears the Gemini gate (no second paste).
        // MCQs on published tasks still queue a Gemini recheck when AI flagged them.
        // A Gemini flag stays open until a later paste says Correct. A manual save does not clear it.
        $queueGeminiRecheck = ! $isFillInBlank
            && in_array($check->ai_verdict, [
                ContentAiVerificationService::VERDICT_NEEDS_FIX,
                ContentAiVerificationService::VERDICT_NEEDS_DIAGRAM,
            ], true);

        if ($queueGeminiRecheck) {
            $recheckPayload = array_fill_keys(ContentVerificationCheck::CHECK_FIELDS, false);
            $recheckPayload['diagram_note'] = filled($question->fresh()->diagram_url)
                ? 'Diagram reviewed'
                : 'No diagram needed';
            $recheckPayload['verified_at'] = null;
            $recheckPayload['skipped'] = false;
            $recheckPayload['skip_reason'] = null;
            $recheckPayload['skipped_at'] = null;
            $recheckPayload['ai_verdict'] = null;
            $recheckPayload['ai_confidence'] = null;
            $recheckPayload['ai_note'] = 'Fixed manually — pending Gemini recheck';
            $recheckPayload['ai_reviewed_at'] = null;

            $check->update($recheckPayload);
        } else {
            $payloadChecks = array_fill_keys(ContentVerificationCheck::CHECK_FIELDS, false);
            foreach (ContentVerificationCheck::requiredFieldsFor($question) as $field) {
                $payloadChecks[$field] = true;
            }
            $payloadChecks['diagram_note'] = filled($question->fresh()->diagram_url)
                ? 'Diagram reviewed'
                : 'No diagram needed';
            $payloadChecks['verified_at'] = now();
            $payloadChecks['skipped'] = false;
            $payloadChecks['skip_reason'] = null;
            $payloadChecks['skipped_at'] = null;

            $note = $isFillInBlank
                ? 'Fill-in-blank verified'
                : (filled($check->ai_note) ? 'Fixed after Gemini — verified' : 'Question verified');
            $payloadChecks = array_merge(
                $payloadChecks,
                $this->geminiApprovePayloadForHumanVerify($check, $note),
            );

            $check->update($payloadChecks);
        }

        $this->syncTaskStatus($run);

        $fresh = $check->fresh();
        $this->maybeCompleteRunIfAllVerified($run->fresh());
        app(QuestionIssueReportService::class)->resolveAfterQuestionFixed(
            (int) $question->id,
            $user,
            'Fixed during verification — please re-attempt',
        );

        return $fresh;
    }

    public function attachDiagram(
        ContentVerificationRun $run,
        int $questionId,
        \Illuminate\Http\UploadedFile $file,
        User $user,
    ): Question {
        $this->assertCanEditRun($run, $user);
        $question = $this->questionForRun($run, $questionId);
        $this->diagrams->attach($question, $file);

        return $question->fresh();
    }

    public function removeDiagram(
        ContentVerificationRun $run,
        int $questionId,
        User $user,
    ): Question {
        $this->assertCanEditRun($run, $user);
        $question = $this->questionForRun($run, $questionId);
        $this->diagrams->deleteForQuestion($question);

        return $question->fresh();
    }

    public function saveCheck(
        ContentVerificationRun $run,
        int $questionId,
        array $checks,
        User $user,
    ): ContentVerificationCheck {
        $this->assertCanEditRun($run, $user);

        $check = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->where('question_id', $questionId)
            ->firstOrFail();

        $payload = [];
        foreach (ContentVerificationCheck::CHECK_FIELDS as $field) {
            $payload[$field] = (bool) ($checks[$field] ?? false);
        }
        $payload['diagram_note'] = $checks['diagram_note'] ?? $check->diagram_note ?? 'No diagram needed';
        $question = $this->questionForRun($run, $questionId);
        $allRequiredChecked = collect($payload)
            ->only(ContentVerificationCheck::requiredFieldsFor($question))
            ->every(fn ($v) => (bool) $v);
        $payload['verified_at'] = $allRequiredChecked ? now() : null;

        if ($payload['verified_at']) {
            $payload = array_merge(
                $payload,
                $this->geminiApprovePayloadForHumanVerify(
                    $check,
                    $user->isAdmin() ? 'Admin verified' : 'Uploader verified',
                ),
            );
        }

        $check->update($payload);

        $this->syncTaskStatus($run);
        $this->maybeCompleteRunIfAllVerified($run->fresh());

        return $check->fresh();
    }

    /**
     * Mark questions verified as-is (no content rewrite) — used by admin batch review.
     *
     * @param  list<int>  $questionIds
     * @return int Number of questions marked verified
     */
    public function markVerifiedBatch(ContentVerificationRun $run, array $questionIds, User $user): int
    {
        $this->assertCanEditRun($run, $user);

        $allowedIds = $this->questionIdsForChapter($run->task);
        $ids = collect($questionIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && in_array($id, $allowedIds, true))
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            throw new \InvalidArgumentException('Select at least one question to mark verified.');
        }

        $marked = 0;

        DB::transaction(function () use ($run, $ids, &$marked) {
            $questions = Question::query()
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');

            foreach ($ids as $questionId) {
                $check = ContentVerificationCheck::query()->firstOrCreate(
                    [
                        'content_verification_run_id' => $run->id,
                        'question_id' => $questionId,
                    ],
                    ['diagram_note' => 'No diagram needed'],
                );

                $question = $questions->get($questionId);
                $payload = array_fill_keys(ContentVerificationCheck::CHECK_FIELDS, false);
                foreach (ContentVerificationCheck::requiredFieldsFor($question ?? new Question(['type' => Question::TYPE_MCQ])) as $field) {
                    $payload[$field] = true;
                }
                $payload['diagram_note'] = filled($question?->diagram_path)
                    ? 'Diagram reviewed'
                    : 'No diagram needed';
                $payload['verified_at'] = now();
                $payload['skipped'] = false;
                $payload['skip_reason'] = null;
                $payload['skipped_at'] = null;
                $payload['ai_verdict'] = ContentAiVerificationService::VERDICT_APPROVE;
                $payload['ai_confidence'] = 'high';
                $payload['ai_note'] = 'Admin batch verified';
                $payload['ai_reviewed_at'] = now();
                $check->update($payload);
                $marked++;
                app(ContentUploadTaskService::class)->completeQuestionCorrection($run->task, (int) $questionId);
            }

            $this->syncTaskStatus($run);
        });

        $this->maybeCompleteRunIfAllVerified($run->fresh());

        return $marked;
    }

    /**
     * Skip an irrelevant question — counts as reviewed, excluded from uploader pay.
     */
    public function skipQuestion(
        ContentVerificationRun $run,
        int $questionId,
        User $user,
        ?string $reason = null,
    ): ContentVerificationCheck {
        $this->assertCanEditRun($run, $user);
        $this->questionForRun($run, $questionId);

        $check = ContentVerificationCheck::query()->firstOrCreate(
            [
                'content_verification_run_id' => $run->id,
                'question_id' => $questionId,
            ],
            ['diagram_note' => 'No diagram needed'],
        );

        $check->update([
            'skipped' => true,
            'skip_reason' => filled($reason) ? trim($reason) : 'Irrelevant — skipped during verification',
            'skipped_at' => now(),
            'verified_at' => now(),
            // Skipped sums must clear the Gemini publish gate (same as Status: Skip).
            'ai_verdict' => ContentAiVerificationService::VERDICT_SKIP,
            'ai_confidence' => $check->ai_confidence ?: 'high',
            'ai_note' => filled($check->ai_note)
                ? $check->ai_note
                : 'Skipped during verification',
            'ai_reviewed_at' => $check->ai_reviewed_at ?? now(),
        ]);

        $this->syncTaskStatus($run);
        $this->maybeCompleteRunIfAllVerified($run->fresh());

        return $check->fresh();
    }

    public function unskipQuestion(
        ContentVerificationRun $run,
        int $questionId,
        User $user,
    ): ContentVerificationCheck {
        $this->assertCanEditRun($run, $user);
        $this->questionForRun($run, $questionId);

        $check = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->where('question_id', $questionId)
            ->firstOrFail();

        $allChecked = true;
        foreach (ContentVerificationCheck::CHECK_FIELDS as $field) {
            if (! $check->{$field}) {
                $allChecked = false;
                break;
            }
        }

        $clearSkipVerdict = $check->ai_verdict === ContentAiVerificationService::VERDICT_SKIP;

        $check->update([
            'skipped' => false,
            'skip_reason' => null,
            'skipped_at' => null,
            'verified_at' => $allChecked ? ($check->verified_at ?? now()) : null,
            'ai_verdict' => $clearSkipVerdict ? null : $check->ai_verdict,
            'ai_note' => $clearSkipVerdict ? null : $check->ai_note,
            'ai_confidence' => $clearSkipVerdict ? null : $check->ai_confidence,
            'ai_reviewed_at' => $clearSkipVerdict ? null : $check->ai_reviewed_at,
        ]);

        $this->syncTaskStatus($run);

        return $check->fresh();
    }

    /**
     * Reset verification ticks only for the given question IDs (all runs on the task).
     *
     * @param  list<int>  $questionIds
     */
    public function resetVerificationForQuestions(ContentUploadTask $task, array $questionIds): void
    {
        $ids = collect($questionIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            $this->resetAllVerification($task);

            return;
        }

        $runs = ContentVerificationRun::query()
            ->where('content_upload_task_id', $task->id)
            ->get();

        foreach ($runs as $run) {
            $reset = array_fill_keys(ContentVerificationCheck::CHECK_FIELDS, false);
            $reset['verified_at'] = null;
            $reset['skipped'] = false;
            $reset['skip_reason'] = null;
            $reset['skipped_at'] = null;

            ContentVerificationCheck::query()
                ->where('content_verification_run_id', $run->id)
                ->whereIn('question_id', $ids)
                ->update($reset);

            if ($run->status === ContentVerificationRun::STATUS_COMPLETED) {
                $run->update([
                    'status' => ContentVerificationRun::STATUS_IN_PROGRESS,
                    'completed_at' => null,
                ]);
            }
        }
    }

    public function completeRun(ContentVerificationRun $run, User $user): ContentVerificationRun
    {
        $this->assertCanEditRun($run, $user);

        $incomplete = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->get();

        $questions = Question::query()
            ->whereIn('id', $incomplete->pluck('question_id'))
            ->get()
            ->keyBy('id');

        $incompleteCount = $incomplete
            ->filter(fn (ContentVerificationCheck $c) => ! $c->isCompleteFor($questions->get($c->question_id) ?? new Question(['type' => Question::TYPE_MCQ])))
            ->count();

        if ($incompleteCount > 0) {
            throw new \InvalidArgumentException("{$incompleteCount} question(s) still need verification.");
        }

        $task = $run->task;
        if ($task) {
            $this->assertGeminiReadyForPublish($task, $user);
        }

        $this->markRunAndTaskVerified($run);

        return $run->fresh();
    }

    /**
     * Uploader must finish Gemini paste review (or skip / human-clear flagged rows)
     * before a chapter can be marked verified or submitted for admin publish.
     */
    public function assertGeminiReadyForPublish(ContentUploadTask $task, User $user): void
    {
        if ($task->isFillBlankConversion()) {
            return;
        }

        $progress = $this->progressForTask($task, $user);

        if (! ($progress['can_gemini'] ?? false)) {
            return;
        }

        $pending = (int) ($progress['pending'] ?? 0);
        if ($pending <= 0) {
            return;
        }

        throw new \InvalidArgumentException(
            "Run the Gemini check before you submit ({$pending} still pending). Fix anything Gemini flags, paste Gemini again, and submit only when every question is Correct.",
        );
    }

    /**
     * When every check on the run is complete, mark run completed and task verified
     * so the list leaves "Verifying" and admin can publish.
     */
    public function maybeCompleteRunIfAllVerified(?ContentVerificationRun $run): void
    {
        if (! $run || $run->status === ContentVerificationRun::STATUS_COMPLETED) {
            return;
        }

        $task = $run->task;
        if (! $task) {
            return;
        }

        $allowedIds = $this->questionIdsForChapter($task);
        if ($allowedIds === []) {
            return;
        }

        $checks = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->whereIn('question_id', $allowedIds)
            ->get()
            ->keyBy('question_id');

        if ($checks->count() < count($allowedIds)) {
            return;
        }

        $questions = Question::query()
            ->whereIn('id', $allowedIds)
            ->get()
            ->keyBy('id');

        if ($checks->contains(fn (ContentVerificationCheck $check) => ! $check->isCompleteFor(
            $questions->get($check->question_id) ?? new Question(['type' => Question::TYPE_MCQ]),
        ))) {
            return;
        }

        // Do not auto-advance to verified until Gemini review is finished.
        $assignee = $run->user_id
            ? User::query()->find($run->user_id)
            : null;
        if ($assignee && $this->geminiStillPending($task, $assignee)) {
            return;
        }

        $this->markRunAndTaskVerified($run);
    }

    public function geminiStillPending(ContentUploadTask $task, User $user): bool
    {
        if ($task->isFillBlankConversion()) {
            return false;
        }

        $progress = $this->progressForTask($task, $user);

        return (bool) ($progress['can_gemini'] ?? false)
            && (int) ($progress['pending'] ?? 0) > 0;
    }

    private function markRunAndTaskVerified(ContentVerificationRun $run): void
    {
        $run->update([
            'status' => ContentVerificationRun::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);

        $task = $run->task;
        if (! $task) {
            return;
        }

        if (in_array($task->status, [
            ContentUploadTask::STATUS_UPLOADED,
            ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
        ], true)) {
            $task->update(['status' => ContentUploadTask::STATUS_VERIFIED]);
        }
    }

    public function resetAllVerification(ContentUploadTask $task): void
    {
        $runs = ContentVerificationRun::query()
            ->where('content_upload_task_id', $task->id)
            ->get();

        foreach ($runs as $run) {
            $reset = array_fill_keys(ContentVerificationCheck::CHECK_FIELDS, false);
            $reset['verified_at'] = null;
            $reset['skipped'] = false;
            $reset['skip_reason'] = null;
            $reset['skipped_at'] = null;
            $reset['ai_verdict'] = null;
            $reset['ai_confidence'] = null;
            $reset['ai_note'] = null;
            $reset['ai_reviewed_at'] = null;

            ContentVerificationCheck::query()
                ->where('content_verification_run_id', $run->id)
                ->update($reset);

            if ($run->status === ContentVerificationRun::STATUS_COMPLETED) {
                $run->update([
                    'status' => ContentVerificationRun::STATUS_IN_PROGRESS,
                    'completed_at' => null,
                ]);
            }
        }
    }

    /**
     * Clear all Gemini / verification ticks so admin can re-check a published chapter.
     */
    public function resetForGeminiReview(ContentUploadTask $task, User $user): ContentVerificationRun
    {
        if ($task->isFillBlankConversion()) {
            throw new \InvalidArgumentException('Fill-in-blank conversion tasks do not use Gemini MCQ review.');
        }

        if ($task->textbookChapter?->mcqWorksheetIds() === []) {
            throw new \InvalidArgumentException('This chapter has no MCQ worksheets to review.');
        }

        $this->resetAllVerification($task);

        return $this->resolveRun($task, $user);
    }

    /**
     * @param  iterable<ContentUploadTask>  $tasks
     * @return array<int, array<string, mixed>>
     */
    public function progressForTasks(iterable $tasks, User $user): array
    {
        $taskList = collect($tasks)->filter(fn ($task) => $task instanceof ContentUploadTask)->values();

        if ($taskList->isEmpty()) {
            return [];
        }

        $taskIds = $taskList->pluck('id')->all();
        $ownerIds = [];
        foreach ($taskList as $task) {
            $ownerIds[(int) $task->id] = $this->runOwnerId($task, $user);
        }

        $runs = ContentVerificationRun::query()
            ->whereIn('content_upload_task_id', $taskIds)
            ->whereIn('user_id', array_values(array_unique($ownerIds)))
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (ContentVerificationRun $run) => $run->content_upload_task_id.'_'.$run->user_id);

        $questionIdsByTask = $this->batchQuestionIdsForTasks($taskList);
        $allRunIds = $runs->flatten(1)->pluck('id')->unique()->values()->all();
        $checksByRun = $allRunIds === []
            ? collect()
            : ContentVerificationCheck::query()
                ->whereIn('content_verification_run_id', $allRunIds)
                ->get([
                    'id',
                    'content_verification_run_id',
                    'question_id',
                    'verified_at',
                    'skipped',
                    'ai_verdict',
                ])
                ->groupBy('content_verification_run_id');

        $out = [];

        foreach ($taskList as $task) {
            $ownerId = $ownerIds[(int) $task->id];
            $key = $task->id.'_'.$ownerId;
            $questionIds = $questionIdsByTask[(int) $task->id] ?? [];
            $run = $this->pickRunFromCandidates(
                $runs->get($key, collect()),
                $task,
                $questionIds,
                $checksByRun,
            );
            $runChecks = $run
                ? $checksByRun->get($run->id, collect())->keyBy('question_id')
                : collect();
            $out[(int) $task->id] = $this->buildProgressSummary(
                $task,
                $run,
                includeSetRows: false,
                questionIds: $questionIds,
                checks: $runChecks,
            );
        }

        return $out;
    }

    /**
     * @return array{
     *     total: int,
     *     verified: int,
     *     pending: int,
     *     skipped: int,
     *     percent: int,
     *     sets: list<array{part: int, set_code: string, total: int, verified: int, pending: int}>,
     *     can_gemini: bool
     * }
     */
    public function progressForTask(ContentUploadTask $task, User $user): array
    {
        $run = $this->findRunForProgress($task, $user);

        return $this->buildProgressSummary($task, $run);
    }

    /**
     * @return array{
     *     total: int,
     *     verified: int,
     *     pending: int,
     *     skipped: int,
     *     percent: int,
     *     sets: list<array{part: int, set_code: string, total: int, verified: int, pending: int}>,
     *     can_gemini: bool
     * }
     */
    private function buildProgressSummary(
        ContentUploadTask $task,
        ?ContentVerificationRun $run,
        bool $includeSetRows = true,
        ?array $questionIds = null,
        $checks = null,
    ): array {
        $empty = [
            'total' => 0,
            'verified' => 0,
            'pending' => 0,
            'skipped' => 0,
            'percent' => 0,
            'sets' => [],
            'can_gemini' => false,
        ];

        if ($task->isFillBlankConversion() || $task->isConceptPathBuild()) {
            return $empty;
        }

        $questionIds = $questionIds ?? $this->questionIdsForChapter($task);
        $total = count($questionIds);

        if ($total === 0) {
            return $empty;
        }

        $canGemini = in_array($task->status, [
            ContentUploadTask::STATUS_UPLOADED,
            ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_PUBLISHED,
        ], true);

        if ($checks === null) {
            $checks = $run
                ? ContentVerificationCheck::query()
                    ->where('content_verification_run_id', $run->id)
                    ->whereIn('question_id', $questionIds)
                    ->get()
                    ->keyBy('question_id')
                : collect();
        }

        $verified = 0;
        $skipped = 0;

        foreach ($questionIds as $questionId) {
            $check = $checks->get($questionId);

            if ($this->isGeminiSkipped($check)) {
                $skipped++;
            } elseif ($this->isGeminiSatisfied($check, null)) {
                $verified++;
            }
        }

        $pending = max(0, $total - $verified - $skipped);
        $percent = $total > 0 ? (int) round(($verified / $total) * 100) : 0;

        return [
            'total' => $total,
            'verified' => $verified,
            'pending' => $pending,
            'skipped' => $skipped,
            'percent' => $percent,
            'sets' => $includeSetRows
                ? $this->setProgressRows($task, $questionIds, $checks)
                : [],
            'can_gemini' => $canGemini,
        ];
    }

    /**
     * @param  list<int>  $questionIds
     * @param  \Illuminate\Support\Collection<int, ContentVerificationCheck>  $checks
     * @return list<array{part: int, set_code: string, total: int, verified: int, pending: int}>
     */
    private function setProgressRows(ContentUploadTask $task, array $questionIds, $checks): array
    {
        $chapter = $task->textbookChapter;
        $setPlan = is_array($chapter?->mcq_set_plan) ? $chapter->mcq_set_plan : [];

        if ($setPlan === []) {
            return [];
        }

        $questions = Question::query()->whereIn('id', $questionIds)->get()->keyBy('id');
        $rows = [];

        foreach (collect($setPlan)->values() as $index => $part) {
            $from = max(1, (int) ($part['q_from'] ?? 1));
            $to = max($from, (int) ($part['q_to'] ?? $from));
            $sliceIds = array_slice($questionIds, $from - 1, max(0, $to - $from + 1));
            $setVerified = 0;

            foreach ($sliceIds as $questionId) {
                $check = $checks->get($questionId);
                $question = $questions->get($questionId);

                if ($this->isGeminiSatisfied($check, $question)) {
                    $setVerified++;
                }
            }

            $setTotal = count($sliceIds);

            $rows[] = [
                'part' => $index + 1,
                'set_code' => (string) ($part['set_code'] ?? ''),
                'total' => $setTotal,
                'verified' => $setVerified,
                'pending' => max(0, $setTotal - $setVerified),
            ];
        }

        return $rows;
    }

    public function isGeminiApproved(?ContentVerificationCheck $check): bool
    {
        return $check
            && $check->ai_verdict === ContentAiVerificationService::VERDICT_APPROVE;
    }

    public function isGeminiSatisfied(?ContentVerificationCheck $check, ?Question $question = null): bool
    {
        if ($this->isGeminiApproved($check)) {
            return true;
        }

        if ($check && $this->isGeminiFlagged($check)) {
            return false;
        }

        if ($check && $check->verified_at !== null) {
            return true;
        }

        return $check
            && $question
            && $check->isCompleteFor($question);
    }

    public function isGeminiFlagged(?ContentVerificationCheck $check): bool
    {
        return $check
            && in_array($check->ai_verdict, [
                ContentAiVerificationService::VERDICT_NEEDS_FIX,
                ContentAiVerificationService::VERDICT_NEEDS_DIAGRAM,
            ], true);
    }

    public function isGeminiSkipped(?ContentVerificationCheck $check): bool
    {
        if (! $check) {
            return false;
        }

        // Manual Skip (Not paid) must count even if older rows lack ai_verdict=skip.
        return $check->skipped
            || $check->ai_verdict === ContentAiVerificationService::VERDICT_SKIP;
    }

    /**
     * Human saved after Gemini flagged Needs Verification / Needs Diagram.
     */
    public function isGeminiClearedByHumanFix(?ContentVerificationCheck $check): bool
    {
        return $check
            && $check->verified_at !== null
            && ! $check->skipped
            && in_array($check->ai_verdict, [
                ContentAiVerificationService::VERDICT_NEEDS_FIX,
                ContentAiVerificationService::VERDICT_NEEDS_DIAGRAM,
            ], true);
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     */
    public function countPendingGeminiQuestions(array $questions): int
    {
        return collect($questions)
            ->filter(fn (array $row) => ! $this->isGeminiDoneRow($row))
            ->count();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function isGeminiDoneRow(array $row): bool
    {
        if (! empty($row['is_skipped'])) {
            return true;
        }

        $verdict = $row['ai_verdict'] ?? null;

        if (in_array($verdict, [
            ContentAiVerificationService::VERDICT_APPROVE,
            ContentAiVerificationService::VERDICT_SKIP,
        ], true)) {
            return true;
        }

        if (in_array($verdict, [
            ContentAiVerificationService::VERDICT_NEEDS_FIX,
            ContentAiVerificationService::VERDICT_NEEDS_DIAGRAM,
        ], true)) {
            return false;
        }

        return ! empty($row['is_verified']);
    }

    private function questionForRun(ContentVerificationRun $run, int $questionId): Question
    {
        $task = $run->task;
        $allowedIds = $this->questionIdsForChapter($task);

        if (! in_array($questionId, $allowedIds, true)) {
            throw new \InvalidArgumentException('Question does not belong to this chapter task.');
        }

        return Question::query()->with(['options', 'blankAnswer'])->findOrFail($questionId);
    }

    private function questionNeedsFigure(Question $question): bool
    {
        if (filled($question->diagram_path)) {
            return false;
        }

        $haystack = strtolower(strip_tags((string) $question->question_text.' '.(string) $question->explanation));

        return str_contains($haystack, 'requires a figure upload')
            || str_contains($haystack, 'needs_diagram')
            || str_contains($haystack, 'see the figure')
            || str_contains($haystack, 'see the graph')
            || str_contains($haystack, 'see the diagram')
            || str_contains($haystack, 'shown in the figure')
            || str_contains($haystack, 'shown in the graph');
    }

    private function assertCanEditRun(ContentVerificationRun $run, User $user): void
    {
        if ($user->isAdmin()) {
            if ($run->status === ContentVerificationRun::STATUS_COMPLETED && ! $this->adminMayEditCompletedRun($run->task)) {
                throw new \InvalidArgumentException('Reopen verification or send back to the uploader before editing.');
            }

            return;
        }

        if ($run->user_id !== $user->id) {
            throw new \InvalidArgumentException('You cannot edit this verification run.');
        }

        if ($run->status !== ContentVerificationRun::STATUS_COMPLETED) {
            return;
        }

        // Uploader locked verification but still needs to fix a sum before publish.
        if ($this->uploaderMayReopenCompletedRun($run->task, $user)) {
            $this->reopenCompletedRunForUploader($run);

            return;
        }

        throw new \InvalidArgumentException('Verification is locked. Ask admin to send this chapter back if you still need to edit.');
    }

    private function uploaderMayReopenCompletedRun(?ContentUploadTask $task, User $user): bool
    {
        if (! $task || (int) $task->assigned_to_user_id !== (int) $user->id) {
            return false;
        }

        return in_array($task->status, [
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ContentUploadTask::STATUS_PUBLISHED,
        ], true);
    }

    private function reopenCompletedRunForUploader(ContentVerificationRun $run): void
    {
        $run->update([
            'status' => ContentVerificationRun::STATUS_IN_PROGRESS,
            'completed_at' => null,
        ]);

        $task = $run->task;
        if ($task && in_array($task->status, [
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
        ], true)) {
            $task->update([
                'status' => ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
                'submitted_at' => null,
            ]);
        }
    }

    private function adminMayEditCompletedRun(?ContentUploadTask $task): bool
    {
        if (! $task) {
            return false;
        }

        return in_array($task->status, [
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_PUBLISHED,
        ], true);
    }

    /**
     * Gemini lives on the uploader's run. An admin opening the chapter must see that
     * run, not a blank checklist of their own.
     */
    private function runOwnerId(ContentUploadTask $task, User $viewer): int
    {
        $assigneeId = (int) $task->assigned_to_user_id;
        if ($assigneeId > 0 && $viewer->isAdmin() && $assigneeId !== (int) $viewer->id) {
            return $assigneeId;
        }

        return (int) $viewer->id;
    }

    private function runOwner(ContentUploadTask $task, User $viewer): User
    {
        $ownerId = $this->runOwnerId($task, $viewer);
        if ($ownerId === (int) $viewer->id) {
            return $viewer;
        }

        $assignee = $task->relationLoaded('assignee') ? $task->assignee : null;
        if ($assignee instanceof User && (int) $assignee->id === $ownerId) {
            return $assignee;
        }

        return User::query()->find($ownerId) ?? $viewer;
    }

    private function resolveRun(ContentUploadTask $task, User $user): ContentVerificationRun
    {
        $user = $this->runOwner($task, $user);

        $candidates = ContentVerificationRun::query()
            ->where('content_upload_task_id', $task->id)
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get();

        $best = $this->pickRunFromCandidates($candidates, $task);

        if ($best) {
            if ($best->status === ContentVerificationRun::STATUS_COMPLETED
                && in_array($task->status, [
                    ContentUploadTask::STATUS_UPLOADED,
                    ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
                ], true)
            ) {
                $best->update([
                    'status' => ContentVerificationRun::STATUS_IN_PROGRESS,
                    'completed_at' => null,
                ]);

                return $best->fresh();
            }

            return $best;
        }

        return DB::transaction(function () use ($task, $user) {
            if (in_array($task->status, [
                ContentUploadTask::STATUS_UPLOADED,
                ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ], true)) {
                $task->update(['status' => ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS]);
            }

            return ContentVerificationRun::create([
                'content_upload_task_id' => $task->id,
                'user_id' => $user->id,
                'status' => ContentVerificationRun::STATUS_IN_PROGRESS,
                'started_at' => now(),
            ]);
        });
    }

    private function syncTaskStatus(ContentVerificationRun $run): void
    {
        $task = $run->task;

        if ($task && $task->status === ContentUploadTask::STATUS_UPLOADED) {
            $task->update(['status' => ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS]);
        }
    }

    private function findRunForProgress(ContentUploadTask $task, User $viewer): ?ContentVerificationRun
    {
        $ownerId = $this->runOwnerId($task, $viewer);
        $candidates = ContentVerificationRun::query()
            ->where('content_upload_task_id', $task->id)
            ->where('user_id', $ownerId)
            ->orderByDesc('id')
            ->get();

        return $this->pickRunFromCandidates($candidates, $task);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContentVerificationRun>  $candidates
     */
    /**
     * @param  \Illuminate\Support\Collection<int, ContentVerificationRun>  $candidates
     * @param  list<int>  $questionIds
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, ContentVerificationCheck>>|null  $checksByRunGlobal
     */
    private function pickRunFromCandidates(
        $candidates,
        ContentUploadTask $task,
        ?array $questionIds = null,
        $checksByRunGlobal = null,
    ): ?ContentVerificationRun {
        if ($candidates->isEmpty()) {
            return null;
        }

        $questionIds = $questionIds ?? $this->questionIdsForChapter($task);
        if ($questionIds === []) {
            return $candidates->sortByDesc('id')->first();
        }

        $runIds = $candidates->pluck('id')->all();
        if ($checksByRunGlobal !== null) {
            $checksByRun = $candidates->mapWithKeys(
                fn (ContentVerificationRun $run) => [
                    $run->id => $checksByRunGlobal->get($run->id, collect())
                        ->filter(fn (ContentVerificationCheck $check) => in_array((int) $check->question_id, $questionIds, true))
                        ->values(),
                ],
            );
        } else {
            $checksByRun = ContentVerificationCheck::query()
                ->whereIn('content_verification_run_id', $runIds)
                ->whereIn('question_id', $questionIds)
                ->get(['id', 'content_verification_run_id', 'question_id', 'verified_at', 'skipped'])
                ->groupBy('content_verification_run_id');
        }

        $best = null;
        $bestScore = -1;

        foreach ($candidates as $run) {
            $checks = $checksByRun->get($run->id, collect());
            $done = $checks->filter(fn (ContentVerificationCheck $check) => $check->skipped
                || $check->verified_at !== null)->count();

            $score = ($done * 10)
                + ($run->status === ContentVerificationRun::STATUS_IN_PROGRESS ? 1 : 0);

            if ($score > $bestScore || ($score === $bestScore && $best && (int) $run->id > (int) $best->id)) {
                $bestScore = $score;
                $best = $run;
            }
        }

        return $best;
    }

    /**
     * Uploaders often finish via review ticks (saveCheck) without running Gemini paste.
     * Mirror completed human review into ai_verdict=approve so publish gates match reality.
     */
    private function reconcileHumanVerificationWithGemini(ContentVerificationRun $run): void
    {
        $task = $run->task;
        if (! $task || $task->isFillBlankConversion() || $task->isConceptPathBuild()) {
            return;
        }

        $questionIds = $this->questionIdsForChapter($task);
        if ($questionIds === []) {
            return;
        }

        $questions = Question::query()->whereIn('id', $questionIds)->get()->keyBy('id');
        $checks = ContentVerificationCheck::query()
            ->where('content_verification_run_id', $run->id)
            ->whereIn('question_id', $questionIds)
            ->get();

        $updated = false;

        foreach ($checks as $check) {
            $question = $questions->get($check->question_id);
            if (! $question || ! $check->isCompleteFor($question)) {
                continue;
            }

            $stamp = $this->geminiApprovePayloadForHumanVerify($check, 'Synced from completed review');
            if ($stamp === []) {
                continue;
            }

            $check->update($stamp);
            $updated = true;
        }

        if ($updated) {
            $this->maybeCompleteRunIfAllVerified($run->fresh());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function geminiApprovePayloadForHumanVerify(ContentVerificationCheck $check, string $note): array
    {
        if ($check->skipped) {
            return [];
        }

        if (in_array($check->ai_verdict, [
            ContentAiVerificationService::VERDICT_APPROVE,
            ContentAiVerificationService::VERDICT_SKIP,
        ], true)) {
            return [];
        }

        if (in_array($check->ai_verdict, [
            ContentAiVerificationService::VERDICT_NEEDS_FIX,
            ContentAiVerificationService::VERDICT_NEEDS_DIAGRAM,
        ], true)) {
            return [];
        }

        return [
            'ai_verdict' => ContentAiVerificationService::VERDICT_APPROVE,
            'ai_confidence' => $check->ai_confidence ?: 'high',
            'ai_note' => filled($check->ai_note) ? $check->ai_note : $note,
            'ai_reviewed_at' => $check->ai_reviewed_at ?? now(),
        ];
    }

    /**
     * @return array<int, array{set_code: ?string, set_number: ?int}>
     */
    private function questionMetaForChapter(ContentUploadTask $task): array
    {
        $chapter = $task->textbookChapter;

        if (! $chapter) {
            return [];
        }

        $meta = [];

        foreach ($chapter->mcqWorksheetIds() as $worksheetId) {
            $worksheet = Worksheet::query()
                ->with(['questions' => fn ($q) => $q->orderByPivot('sort_order')])
                ->find($worksheetId);

            if (! $worksheet) {
                continue;
            }

            foreach ($worksheet->questions as $question) {
                $meta[$question->id] = [
                    'set_code' => $worksheet->set_code,
                    'set_number' => $worksheet->set_number,
                ];
            }
        }

        return $meta;
    }

    /**
     * @return list<int>
     */
    private function questionIdsForChapter(ContentUploadTask $task): array
    {
        return array_map('intval', array_keys($this->questionMetaForChapter($task)));
    }

    /**
     * One query per batch of tasks (uploader dashboard) instead of N chapter walks.
     *
     * @param  \Illuminate\Support\Collection<int, ContentUploadTask>  $taskList
     * @return array<int, list<int>>
     */
    private function batchQuestionIdsForTasks($taskList): array
    {
        $out = [];
        $worksheetIds = [];
        $worksheetOrder = [];

        foreach ($taskList as $task) {
            $taskId = (int) $task->id;
            if ($task->isFillBlankConversion() || $task->isConceptPathBuild()) {
                $out[$taskId] = [];

                continue;
            }

            $chapter = $task->textbookChapter;
            if (! $chapter) {
                $out[$taskId] = [];

                continue;
            }

            $ordered = [];
            foreach ($chapter->mcqWorksheetIds() as $worksheetId) {
                $worksheetId = (int) $worksheetId;
                $worksheetIds[$worksheetId] = true;
                $ordered[] = $worksheetId;
            }
            $worksheetOrder[$taskId] = $ordered;
            $out[$taskId] = [];
        }

        if ($worksheetIds === []) {
            return $out;
        }

        $pivotRows = DB::table('worksheet_question')
            ->whereIn('worksheet_id', array_keys($worksheetIds))
            ->orderBy('worksheet_id')
            ->orderBy('sort_order')
            ->get(['worksheet_id', 'question_id']);

        $questionsByWorksheet = [];
        foreach ($pivotRows as $row) {
            $questionsByWorksheet[(int) $row->worksheet_id][] = (int) $row->question_id;
        }

        foreach ($worksheetOrder as $taskId => $orderedWorksheetIds) {
            $ids = [];
            foreach ($orderedWorksheetIds as $worksheetId) {
                foreach ($questionsByWorksheet[$worksheetId] ?? [] as $questionId) {
                    $ids[] = $questionId;
                }
            }
            $out[$taskId] = $ids;
        }

        return $out;
    }
}
