<?php

namespace App\Services;

use App\Models\GuidedAttemptQuestion;
use App\Models\QuestionResolutionItem;
use App\Models\SetAttempt;
use App\Models\SetAttemptAnswer;
use App\Models\SetAssignment;
use App\Models\Worksheet;
use App\Support\AnswerValidationService;
use App\Support\AssignmentMailer;
use App\Support\AssignmentProgress;
use App\Support\AttemptIntegrity;
use App\Support\AttemptTiming;
use App\Support\QuestionMethodHint;
use Illuminate\Support\Facades\DB;

class GuidedPracticeService
{
    public function __construct(
        private AnswerValidationService $answerValidation,
        private PracticeCorrectionQueueService $correctionQueue,
        private AssignmentPoolScore $poolScore,
    ) {}
    public function initialize(SetAttempt $attempt): void
    {
        if ($attempt->is_correction_practice) {
            if ($attempt->guidedQuestions()->exists()) {
                if (! $attempt->isGuided()) {
                    $attempt->update(['mode' => SetAttempt::MODE_GUIDED]);
                }

                $this->ensureAttemptReady($attempt);
            }

            return;
        }

        $assignment = $attempt->assignment()->with('practiceSet')->first();
        $expectedIds = $this->orderedWorksheetQuestions($assignment->practiceSet)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($attempt->guidedQuestions()->exists()) {
            if (! $attempt->isGuided()) {
                $attempt->update(['mode' => SetAttempt::MODE_GUIDED]);
            }

            $this->syncGuidedQueueWithWorksheet($attempt, $expectedIds);
            $this->ensureAttemptReady($attempt);

            return;
        }

        $this->createGuidedQuestions($attempt, $expectedIds);
    }

    /**
     * When a set grows after an attempt started (e.g. more textbook MCQs appended),
     * keep the guided queue aligned so the student sees every current question.
     *
     * @param  list<int>  $expectedIds
     */
    private function syncGuidedQueueWithWorksheet(SetAttempt $attempt, array $expectedIds): void
    {
        if ($expectedIds === [] || $attempt->status !== SetAttempt::STATUS_IN_PROGRESS) {
            return;
        }

        $existing = $attempt->guidedQuestions()->orderBy('sort_order')->get();
        $existingIds = $existing->pluck('question_id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($expectedIds, $existingIds));

        $movedOut = array_diff($existingIds, $expectedIds) !== [] && $this->mustAnswerCorrectlyToAdvance($attempt);

        if ($missing === [] && ! $movedOut) {
            return;
        }

        $untouched = (int) $attempt->current_question_index === 0
            && $existing->every(function (GuidedAttemptQuestion $row) {
                return in_array($row->phase, [
                    GuidedAttemptQuestion::PHASE_PENDING,
                    GuidedAttemptQuestion::PHASE_ANSWERING,
                ], true)
                    && $row->final_option_id === null
                    && $row->first_wrong_option_id === null
                    && ! $row->used_early_hint;
            });

        if ($untouched) {
            $attempt->guidedQuestions()->delete();
            $this->createGuidedQuestions($attempt, $expectedIds);

            return;
        }

        $nextOrder = ((int) $existing->max('sort_order')) + 1;

        foreach ($missing as $questionId) {
            GuidedAttemptQuestion::create([
                'set_attempt_id' => $attempt->id,
                'question_id' => $questionId,
                'sort_order' => $nextOrder++,
                'phase' => GuidedAttemptQuestion::PHASE_PENDING,
            ]);
        }
    }

    /**
     * @param  list<int>  $questionIds
     */
    public function initializeForQuestionIds(SetAttempt $attempt, array $questionIds): void
    {
        if ($questionIds === []) {
            throw new \InvalidArgumentException('No questions selected for correction practice.');
        }

        if ($attempt->guidedQuestions()->exists()) {
            if (! $attempt->isGuided()) {
                $attempt->update(['mode' => SetAttempt::MODE_GUIDED]);
            }

            $this->ensureAttemptReady($attempt);

            return;
        }

        $this->createGuidedQuestions($attempt, $questionIds);
    }

    /**
     * @param  list<int>  $questionIds
     */
    private function createGuidedQuestions(SetAttempt $attempt, array $questionIds): void
    {
        foreach (array_values($questionIds) as $index => $questionId) {
            GuidedAttemptQuestion::create([
                'set_attempt_id' => $attempt->id,
                'question_id' => $questionId,
                'sort_order' => $index,
                'phase' => $index === 0
                    ? GuidedAttemptQuestion::PHASE_ANSWERING
                    : GuidedAttemptQuestion::PHASE_PENDING,
            ]);
        }

        $attempt->update([
            'mode' => SetAttempt::MODE_GUIDED,
            'current_question_index' => 0,
        ]);
    }

    public function ensureAttemptReady(SetAttempt $attempt): void
    {
        if (! $attempt->isGuided() || $attempt->status !== SetAttempt::STATUS_IN_PROGRESS) {
            return;
        }

        if (! $attempt->is_correction_practice) {
            $attempt->loadMissing('assignment.practiceSet');
            $expectedIds = $this->orderedWorksheetQuestions($attempt->assignment->practiceSet)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            $this->syncGuidedQueueWithWorksheet($attempt, $expectedIds);
            $attempt->unsetRelation('guidedQuestions');
        }

        $attempt->loadMissing('guidedQuestions');

        if ($attempt->guidedQuestions->isEmpty()) {
            $this->initialize($attempt->fresh());

            return;
        }

        DB::transaction(function () use ($attempt) {
            $rows = $this->renumberGuidedRowsIfNeeded($attempt);

            $current = $this->findResolvableCurrentGuidedRow($rows, activatePending: true);

            if ($current) {
                if ((int) $attempt->current_question_index !== (int) $current->sort_order) {
                    $attempt->update(['current_question_index' => $current->sort_order]);
                }

                return;
            }

            if ($rows->every(fn (GuidedAttemptQuestion $row) => $row->isFinished())) {
                $this->finalize($attempt->fresh(['guidedQuestions', 'assignment']));
            }
        });
    }

    /**
     * @return \Illuminate\Support\Collection<int, GuidedAttemptQuestion>
     */
    private function renumberGuidedRowsIfNeeded(SetAttempt $attempt)
    {
        $rows = $attempt->guidedQuestions()->orderBy('sort_order')->get()->values();
        $needsRenumber = $rows->isNotEmpty()
            && ($rows->first()->sort_order !== 0
                || $rows->last()->sort_order !== ($rows->count() - 1));

        if ($needsRenumber) {
            foreach ($rows as $index => $row) {
                if ((int) $row->sort_order !== $index) {
                    $row->update(['sort_order' => $index]);
                }
            }

            $rows = $attempt->guidedQuestions()->orderBy('sort_order')->get()->values();
        }

        return $rows;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, GuidedAttemptQuestion>  $rows
     */
    private function findResolvableCurrentGuidedRow($rows, bool $activatePending = false): ?GuidedAttemptQuestion
    {
        $activePhases = [
            GuidedAttemptQuestion::PHASE_ANSWERING,
            GuidedAttemptQuestion::PHASE_RETRY,
            GuidedAttemptQuestion::PHASE_EXPLAINED,
        ];

        $current = $rows->first(fn (GuidedAttemptQuestion $row) => in_array($row->phase, $activePhases, true));

        if ($current) {
            return $current;
        }

        $pending = $rows->firstWhere('phase', GuidedAttemptQuestion::PHASE_PENDING);

        if (! $pending) {
            return null;
        }

        if ($activatePending) {
            $pending->update(['phase' => GuidedAttemptQuestion::PHASE_ANSWERING]);
        }

        return $pending->fresh();
    }

    public function canResume(SetAttempt $attempt): bool
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS) {
            return false;
        }

        if (! $attempt->isGuided()) {
            return true;
        }

        $attempt->loadMissing('guidedQuestions');

        $rows = $attempt->guidedQuestions->sortBy('sort_order')->values();

        if ($this->findResolvableCurrentGuidedRow($rows) !== null) {
            return true;
        }

        return $this->hasUnsyncedWorksheetQuestions($attempt);
    }

    /**
     * @return list<int>
     */
    public function expectedWorksheetQuestionIds(SetAttempt $attempt): array
    {
        $attempt->loadMissing('assignment.practiceSet');

        return $this->orderedWorksheetQuestions($attempt->assignment->practiceSet)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function hasUnsyncedWorksheetQuestions(SetAttempt $attempt): bool
    {
        if ($attempt->is_correction_practice) {
            return false;
        }

        $expectedIds = $this->expectedWorksheetQuestionIds($attempt);

        if ($expectedIds === []) {
            return false;
        }

        $attempt->loadMissing('guidedQuestions');
        $existingIds = $attempt->guidedQuestions
            ->pluck('question_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return count(array_diff($expectedIds, $existingIds)) > 0;
    }

    /**
     * Last-resort repair when an in-progress guided attempt has no resolvable question.
     */
    public function repairUnopenableInProgressAttempt(SetAttempt $attempt): void
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS || ! $attempt->isGuided()) {
            return;
        }

        $attempt->loadMissing('assignment.practiceSet');
        $expectedIds = $this->expectedWorksheetQuestionIds($attempt);

        if (! $attempt->is_correction_practice) {
            $this->syncGuidedQueueWithWorksheet($attempt, $expectedIds);
            $attempt->unsetRelation('guidedQuestions');
        }

        $attempt->loadMissing('guidedQuestions');

        if ($attempt->guidedQuestions->isEmpty() && $expectedIds !== []) {
            $this->createGuidedQuestions($attempt, $expectedIds);
            $attempt->unsetRelation('guidedQuestions');
            $attempt->load('guidedQuestions');
        }

        $rows = $this->renumberGuidedRowsIfNeeded($attempt);
        $current = $this->findResolvableCurrentGuidedRow($rows, activatePending: true);

        if ($current) {
            if ((int) $attempt->current_question_index !== (int) $current->sort_order) {
                $attempt->update(['current_question_index' => $current->sort_order]);
            }

            return;
        }

        if ($rows->isNotEmpty() && $rows->every(fn (GuidedAttemptQuestion $row) => $row->isFinished())) {
            $this->finalize($attempt->fresh(['guidedQuestions', 'assignment']));
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, \App\Models\Question>
     */
    private function orderedWorksheetQuestions(Worksheet $worksheet)
    {
        return $worksheet->questions()->orderBy('worksheet_question.sort_order')->get()->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(SetAttempt $attempt): array
    {
        if ($attempt->status === SetAttempt::STATUS_IN_PROGRESS && $attempt->isGuided()) {
            $this->ensureAttemptReady($attempt);
            $attempt->refresh();
        }

        $attempt->loadMissing([
            'assignment.practiceSet',
            'guidedQuestions.question.options',
            'guidedQuestions.question.blankAnswer',
        ]);

        if ($attempt->status === SetAttempt::STATUS_SUBMITTED) {
            return [
                'finished' => true,
                'summary' => $this->summary($attempt),
            ];
        }

        $guidedRows = $attempt->guidedQuestions->sortBy('sort_order')->values();
        $current = $guidedRows->firstWhere('sort_order', $attempt->current_question_index)
            ?? $this->findResolvableCurrentGuidedRow($guidedRows);

        if ($current && (int) $attempt->current_question_index !== (int) $current->sort_order) {
            $attempt->update(['current_question_index' => $current->sort_order]);
        }

        if (! $current) {
            $this->repairUnopenableInProgressAttempt($attempt);
            $attempt->refresh();
            $attempt->loadMissing([
                'assignment.practiceSet',
                'guidedQuestions.question.options',
                'guidedQuestions.question.blankAnswer',
            ]);

            if ($attempt->status === SetAttempt::STATUS_SUBMITTED) {
                return [
                    'finished' => true,
                    'summary' => $this->summary($attempt),
                ];
            }

            $guidedRows = $attempt->guidedQuestions->sortBy('sort_order')->values();
            $current = $guidedRows->firstWhere('sort_order', $attempt->current_question_index)
                ?? $this->findResolvableCurrentGuidedRow($guidedRows, activatePending: true);

            if ($current && (int) $attempt->current_question_index !== (int) $current->sort_order) {
                $attempt->update(['current_question_index' => $current->sort_order]);
            }
        }

        if (! $current) {
            return [
                'finished' => true,
                'summary' => $this->summary($attempt),
            ];
        }

        $question = $current->question;
        $mustCorrect = $this->mustAnswerCorrectlyToAdvance($attempt);
        $answerable = in_array($current->phase, [
            GuidedAttemptQuestion::PHASE_ANSWERING,
            GuidedAttemptQuestion::PHASE_RETRY,
            GuidedAttemptQuestion::PHASE_EXPLAINED,
        ], true);

        return [
            'finished' => false,
            'progress' => [
                'current' => $attempt->current_question_index + 1,
                'total' => $guidedRows->count(),
            ],
            'phase' => $current->phase,
            'show_explanation' => (bool) $current->used_early_hint,
            'can_give_up' => $answerable,
            'can_report_issue' => $answerable && ! $mustCorrect,
            'can_show_hint' => in_array($current->phase, [
                GuidedAttemptQuestion::PHASE_ANSWERING,
                GuidedAttemptQuestion::PHASE_RETRY,
            ], true) && ! $current->used_early_hint,
            'must_correct' => $mustCorrect,
            'case_view' => $mustCorrect ? $this->caseView($guidedRows, $current) : null,
            'feedback' => null,
            'question' => $this->formatQuestion($question, $attempt->current_question_index + 1, $current),
            'practice_set' => [
                'set_code' => $attempt->assignment->practiceSet->set_code,
                'set_number' => $attempt->assignment->practiceSet->set_number,
                'kind_label' => $mustCorrect ? 'Word problems · test' : 'Practice',
                'must_correct' => $mustCorrect,
            ],
            'attempt' => [
                'id' => $attempt->id,
                'started_at' => $attempt->started_at->toIso8601String(),
                ...AttemptTiming::payloadForAttempt($attempt),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function submitAnswer(SetAttempt $attempt, ?int $optionId = null, ?string $answerText = null): array
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS || ! $attempt->isGuided()) {
            throw new \InvalidArgumentException('This guided practice session is not active.');
        }

        $this->assertNotIntegrityLocked($attempt);

        $attempt->loadMissing([
            'guidedQuestions.question.options',
            'guidedQuestions.question.blankAnswer',
        ]);
        $current = $attempt->guidedQuestions->firstWhere('sort_order', $attempt->current_question_index);

        if (! $current || $current->isFinished()) {
            throw new \InvalidArgumentException('No active question in this practice session.');
        }

        if (! in_array($current->phase, [
            GuidedAttemptQuestion::PHASE_ANSWERING,
            GuidedAttemptQuestion::PHASE_RETRY,
            GuidedAttemptQuestion::PHASE_EXPLAINED,
        ], true)) {
            throw new \InvalidArgumentException('You cannot answer this question in its current state.');
        }

        $question = $current->question;
        $isCorrect = false;
        $resolvedOptionId = null;
        $resolvedAnswerText = null;

        if ($question->isFillInBlank()) {
            if (! filled($answerText)) {
                throw new \InvalidArgumentException('Enter an answer before submitting.');
            }

            $resolvedAnswerText = trim($answerText);
            $isCorrect = $this->answerValidation->isCorrect($question, $resolvedAnswerText);
        } else {
            if (! $optionId) {
                throw new \InvalidArgumentException('Select an option before submitting.');
            }

            $option = $question->options->firstWhere('id', $optionId);

            if (! $option) {
                throw new \InvalidArgumentException('Invalid option selected.');
            }

            $resolvedOptionId = $optionId;
            $isCorrect = (bool) $option->is_correct;
        }

        return DB::transaction(function () use ($attempt, $current, $resolvedOptionId, $resolvedAnswerText, $isCorrect) {
            $feedback = match ($current->phase) {
                GuidedAttemptQuestion::PHASE_ANSWERING => $this->handleFirstTry($current, $resolvedOptionId, $resolvedAnswerText, $isCorrect),
                GuidedAttemptQuestion::PHASE_RETRY => $this->handleSecondTry($current, $resolvedOptionId, $resolvedAnswerText, $isCorrect),
                GuidedAttemptQuestion::PHASE_EXPLAINED => $this->handleAfterExplanation($current, $resolvedOptionId, $resolvedAnswerText, $isCorrect),
                default => throw new \InvalidArgumentException('Unexpected question phase.'),
            };

            if ($current->fresh()->isFinished()) {
                $this->correctionQueue->syncFromGuidedQuestion($current->fresh(), $attempt);
                $this->advanceOrFinalize($attempt);
            }

            if ($this->mustAnswerCorrectlyToAdvance($attempt) && in_array($feedback['type'] ?? '', ['retry', 'incorrect'], true)) {
                $feedback['message'] = 'Not correct. Stay on this sum and submit again. If you cannot solve it, tap Need help to skip.';
            }

            $payload = $this->buildPayload($attempt->fresh([
                'assignment.practiceSet',
                'guidedQuestions.question.options',
                'guidedQuestions.question.blankAnswer',
            ]));
            $payload['feedback'] = $feedback;

            return $payload;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function requestEarlyHint(SetAttempt $attempt): array
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS || ! $attempt->isGuided()) {
            throw new \InvalidArgumentException('This guided practice session is not active.');
        }

        $attempt->loadMissing(['guidedQuestions', 'assignment']);
        $current = $attempt->guidedQuestions->firstWhere('sort_order', $attempt->current_question_index);

        if (! $current || ! in_array($current->phase, [
            GuidedAttemptQuestion::PHASE_ANSWERING,
            GuidedAttemptQuestion::PHASE_RETRY,
        ], true)) {
            throw new \InvalidArgumentException('You cannot request a hint on this question right now.');
        }

        return DB::transaction(function () use ($attempt, $current) {
            $current->update([
                'phase' => GuidedAttemptQuestion::PHASE_EXPLAINED,
                'used_early_hint' => true,
            ]);

            $payload = $this->buildPayload($attempt->fresh([
                'assignment.practiceSet',
                'guidedQuestions.question.options',
                'guidedQuestions.question.blankAnswer',
            ]));
            $payload['feedback'] = [
                'type' => 'explained',
                'message' => 'Method shown. This sum will not count toward your first-try score — answer when ready.',
            ];

            return $payload;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function giveUp(SetAttempt $attempt): array
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS || ! $attempt->isGuided()) {
            throw new \InvalidArgumentException('This guided practice session is not active.');
        }

        // Asking for teacher help must always work — even if a test attempt was locked.
        $attempt->loadMissing(['guidedQuestions', 'assignment']);
        $current = $attempt->guidedQuestions->firstWhere('sort_order', $attempt->current_question_index);

        if (! $current || ! in_array($current->phase, [
            GuidedAttemptQuestion::PHASE_ANSWERING,
            GuidedAttemptQuestion::PHASE_RETRY,
            GuidedAttemptQuestion::PHASE_EXPLAINED,
        ], true)) {
            throw new \InvalidArgumentException('You cannot ask for help on this question right now.');
        }

        return DB::transaction(function () use ($attempt, $current) {
            $current->update([
                'phase' => GuidedAttemptQuestion::PHASE_GIVEN_UP,
                'gave_up' => true,
                'final_is_correct' => false,
            ]);

            $this->correctionQueue->syncFromGuidedQuestion($current->fresh(), $attempt);
            $this->queueForResolution($attempt, $current);
            $this->advanceOrFinalize($attempt);

            $payload = $this->buildPayload($attempt->fresh([
                'assignment.practiceSet',
                'guidedQuestions.question.options',
                'guidedQuestions.question.blankAnswer',
            ]));
            $payload['help_requested'] = true;

            return $payload;
        });
    }

    /**
     * Advance after a student reports a misprint (called from QuestionIssueReportService).
     */
    public function advanceAfterIssueReport(SetAttempt $attempt): void
    {
        $attempt->loadMissing('assignment.practiceSet');

        if ($this->mustAnswerCorrectlyToAdvance($attempt)) {
            throw new \InvalidArgumentException('Answer this sum correctly before moving on.');
        }

        $this->advanceOrFinalize($attempt);
    }

    public function mustAnswerCorrectlyToAdvance(SetAttempt $attempt): bool
    {
        $attempt->loadMissing('assignment.practiceSet');

        return (bool) $attempt->assignment?->practiceSet?->isMmwp();
    }

    /**
     * @return array<string, mixed>
     */
    private function handleFirstTry(GuidedAttemptQuestion $current, ?int $optionId, ?string $answerText, bool $isCorrect): array
    {
        if ($isCorrect) {
            $current->update([
                'phase' => GuidedAttemptQuestion::PHASE_DONE,
                'first_try_correct' => true,
                'final_option_id' => $optionId,
                'final_answer_text' => $answerText,
                'final_is_correct' => true,
            ]);

            return [
                'type' => 'correct',
                'message' => 'Correct on the first try. Well done.',
            ];
        }

        $current->update([
            'phase' => GuidedAttemptQuestion::PHASE_RETRY,
            'wrong_before_explanation' => 1,
            'first_wrong_option_id' => $optionId,
            'first_wrong_answer_text' => $answerText,
        ]);

        return [
            'type' => 'retry',
            'message' => 'Not quite. Try once more, or tap Show hint if you want the method (no first-try mark).',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleSecondTry(GuidedAttemptQuestion $current, ?int $optionId, ?string $answerText, bool $isCorrect): array
    {
        if ($isCorrect) {
            $current->update([
                'phase' => GuidedAttemptQuestion::PHASE_DONE,
                'final_option_id' => $optionId,
                'final_answer_text' => $answerText,
                'final_is_correct' => true,
            ]);

            return [
                'type' => 'correct',
                'message' => 'Correct. Good recovery.',
            ];
        }

        $current->update([
            'phase' => GuidedAttemptQuestion::PHASE_RETRY,
            'wrong_before_explanation' => 2,
            'second_wrong_option_id' => $optionId,
            'second_wrong_answer_text' => $answerText,
        ]);

        return [
            'type' => 'retry',
            'message' => 'Still not correct. Try again, tap Show hint for the method, or I need help for your teacher.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleAfterExplanation(GuidedAttemptQuestion $current, ?int $optionId, ?string $answerText, bool $isCorrect): array
    {
        if ($isCorrect) {
            $current->update([
                'phase' => GuidedAttemptQuestion::PHASE_DONE,
                'corrected_after_help' => true,
                'final_option_id' => $optionId,
                'final_answer_text' => $answerText,
                'final_is_correct' => true,
            ]);

            return [
                'type' => 'correct',
                'message' => 'Correct after using the method. This does not count in your first-try score.',
            ];
        }

        return [
            'type' => 'incorrect',
            'message' => 'Still not correct. Read the method again, try once more, or tap I need help for your teacher.',
        ];
    }

    /**
     * Grade every filled sub-question of the word problem on screen.
     *
     * @param  array<int|string, ?string>  $answers  keyed by question id
     * @return array<string, mixed>
     */
    public function submitCaseAnswers(SetAttempt $attempt, array $answers): array
    {
        if ($attempt->status !== SetAttempt::STATUS_IN_PROGRESS || ! $attempt->isGuided()
            || ! $this->mustAnswerCorrectlyToAdvance($attempt)) {
            throw new \InvalidArgumentException('This word-problem test is not active.');
        }

        $this->assertNotIntegrityLocked($attempt);

        $filled = $this->activeCaseRows($attempt)
            ->filter(fn (GuidedAttemptQuestion $row) => ! $row->isFinished()
                && trim((string) ($answers[$row->question_id] ?? '')) !== '');

        if ($filled->isEmpty()) {
            throw new \InvalidArgumentException('Enter at least one answer before submitting.');
        }

        return DB::transaction(function () use ($attempt, $filled, $answers) {
            $wrongIds = [];

            foreach ($filled as $row) {
                $text = trim((string) $answers[$row->question_id]);
                $isCorrect = $this->answerValidation->isCorrect($row->question, $text);

                if ($row->phase === GuidedAttemptQuestion::PHASE_PENDING) {
                    $row->update(['phase' => GuidedAttemptQuestion::PHASE_ANSWERING]);
                }

                match ($row->phase) {
                    GuidedAttemptQuestion::PHASE_ANSWERING => $this->handleFirstTry($row, null, $text, $isCorrect),
                    GuidedAttemptQuestion::PHASE_RETRY => $this->handleSecondTry($row, null, $text, $isCorrect),
                    default => $this->handleAfterExplanation($row, null, $text, $isCorrect),
                };

                if ($isCorrect) {
                    $this->correctionQueue->syncFromGuidedQuestion($row->fresh(), $attempt);
                } else {
                    $wrongIds[] = (int) $row->question_id;
                }
            }

            $this->advanceOrFinalize($attempt);

            return [
                'type' => $wrongIds === [] ? 'correct' : 'retry',
                'message' => $wrongIds === []
                    ? 'Correct. Well done.'
                    : 'Some answers are not correct. Try them again, or tap Need help on a part you cannot solve.',
                'wrong_ids' => $wrongIds,
            ];
        });
    }

    /**
     * Point the attempt at one sub-question of the word problem on screen (for hint / Need help).
     */
    public function focusCaseQuestion(SetAttempt $attempt, int $questionId): void
    {
        if (! $attempt->isGuided() || ! $this->mustAnswerCorrectlyToAdvance($attempt)) {
            return;
        }

        $row = $this->activeCaseRows($attempt)->firstWhere('question_id', $questionId);

        if (! $row || $row->isFinished()) {
            throw new \InvalidArgumentException('That part is not open on this word problem.');
        }

        if ($row->phase === GuidedAttemptQuestion::PHASE_PENDING) {
            $row->update(['phase' => GuidedAttemptQuestion::PHASE_ANSWERING]);
        }

        $attempt->update(['current_question_index' => $row->sort_order]);
        $attempt->unsetRelation('guidedQuestions');
    }

    private function activeCaseRows(SetAttempt $attempt): \Illuminate\Support\Collection
    {
        $attempt->unsetRelation('guidedQuestions');
        $attempt->load([
            'guidedQuestions.question.blankAnswer',
            'guidedQuestions.question.mmwpPart.mmwpCase',
        ]);
        $rows = $attempt->guidedQuestions->sortBy('sort_order')->values();
        $current = $rows->firstWhere('sort_order', $attempt->current_question_index);

        if (! $current) {
            return collect();
        }

        $key = $this->caseKey($current);

        return $rows->filter(fn (GuidedAttemptQuestion $row) => $this->caseKey($row) === $key)->values();
    }

    private function caseKey(GuidedAttemptQuestion $row): string
    {
        $caseId = $row->question?->mmwpPart?->mmwp_case_id;

        return $caseId ? 'case-'.$caseId : 'question-'.$row->question_id;
    }

    /**
     * One word problem with all of its sub-questions, as on an exam paper.
     *
     * @return array<string, mixed>
     */
    private function caseView(\Illuminate\Support\Collection $rows, GuidedAttemptQuestion $current): array
    {
        \Illuminate\Database\Eloquent\Collection::make($rows->all())
            ->loadMissing(['question.blankAnswer', 'question.mmwpPart.mmwpCase']);

        $groups = $rows->groupBy(fn (GuidedAttemptQuestion $row) => $this->caseKey($row));
        $key = $this->caseKey($current);
        $parts = $groups->get($key);
        $case = $current->question?->mmwpPart?->mmwpCase;

        return [
            'key' => $key,
            'number' => $groups->keys()->search($key) + 1,
            'total' => $groups->count(),
            'title' => $case?->title,
            'stem' => $case?->stem ?? $current->question->question_text,
            'diagram_url' => $case?->diagram_url ?: $parts->first()->question->diagram_url,
            'parts' => $parts->map(function (GuidedAttemptQuestion $row) {
                $question = $row->question;
                $part = $question->mmwpPart;
                $format = $question->blankAnswer?->answer_format;

                return [
                    'question_id' => $question->id,
                    'label' => $part?->part_label,
                    'text' => $part?->question_text ?? $question->question_text,
                    'answer_format' => $format,
                    'answer_format_label' => $this->answerValidation->formatLabel($format),
                    'state' => match (true) {
                        (bool) $row->gave_up => 'skipped',
                        $row->isFinished() => 'correct',
                        default => 'open',
                    },
                    'answer' => $row->isFinished() ? $row->final_answer_text : null,
                    'tried_wrong' => ! $row->isFinished() && $row->wrong_before_explanation > 0,
                    'can_show_hint' => ! $row->isFinished() && ! $row->used_early_hint,
                    'method_hint' => $row->used_early_hint ? QuestionMethodHint::forStudent($question) : null,
                    'hint_shown' => (bool) $row->used_early_hint,
                ];
            })->values()->all(),
        ];
    }

    private function advanceOrFinalize(SetAttempt $attempt): void
    {
        if ($this->mustAnswerCorrectlyToAdvance($attempt)) {
            // Sub-questions can be finished in any order, so go to the first one still open.
            $attempt->unsetRelation('guidedQuestions');
            $next = $attempt->guidedQuestions()->orderBy('sort_order')->get()
                ->first(fn (GuidedAttemptQuestion $row) => ! $row->isFinished());

            if (! $next) {
                $this->finalize($attempt);

                return;
            }

            if ($next->phase === GuidedAttemptQuestion::PHASE_PENDING) {
                $next->update(['phase' => GuidedAttemptQuestion::PHASE_ANSWERING]);
            }
            $attempt->update(['current_question_index' => $next->sort_order]);

            return;
        }

        $attempt->loadMissing('guidedQuestions');
        $nextIndex = $attempt->current_question_index + 1;
        $next = $attempt->guidedQuestions->firstWhere('sort_order', $nextIndex);

        if ($next) {
            $next->update(['phase' => GuidedAttemptQuestion::PHASE_ANSWERING]);
            $attempt->update(['current_question_index' => $nextIndex]);

            return;
        }

        $this->finalize($attempt);
    }

    private function finalize(SetAttempt $attempt): void
    {
        $attempt->loadMissing(['guidedQuestions', 'assignment']);

        $rows = $attempt->guidedQuestions;
        $scorable = $rows->filter(fn (GuidedAttemptQuestion $row) => ! $row->reported_issue
            && $row->phase !== GuidedAttemptQuestion::PHASE_REPORTED_ISSUE);
        $firstTryCorrect = $scorable->where('first_try_correct', true)->count();
        $correctedAfterHelp = $scorable->where('corrected_after_help', true)->count();
        $givenUp = $scorable->where('gave_up', true)->count();
        $maxScore = $scorable->count();

        foreach ($rows as $row) {
            if ($row->reported_issue || $row->phase === GuidedAttemptQuestion::PHASE_REPORTED_ISSUE) {
                continue;
            }

            SetAttemptAnswer::updateOrCreate(
                [
                    'set_attempt_id' => $attempt->id,
                    'question_id' => $row->question_id,
                ],
                [
                    'question_option_id' => $row->final_option_id,
                    'answer_text' => $row->final_answer_text,
                    'is_correct' => $row->final_is_correct,
                ],
            );
        }

        $completedAt = now();
        $assignment = $attempt->assignment;

        $attempt->update([
            'completed_at' => $completedAt,
            'score' => $firstTryCorrect,
            'max_score' => $maxScore,
            'first_try_correct_count' => $firstTryCorrect,
            'corrected_after_help_count' => $correctedAfterHelp,
            'given_up_count' => $givenUp,
            'time_seconds' => AttemptTiming::finalizeActiveTime($attempt),
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => AssignmentProgress::submissionTiming($assignment, $completedAt),
        ]);

        $assignment->update(['status' => SetAssignment::STATUS_COMPLETED]);

        $this->correctionQueue->syncFromBatchAttempt($attempt->fresh(['guidedQuestions', 'answers']));
        $this->poolScore->syncFromGuidedAttempt($attempt->fresh(['guidedQuestions', 'assignment.enrollment', 'assignment.practiceSet.questions']));
        app(RevisionAssignmentService::class)->ensureFirstRevisionIfReady($assignment->fresh());

        AssignmentMailer::sendCompleted($attempt->fresh([
            'guidedQuestions.question.topic.chapter',
            'answers.question.topic.chapter',
            'assignment.practiceSet.topic.chapter',
            'assignment.practiceSet.chapter',
            'assignment.practiceSet.questions.topic.chapter',
        ]));
    }

    private function queueForResolution(SetAttempt $attempt, GuidedAttemptQuestion $guided): void
    {
        $assignment = $attempt->assignment;

        $existing = QuestionResolutionItem::query()
            ->where('student_enrollment_id', $assignment->student_enrollment_id)
            ->where('question_id', $guided->question_id)
            ->where('status', QuestionResolutionItem::STATUS_PENDING)
            ->first();

        if ($existing) {
            $existing->update([
                'set_assignment_id' => $assignment->id,
                'set_attempt_id' => $attempt->id,
                'guided_attempt_question_id' => $guided->id,
                'gave_up_at' => now(),
            ]);

            return;
        }

        QuestionResolutionItem::create([
            'student_enrollment_id' => $assignment->student_enrollment_id,
            'question_id' => $guided->question_id,
            'set_assignment_id' => $assignment->id,
            'set_attempt_id' => $attempt->id,
            'guided_attempt_question_id' => $guided->id,
            'status' => QuestionResolutionItem::STATUS_PENDING,
            'gave_up_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatQuestion($question, int $number, GuidedAttemptQuestion $guided): array
    {
        $payload = [
            'id' => $question->id,
            'type' => $question->type,
            'number' => $number,
            'question_text' => $question->question_text,
            'diagram_url' => $question->diagram_url,
            'method_hint' => $guided->used_early_hint
                ? QuestionMethodHint::forStudent($question)
                : null,
        ];

        if ($question->isFillInBlank()) {
            $question->loadMissing('blankAnswer');
            $payload['answer_format'] = $question->blankAnswer?->answer_format;
            $payload['answer_format_label'] = $this->answerValidation->formatLabel($question->blankAnswer?->answer_format);
            $payload['options'] = [];

            return $payload;
        }

        $payload['options'] = $question->options->values()->map(function ($option, $index) {
            return [
                'id' => $option->id,
                'letter' => chr(65 + $index),
                'option_text' => $option->option_text,
            ];
        });

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(SetAttempt $attempt): array
    {
        $attempt->loadMissing('guidedQuestions');

        return [
            'first_try_correct' => $attempt->first_try_correct_count ?? 0,
            'max_score' => $attempt->max_score ?? $attempt->guidedQuestions->count(),
            'corrected_after_help' => $attempt->corrected_after_help_count ?? 0,
            'given_up' => $attempt->given_up_count ?? 0,
            'time_seconds' => $attempt->time_seconds,
        ];
    }

    private function assertNotIntegrityLocked(SetAttempt $attempt): void
    {
        $attempt->loadMissing('assignment.enrollment.gradeLevel', 'assignment.practiceSet');

        if (AttemptIntegrity::isLocked($attempt)) {
            throw new \InvalidArgumentException(
                'This attempt is locked after '.AttemptIntegrity::TAB_LEAVE_LOCK_LIMIT
                .' tab switches. Ask your teacher to unlock it from the Dashboard (Locked students).'
            );
        }
    }
}
