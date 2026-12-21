<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\Question;
use App\Models\QuestionBlankAnswer;
use App\Models\Subject;
use App\Models\SyllabusChapter;
use App\Models\SyllabusTopic;
use App\Models\SyllabusVersion;
use App\Models\ContentUploadTask;
use App\Models\TextbookChapter;
use App\Models\User;
use App\Models\Worksheet;
use App\Services\AdminGradeContext;
use App\Services\PracticeSetCodeService;
use App\Services\PracticeSetSplitService;
use App\Services\QuestionMethodHintService;
use App\Services\SetAssignmentService;
use App\Services\SetCodeLookupService;
use App\Services\StudentMentorService;
use App\Support\PracticeSetScope;
use App\Support\PracticeSetTier;
use App\Support\QuestionBankPurpose;
use App\Support\WorksheetDeliveryMode;
use App\Support\WorksheetPurpose;
use App\Support\WrittenSheetStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class QuestionHubController extends Controller
{
    public function __construct(
        private AdminGradeContext $gradeContext,
        private QuestionMethodHintService $methodHintService,
        private SetCodeLookupService $setCodeLookup,
        private SetAssignmentService $assignmentService,
        private PracticeSetSplitService $splitService,
        private StudentMentorService $mentorService,
    ) {}

    public function setCodeReview(Request $request): Response
    {
        $code = trim((string) $request->query('code', ''));
        $result = $code !== '' ? $this->setCodeLookup->lookup($code) : null;
        $focusQuestionId = $request->integer('question_id') ?: null;

        if ($result && $focusQuestionId) {
            $questions = collect($result['questions'] ?? [])
                ->filter(fn (array $row) => (int) ($row['id'] ?? 0) === $focusQuestionId)
                ->values()
                ->all();
            $result['questions'] = $questions;
            $result['focus_question_id'] = $focusQuestionId;
            $result['focused'] = true;
        }

        return Inertia::render('Admin/Questions/SetCodeReview', [
            'code' => $code,
            'result' => $result,
            'focusQuestionId' => $focusQuestionId,
            'answerFormats' => QuestionBlankAnswer::formats(),
        ]);
    }

    public function classes(Request $request): Response
    {
        $activeYear = AcademicYear::active();
        $maths = Subject::query()->where('code', 'MATHS')->first();
        $grades = $this->gradeContext->classLevels();

        $boardSections = Board::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(function (Board $board) use ($activeYear, $maths, $grades) {
                $classes = $grades
                    ->map(fn (GradeLevel $grade) => $this->classCardForBoard($grade, $board, $activeYear, $maths))
                    ->filter(fn (array $card) => $card['has_syllabus'] || $card['topics_count'] > 0 || $card['questions_count'] > 0)
                    ->values();

                return [
                    'id' => $board->id,
                    'code' => $board->code,
                    'name' => $board->name,
                    'classes' => $classes,
                ];
            })
            ->filter(fn (array $section) => $section['classes']->isNotEmpty())
            ->values();

        return Inertia::render('Admin/Questions/Hub/Classes', [
            'boardSections' => $boardSections,
            'activeYear' => $activeYear?->only(['id', 'name']),
        ]);
    }

    public function chapters(Request $request, GradeLevel $gradeLevel): Response|RedirectResponse
    {
        if (! in_array($gradeLevel->sort_order, AdminGradeContext::CLASS_SORT_ORDERS, true)) {
            abort(404);
        }

        $this->gradeContext->persist($request, $gradeLevel->id);

        $boardId = $request->integer('board_id') ?: $this->gradeContext->resolveBoardId($request);
        if (! $boardId) {
            return redirect()
                ->route('admin.questions.index')
                ->with('warning', 'Choose a board and class from Question bank.');
        }

        $board = Board::query()->whereKey($boardId)->where('is_active', true)->first();
        if (! $board) {
            return redirect()
                ->route('admin.questions.index')
                ->with('warning', 'That board is not available. Please choose again.');
        }

        $this->gradeContext->persistBoard($request, $board->id);

        $activeYear = AcademicYear::active();
        $maths = Subject::query()->where('code', 'MATHS')->first();

        $syllabusVersion = null;
        $chapters = collect();

        if ($activeYear && $maths) {
            $syllabusVersion = SyllabusVersion::query()
                ->with('board:id,code,name')
                ->where('academic_year_id', $activeYear->id)
                ->where('grade_level_id', $gradeLevel->id)
                ->where('subject_id', $maths->id)
                ->where('board_id', $board->id)
                ->first();

            if ($syllabusVersion) {
                $chapters = SyllabusChapter::query()
                    ->where('syllabus_version_id', $syllabusVersion->id)
                    ->with(['topics' => fn ($q) => $q->withCount('questions')->orderBy('sort_order')])
                    ->orderBy('sort_order')
                    ->get()
                    ->map(fn (SyllabusChapter $chapter) => [
                        'id' => $chapter->id,
                        'chapter_number' => $chapter->chapter_number,
                        'name' => $chapter->name,
                        'topics_count' => $chapter->topics->count(),
                        'questions_count' => $chapter->topics->sum('questions_count'),
                    ]);
            }
        }

        return Inertia::render('Admin/Questions/Hub/Chapters', [
            'gradeLevel' => $gradeLevel->only(['id', 'name']),
            'board' => $board->only(['id', 'code', 'name']),
            'activeYear' => $activeYear?->only(['id', 'name']),
            'syllabusVersion' => $syllabusVersion ? [
                'id' => $syllabusVersion->id,
                'board_code' => $syllabusVersion->board?->code ?? $board->code,
                'board_name' => $syllabusVersion->board?->name ?? $board->name,
            ] : null,
            'chapters' => $chapters,
            'stats' => [
                'chapters_count' => $chapters->count(),
                'topics_count' => $chapters->sum('topics_count'),
                'questions_count' => $chapters->sum('questions_count'),
            ],
        ]);
    }

    public function topics(Request $request, int $chapter): Response|RedirectResponse
    {
        try {
            return $this->renderTopicsHub($request, $chapter);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('admin.questions.index')
                ->with('error', 'Could not open chapter hub: '.$e->getMessage());
        }
    }

    private function renderTopicsHub(Request $request, int $chapter): Response|RedirectResponse
    {
        $chapter = SyllabusChapter::query()->find($chapter);
        if (! $chapter) {
            return redirect()
                ->route('admin.questions.index')
                ->with('warning', 'That chapter is no longer available. Please pick it again from Question bank.');
        }

        $chapter->load([
            'syllabusVersion.board',
            'syllabusVersion.gradeLevel',
            'syllabusVersion.academicYear',
        ]);

        $gradeLevel = $chapter->syllabusVersion?->gradeLevel;
        $board = $chapter->syllabusVersion?->board;

        if ($gradeLevel) {
            $this->gradeContext->persist($request, $gradeLevel->id);
        }

        if ($board) {
            $this->gradeContext->persistBoard($request, $board->id);
        }

        $codeService = app(PracticeSetCodeService::class);
        $browseOnly = ! $request->user()?->isAdmin();
        $schema = $this->worksheetSchemaSupport();
        $supportsSetCodes = $this->chapterSupportsSetCodes($chapter);

        $unpackagedChapterTestIds = Question::query()
            ->whereHas('topic', fn ($q) => $q->where('syllabus_chapter_id', $chapter->id))
            ->whereDoesntHave('worksheets')
            ->when($schema['bank_purpose'], fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
                ->where('bank_purpose', QuestionBankPurpose::CHAPTER_TEST)
                ->orWhereNull('bank_purpose')))
            ->pluck('id');

        $unpackagedPracticeSetIds = Question::query()
            ->whereHas('topic', fn ($q) => $q->where('syllabus_chapter_id', $chapter->id))
            ->when($schema['bank_purpose'], fn (Builder $q) => $q->where('bank_purpose', QuestionBankPurpose::PRACTICE_SET))
            ->whereDoesntHave('worksheets')
            ->pluck('id');

        $hasChapterPracticeBank = $unpackagedPracticeSetIds->count() > 0;

        $chapterTests = ($schema['scope'] && $schema['syllabus_chapter_id'])
            ? Worksheet::query()
                ->where('scope', PracticeSetScope::CHAPTER)
                ->where('syllabus_chapter_id', $chapter->id)
                ->where(function (Builder $query) {
                    $query->whereNull('purpose')
                        ->orWhereNotIn('purpose', [
                            WorksheetPurpose::FORMULA,
                            WorksheetPurpose::PERFECTION,
                        ]);
                })
                ->when($browseOnly, fn ($q) => $q->where('status', Worksheet::STATUS_PUBLISHED))
                ->withCount('questions')
                ->when($schema['set_number'], fn (Builder $q) => $q->orderBy('set_number'))
                ->orderBy('id')
                ->get()
            : collect();

        $bookContent = $this->serializeBookContent($chapter);
        $textbookWorksheetIds = collect($bookContent)
            ->flatMap(fn (array $book) => collect($book['parts'] ?? [])->flatMap(fn (array $part) => array_filter([
                $part['mcq']['id'] ?? null,
                $part['fill_blank']['id'] ?? null,
                $part['written']['id'] ?? null,
            ])))
            ->map(fn ($id) => (int) $id)
            ->all();

        $chapterTests = $chapterTests
            ->reject(fn (Worksheet $set) => in_array((int) $set->id, $textbookWorksheetIds, true) || $set->isPerfection())
            ->map(fn (Worksheet $set) => [
                'type' => 'chapter_test',
                'id' => $set->id,
                'set_code' => $set->set_code,
                'tier' => $set->tier,
                'tier_label' => $set->tier_label,
                'questions_count' => $set->questions_count,
                'status' => $set->status,
            ]);

        $perfectionSets = ($schema['scope'] && $schema['syllabus_chapter_id'])
            ? Worksheet::query()
                ->where('scope', PracticeSetScope::CHAPTER)
                ->where('syllabus_chapter_id', $chapter->id)
                ->where(function (Builder $query) {
                    $query->where('purpose', WorksheetPurpose::PERFECTION)
                        ->orWhere('set_code', 'like', 'MMP%');
                })
                ->withCount('questions')
                ->when($browseOnly, fn ($q) => $q->where('status', Worksheet::STATUS_PUBLISHED))
                ->orderBy('set_number')
                ->orderBy('id')
                ->get()
                ->map(fn (Worksheet $set) => [
                    'id' => $set->id,
                    'set_code' => $set->set_code,
                    'set_number' => $set->set_number,
                    'questions_count' => $set->questions_count,
                    'status' => $set->status,
                ])
                ->values()
                ->all()
            : [];

        $topicsQuery = $chapter->topics()->withCount('questions');

        if ($schema['set_number']) {
            $topicsQuery->with(['practiceSets' => fn ($q) => $q
                ->when($schema['purpose'], fn (Builder $inner) => $inner->where(function (Builder $query) {
                    $query->whereNull('purpose')
                        ->orWhere('purpose', WorksheetPurpose::STANDARD);
                }))
                ->when($schema['delivery_mode'], fn (Builder $inner) => $inner->where(function (Builder $query) {
                    $query->whereNull('delivery_mode')
                        ->orWhere('delivery_mode', WorksheetDeliveryMode::ONLINE);
                }))
                ->when($browseOnly, fn ($inner) => $inner->where('status', Worksheet::STATUS_PUBLISHED))
                ->withCount('questions')
                ->orderBy('set_number')]);
        }

        $topicModels = $topicsQuery->orderBy('sort_order')->get();

        $formulaSets = ($schema['purpose'] && $schema['scope'])
            ? Worksheet::query()
                ->where('purpose', WorksheetPurpose::FORMULA)
                ->where('scope', PracticeSetScope::TOPIC)
                ->whereHas('topic', fn (Builder $q) => $q->where('syllabus_chapter_id', $chapter->id))
                ->with('topic:id,name')
                ->withCount('questions')
                ->when($schema['set_number'], fn (Builder $q) => $q->orderBy('set_number'))
                ->orderBy('id')
                ->get()
                ->map(fn (Worksheet $set) => [
                    'id' => $set->id,
                    'set_code' => $set->set_code,
                    'set_number' => $set->set_number,
                    'topic_id' => $set->syllabus_topic_id,
                    'topic_name' => $set->topic?->name,
                    'questions_count' => $set->questions_count,
                    'status' => $set->status,
                ])
                ->values()
                ->all()
            : [];

        $formulasCount = $schema['bank_purpose']
            ? Question::query()
                ->whereHas('topic', fn (Builder $q) => $q->where('syllabus_chapter_id', $chapter->id))
                ->where('bank_purpose', QuestionBankPurpose::FORMULA)
                ->count()
            : 0;

        $setCards = collect();

        foreach ($topicModels as $topic) {
            $practiceSets = $schema['set_number'] ? $topic->practiceSets : collect();

            foreach ($practiceSets as $set) {
                $setCards->push([
                    'type' => 'set',
                    'id' => $set->id,
                    'topic_id' => $topic->id,
                    'topic_name' => $topic->name,
                    'set_code' => $set->set_code,
                    'tier' => $set->tier,
                    'tier_label' => $set->tier_label,
                    'questions_count' => $set->questions_count,
                    'status' => $set->status,
                ]);
            }

            if (! $hasChapterPracticeBank && $supportsSetCodes) {
                foreach ([false, true] as $fillInBlank) {
                    $unpackagedIds = Question::query()
                        ->where('syllabus_topic_id', $topic->id)
                        ->when($schema['bank_purpose'], fn (Builder $q) => $q->where('bank_purpose', QuestionBankPurpose::PRACTICE_SET))
                        ->where('type', $fillInBlank ? Question::TYPE_FILL_IN_BLANK : Question::TYPE_MCQ)
                        ->whereDoesntHave('worksheets')
                        ->pluck('id')
                        ->all();

                    if ($unpackagedIds === []) {
                        continue;
                    }

                    $setCards->push([
                        'type' => 'bank',
                        'topic_id' => $topic->id,
                        'topic_name' => $topic->name,
                        'set_code' => $this->safeSetCode(
                            fn () => $codeService->generate($topic, PracticeSetTier::STARTER, $fillInBlank),
                        ),
                        'tier' => PracticeSetTier::STARTER,
                        'tier_label' => PracticeSetTier::label(PracticeSetTier::STARTER),
                        'questions_count' => count($unpackagedIds),
                        'status' => 'bank',
                        'fill_in_blank' => $fillInBlank,
                    ]);
                }
            }
        }

        if ($hasChapterPracticeBank && $supportsSetCodes) {
            foreach ([false, true] as $fillInBlank) {
                $typedIds = Question::query()
                    ->whereIn('id', $unpackagedPracticeSetIds)
                    ->where('type', $fillInBlank ? Question::TYPE_FILL_IN_BLANK : Question::TYPE_MCQ)
                    ->pluck('id')
                    ->all();

                if ($typedIds === []) {
                    continue;
                }

                $topicsWithUnpackaged = Question::query()
                    ->whereIn('id', $typedIds)
                    ->distinct()
                    ->count('syllabus_topic_id');

                $setCards->prepend([
                    'type' => 'chapter_practice_bank',
                    'questions_count' => count($typedIds),
                    'topics_count' => $topicsWithUnpackaged,
                    'set_code' => $this->safeSetCode(
                        fn () => $codeService->generateChapterPractice(
                            $chapter,
                            PracticeSetTier::STARTER,
                            $fillInBlank,
                        ),
                    ),
                    'tier' => PracticeSetTier::STARTER,
                    'tier_label' => PracticeSetTier::label(PracticeSetTier::STARTER),
                    'status' => 'bank',
                    'fill_in_blank' => $fillInBlank,
                    'package_options' => collect(PracticeSetTier::topicTiers())->map(fn (string $tier) => [
                        'value' => $tier,
                        'label' => PracticeSetTier::label($tier),
                        'tagline' => PracticeSetTier::tagline($tier),
                        'set_code' => $this->safeSetCode(
                            fn () => $codeService->generateChapterPractice($chapter, $tier, $fillInBlank),
                        ),
                    ])->values()->all(),
                ]);
            }
        }

        if ($unpackagedChapterTestIds->count() > 0 && $supportsSetCodes) {
            $topicsWithUnpackaged = Question::query()
                ->whereIn('id', $unpackagedChapterTestIds)
                ->distinct()
                ->count('syllabus_topic_id');

            $setCards->prepend([
                'type' => 'chapter_bank',
                'questions_count' => $unpackagedChapterTestIds->count(),
                'topics_count' => $topicsWithUnpackaged,
                'set_code' => $this->safeSetCode(
                    fn () => $codeService->generateChapterTest($chapter),
                ),
                'tier' => PracticeSetTier::CHAPTER_TEST,
                'tier_label' => PracticeSetTier::label(PracticeSetTier::CHAPTER_TEST),
                'status' => 'bank',
            ]);
        }

        $writtenSheets = $schema['delivery_mode']
            ? Worksheet::query()
                ->where('delivery_mode', WorksheetDeliveryMode::WRITTEN)
                ->where(function (Builder $query) use ($chapter) {
                    $query->where('syllabus_chapter_id', $chapter->id)
                        ->orWhereHas('topic', fn (Builder $inner) => $inner->where('syllabus_chapter_id', $chapter->id));
                })
                ->with('topic:id,name')
                ->withCount('questions')
                ->orderByDesc('id')
                ->get()
                ->reject(fn (Worksheet $sheet) => in_array((int) $sheet->id, $textbookWorksheetIds, true))
                ->map(fn (Worksheet $sheet) => [
                    'id' => $sheet->id,
                    'set_code' => $sheet->set_code,
                    'kind_label' => $sheet->isChapterTest() ? 'Test' : 'Practice',
                    'topic_name' => $sheet->topic?->name,
                    'questions_count' => $sheet->questions_count,
                    'written_status' => $sheet->written_status,
                    'written_status_label' => WrittenSheetStatus::label($sheet->written_status ?? WrittenSheetStatus::DRAFT),
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('Admin/Questions/Hub/Topics', [
            'chapter' => [
                'id' => $chapter->id,
                'chapter_number' => $chapter->chapter_number,
                'name' => $chapter->name,
            ],
            'gradeLevel' => $gradeLevel?->only(['id', 'name']),
            'board' => $board?->only(['id', 'code', 'name']),
            'boardCode' => $board?->code,
            'activeYear' => $chapter->syllabusVersion?->academicYear?->only(['id', 'name']),
            'setCards' => $setCards->values()->all(),
            'chapterTests' => $chapterTests->values()->all(),
            'perfectionSets' => $perfectionSets,
            'bookContent' => $bookContent,
            'contentUploaders' => User::query()
                ->whereHas('groups', fn ($q) => $q->where('code', User::ROLE_CONTENT_UPLOADER))
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
            'writtenSheets' => $writtenSheets,
            'formulaSets' => $formulaSets,
            'mmwpCases' => \App\Models\MmwpCase::query()
                ->where('syllabus_chapter_id', $chapter->id)
                ->where('status', \App\Models\MmwpCase::STATUS_PUBLISHED)
                ->withCount('parts')
                ->orderBy('sort_order')
                ->get()
                ->map(fn ($case) => [
                    'id' => $case->id,
                    'title' => $case->title,
                    'difficulty' => $case->difficulty,
                    'parts_count' => $case->parts_count,
                    'play_url' => route('admin.mmwp.play', $case),
                ])
                ->values()
                ->all(),
            'stats' => [
                'topics_count' => $topicModels->count(),
                'questions_count' => $topicModels->sum('questions_count'),
                'sets_count' => $setCards->where('type', 'set')->count(),
                'chapter_tests_count' => $chapterTests->count(),
                'written_sheets_count' => count($writtenSheets),
                'formulas_count' => $formulasCount,
                'formula_sets_count' => count($formulaSets),
            ],
            'masterProfiles' => \App\Support\PracticeSetMasterProfile::options(),
            'samplePacks' => \App\Support\SampleQuestionPack::options(),
        ]);
    }

    public function setQuestions(Request $request, Worksheet $worksheet): Response|RedirectResponse
    {
        if (! $request->user()?->isAdmin() && $worksheet->status !== Worksheet::STATUS_PUBLISHED) {
            abort(403, 'This practice set is not available for preview.');
        }

        $isAdmin = (bool) $request->user()?->isAdmin();
        $isMentor = (bool) $request->user()?->isMentor();
        $canAssign = $isAdmin || $isMentor;

        $worksheet->load([
            'topic.chapter.syllabusVersion.board',
            'topic.chapter.syllabusVersion.gradeLevel',
            'chapter.syllabusVersion.board',
            'chapter.syllabusVersion.gradeLevel',
        ]);
        $worksheet->loadCount('questions');

        if ($isAdmin) {
            $worksheet->load([
                'questions.options',
                'questions.blankAnswer',
            ]);
        }

        $topic = $worksheet->topic;
        $chapter = $worksheet->chapter ?? $topic?->chapter;
        $gradeLevel = $chapter?->syllabusVersion?->gradeLevel;

        if ($gradeLevel) {
            $this->gradeContext->persist($request, $gradeLevel->id);
        }

        $board = $topic?->chapter?->syllabusVersion?->board ?? $chapter?->syllabusVersion?->board;
        if ($board) {
            $this->gradeContext->persistBoard($request, $board->id);
        }

        $activeYear = AcademicYear::active();
        $assignmentPanel = null;

        if ($canAssign && $worksheet->status === Worksheet::STATUS_PUBLISHED) {
            $mentorStudentIds = null;
            if (! $isAdmin && $isMentor) {
                $mentorStudentIds = $this->mentorService->studentIdsForUser($request->user());
            }

            $assignmentPanel = [
                'activeYear' => $activeYear?->only(['id', 'name']),
                'gradeLevels' => GradeLevel::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(['id', 'name']),
                'students' => $this->assignmentService
                    ->activeStudentsForAssignment($activeYear?->id, null, null, $mentorStudentIds)
                    ->all(),
                'existingAssignments' => $this->assignmentService
                    ->worksheetAssignmentOverview($worksheet->id, $activeYear?->id, $mentorStudentIds)
                    ->all(),
            ];
        }

        $questions = [];
        $isFillInBlankSet = false;
        $hintStats = null;
        $topicHintStats = null;

        if ($isAdmin) {
            $isFillInBlankSet = $worksheet->questions->isNotEmpty()
                && $worksheet->questions->every(fn (Question $q) => $q->isFillInBlank());

            $questions = $worksheet->questions->map(function ($q) {
                $correctOption = $q->options->firstWhere('is_correct', true);

                return [
                    'id' => $q->id,
                    'question_text' => $q->question_text,
                    'diagram_url' => $q->diagram_url,
                    'difficulty' => $q->difficulty,
                    'source' => $q->source,
                    'method_hint' => $q->method_hint,
                    'type' => $q->type,
                    'type_label' => $q->isFillInBlank() ? 'Fill in blank' : 'MCQ',
                    'options_count' => $q->options->count(),
                    'answer_format' => $q->blankAnswer?->answer_format,
                    'correct_answer' => $q->blankAnswer?->correct_answer ?? $correctOption?->option_text,
                    'decimal_places' => $q->blankAnswer?->decimal_places,
                ];
            })->values()->all();

            $hintStats = $topic
                ? $this->methodHintService->statsForQuestions($worksheet->questions)
                : null;
            $topicHintStats = $topic
                ? $this->methodHintService->statsForTopic($topic)
                : null;
        }

        $focusQuestionId = $request->integer('question_id') ?: null;
        if ($focusQuestionId && $isAdmin) {
            $focused = $worksheet->questions->firstWhere('id', $focusQuestionId);
            if ($focused?->isMcq()) {
                return redirect()->route('admin.questions.edit', $focused);
            }
            if ($focused?->isFillInBlank() && filled($worksheet->set_code)) {
                return redirect()->route('admin.questions.set-code', [
                    'code' => $worksheet->set_code,
                    'question_id' => $focused->id,
                ]);
            }

            $questions = collect($questions)
                ->filter(fn (array $row) => (int) ($row['id'] ?? 0) === $focusQuestionId)
                ->values()
                ->all();
        }

        return Inertia::render('Admin/Questions/SetQuestions', [
            'practiceSet' => [
                'id' => $worksheet->id,
                'set_code' => $worksheet->set_code,
                'set_number' => $worksheet->set_number,
                'tier' => $worksheet->tier ?? PracticeSetTier::STARTER,
                'tier_label' => $worksheet->tier_label,
                'tier_tagline' => $worksheet->tier_tagline,
                'display_title' => $worksheet->display_title,
                'status' => $worksheet->status,
                'questions_count' => $worksheet->questions_count,
                'is_written' => $worksheet->isWritten(),
                'can_print_written' => $worksheet->isWritten()
                    && ($worksheet->questions_count > 0 || filled($worksheet->written_pdf_path)),
            ],
            'canSplitSet' => $isAdmin && $this->splitService->canSplit($worksheet),
            'splitBatchSize' => PracticeSetSplitService::DEFAULT_BATCH_SIZE,
            'splitPreview' => $isAdmin
                ? $this->splitService->buildPlan(
                    (int) $worksheet->questions_count,
                    (string) $worksheet->set_code,
                )
                : [],
            'splitRelatedSets' => $isAdmin
                ? $this->splitService->relatedSetsForSplitUi($worksheet)
                : [],
            'topic' => $topic ? [
                'id' => $topic->id,
                'name' => $topic->name,
                'chapter_id' => $topic->syllabus_chapter_id,
                'chapter_number' => $topic->chapter->chapter_number,
                'chapter_name' => $topic->chapter->name,
                'grade_level_id' => $gradeLevel?->id,
                'grade_name' => $gradeLevel?->name,
                'board_id' => $board?->id,
                'board_code' => $board?->code,
            ] : ($chapter ? [
                'id' => null,
                'name' => 'Chapter test (mixed topics)',
                'chapter_id' => $chapter->id,
                'chapter_number' => $chapter->chapter_number,
                'chapter_name' => $chapter->name,
                'grade_level_id' => $gradeLevel?->id,
                'grade_name' => $gradeLevel?->name,
                'board_id' => $board?->id,
                'board_code' => $board?->code,
            ] : null),
            'board' => $board?->only(['id', 'code', 'name']),
            'isChapterTest' => $worksheet->isChapterTest(),
            'isFillInBlankSet' => $isFillInBlankSet,
            'canViewQuestions' => $isAdmin,
            'questions' => $questions,
            'focusQuestionId' => $focusQuestionId,
            'hintStats' => $hintStats,
            'topicHintStats' => $topicHintStats,
            'assignmentPanel' => $assignmentPanel,
            'tierOptions' => PracticeSetTier::options(),
        ]);
    }

    private function chapterSupportsSetCodes(SyllabusChapter $chapter): bool
    {
        $chapter->loadMissing('syllabusVersion.gradeLevel');

        return (bool) $chapter->syllabusVersion?->gradeLevel;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeBookContent(SyllabusChapter $chapter): array
    {
        $books = TextbookChapter::query()
            ->with(['textbook:id,name,code'])
            ->where('syllabus_chapter_id', $chapter->id)
            ->orderBy('id')
            ->get();

        if ($books->isEmpty()) {
            return [];
        }

        $worksheetIds = $books->flatMap(fn (TextbookChapter $row) => $row->allWorksheetIds())->unique()->filter()->all();

        $worksheets = $worksheetIds === []
            ? collect()
            : Worksheet::query()
                ->whereIn('id', $worksheetIds)
                ->withCount('questions')
                ->get()
                ->keyBy('id');

        $conversions = ContentUploadTask::query()
            ->whereIn('textbook_chapter_id', $books->pluck('id'))
            ->where('work_type', ContentUploadTask::WORK_TYPE_FILL_BLANK_CONVERSION)
            ->where('status', '!=', ContentUploadTask::STATUS_CANCELLED)
            ->with('assignee:id,name')
            ->get()
            ->keyBy('textbook_chapter_id');

        return $books->map(function (TextbookChapter $row) use ($worksheets, $conversions) {
            $items = $row->extraction_items ?? [];
            $fillReady = collect($items)
                ->filter(fn (array $item) => filled($item['fill_blank_question_text'] ?? null)
                    && filled($item['fill_blank_correct_answer'] ?? null))
                ->count();

            $parts = [];

            foreach ($row->contentParts() as $part) {
                $parts[] = [
                    'part' => $part['part'],
                    'mcq' => $this->hubWorksheetCard($worksheets->get($part['mcq_worksheet_id'])),
                    'fill_blank' => $this->hubWorksheetCard($worksheets->get($part['fill_blank_worksheet_id'])),
                    'written' => $this->hubWorksheetCard($worksheets->get($part['written_worksheet_id'])),
                ];
            }

            $conversion = $conversions->get($row->id);
            $canConvert = $items !== [] || $row->mcqWorksheetIds() !== [];

            return [
                'textbook_chapter_id' => $row->id,
                'book_name' => $row->textbook?->name,
                'book_code' => $row->textbook?->code,
                'mcq_count' => count($items) ?: collect($parts)->sum(fn (array $part) => (int) ($part['mcq']['questions_count'] ?? 0)),
                'fill_blank_ready_count' => $fillReady,
                'can_convert' => $canConvert,
                'can_assign_conversion' => $canConvert && ! $conversion,
                'convert_url' => route('admin.textbooks.show', $row).'#convert',
                'conversion' => $conversion ? [
                    'task_id' => $conversion->id,
                    'status' => $conversion->status,
                    'status_label' => $conversion->statusLabel(),
                    'assignee_name' => $conversion->assignee?->name,
                    'task_url' => route('admin.content-tasks.show', $conversion),
                ] : null,
                'parts' => $parts,
            ];
        })->values()->all();
    }

    /**
     * @return array{id: int, set_code: string, questions_count: int, status: string}|null
     */
    private function hubWorksheetCard(?Worksheet $worksheet): ?array
    {
        if (! $worksheet) {
            return null;
        }

        return [
            'id' => $worksheet->id,
            'set_code' => $worksheet->set_code,
            'questions_count' => (int) $worksheet->questions_count,
            'status' => $worksheet->status,
        ];
    }

    /**
     * @return array{
     *     set_number: bool,
     *     scope: bool,
     *     syllabus_chapter_id: bool,
     *     delivery_mode: bool,
     *     purpose: bool,
     *     written_status: bool,
     *     bank_purpose: bool
     * }
     */
    private function worksheetSchemaSupport(): array
    {
        static $support = null;

        if ($support !== null) {
            return $support;
        }

        return $support = [
            'set_number' => Schema::hasColumn('worksheets', 'set_number'),
            'scope' => Schema::hasColumn('worksheets', 'scope'),
            'syllabus_chapter_id' => Schema::hasColumn('worksheets', 'syllabus_chapter_id'),
            'delivery_mode' => Schema::hasColumn('worksheets', 'delivery_mode'),
            'purpose' => Schema::hasColumn('worksheets', 'purpose'),
            'written_status' => Schema::hasColumn('worksheets', 'written_status'),
            'bank_purpose' => Schema::hasColumn('questions', 'bank_purpose'),
        ];
    }

    private function safeSetCode(callable $generator, string $fallback = 'BANK'): string
    {
        try {
            return $generator();
        } catch (\InvalidArgumentException) {
            return $fallback;
        }
    }

    private function classCardForBoard(
        GradeLevel $grade,
        Board $board,
        ?AcademicYear $activeYear,
        ?Subject $maths,
    ): array {
        $syllabus = null;
        $chaptersCount = 0;

        if ($activeYear && $maths) {
            $syllabus = SyllabusVersion::query()
                ->where('academic_year_id', $activeYear->id)
                ->where('grade_level_id', $grade->id)
                ->where('subject_id', $maths->id)
                ->where('board_id', $board->id)
                ->withCount('chapters')
                ->first();
            $chaptersCount = $syllabus?->chapters_count ?? 0;
        }

        $topicQuery = SyllabusTopic::query()->whereHas(
            'chapter.syllabusVersion',
            fn (Builder $query) => $query
                ->where('grade_level_id', $grade->id)
                ->where('board_id', $board->id),
        );

        $questionQuery = Question::query()->whereHas(
            'topic.chapter.syllabusVersion',
            fn (Builder $query) => $query
                ->where('grade_level_id', $grade->id)
                ->where('board_id', $board->id),
        );

        return [
            'id' => $grade->id,
            'name' => $grade->name,
            'board_id' => $board->id,
            'chapters_count' => $chaptersCount,
            'topics_count' => (clone $topicQuery)->count(),
            'questions_count' => (clone $questionQuery)->count(),
            'has_syllabus' => (bool) $syllabus,
        ];
    }
}
