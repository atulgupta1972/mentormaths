<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentQuestionDeleteRequest;
use App\Models\ContentRateCard;
use App\Models\ContentUploadTask;
use App\Models\ContentVerificationRun;
use App\Models\Question;
use App\Models\QuestionResolutionItem;
use App\Models\SyllabusChapter;
use App\Models\Textbook;
use App\Models\TextbookChapter;
use App\Models\User;
use App\Services\AdminGradeContext;
use App\Services\ClassAssignmentService;
use App\Services\ContentAiVerificationService;
use App\Services\GeminiPasteVerificationService;
use App\Services\ContentAllocationMatrixService;
use App\Services\ContentChapterQuestionService;
use App\Services\ContentDuplicateGuardService;
use App\Services\ContentRateCardService;
use App\Services\ContentUploaderChapterLibraryService;
use App\Services\ContentUploadTaskService;
use App\Services\ContentVerificationService;
use App\Services\ContentWorkSessionService;
use App\Services\FillBlankConversionService;
use App\Services\ConceptPathJobService;
use App\Services\QuestionResolutionService;
use App\Services\TextbookMcqSetPlanService;
use App\Services\TextbookChapterBookService;
use App\Services\TextbookChapterMapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContentUploadTaskController extends Controller
{
    public function __construct(
        private ContentUploadTaskService $taskService,
        private ContentVerificationService $verificationService,
        private ContentAiVerificationService $aiVerificationService,
        private GeminiPasteVerificationService $geminiPasteService,
        private ContentWorkSessionService $sessionService,
        private AdminGradeContext $gradeContext,
        private ClassAssignmentService $classAssignment,
        private ContentRateCardService $rateCardService,
        private ContentAllocationMatrixService $matrixService,
        private TextbookMcqSetPlanService $setPlanService,
        private ContentChapterQuestionService $chapterQuestions,
        private ContentUploaderChapterLibraryService $chapterLibrary,
        private TextbookChapterBookService $bookService,
        private TextbookChapterMapService $chapterMapService,
        private FillBlankConversionService $fillBlankConversion,
        private ConceptPathJobService $conceptPathJobs,
    ) {}

    public function index(Request $request): Response
    {
        $this->conceptPathJobs->submitApprovedJobsStillOpen();

        $status = $request->string('status')->toString();
        $boardId = $request->filled('board_id') ? $request->integer('board_id') : null;
        $drillGradeId = $request->integer('drill_grade_id') ?: null;
        $drillUploaderId = $request->integer('drill_uploader_id') ?: null;
        $drillBucket = $request->string('drill_bucket')->toString();
        if (! in_array($drillBucket, ['under_review', 'submitted', 'published', 'gemini_pending', 'gemini_done'], true)) {
            $drillBucket = null;
        }
        $workKind = $request->string('work_kind')->toString();
        if (! in_array($workKind, ['content', 'concept'], true)) {
            $workKind = 'all';
        }

        $tasks = ContentUploadTask::query()
            ->with([
                'assignee:id,name,email',
                'textbookChapter:id,textbook_id,syllabus_chapter_id,chapter_number,title,status',
                'textbookChapter.textbook:id,grade_level_id,name,code',
                'textbookChapter.textbook.gradeLevel:id,name',
                'textbookChapter.syllabusChapter:id,name,chapter_number,chapter_head_id,syllabus_version_id',
                'textbookChapter.syllabusChapter.chapterHead:id,name',
                'textbookChapter.syllabusChapter.syllabusVersion:id,board_id,grade_level_id',
                'textbookChapter.syllabusChapter.syllabusVersion.board:id,code,name',
            ])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($workKind === 'concept', fn ($q) => $q->where('work_type', ContentUploadTask::WORK_TYPE_CONCEPT_PATH_BUILD))
            ->when($workKind === 'content', fn ($q) => $q->where(function ($query) {
                $query->whereNull('work_type')
                    ->orWhere('work_type', '!=', ContentUploadTask::WORK_TYPE_CONCEPT_PATH_BUILD);
            }))
            ->latest()
            ->paginate(20)
            ->withQueryString()
            ->through(fn (ContentUploadTask $task) => $this->serializeTask($task));

        return Inertia::render('Admin/ContentTasks/Index', [
            'tasks' => $tasks,
            'filters' => [
                'status' => $status,
                'board_id' => $boardId,
                'drill_grade_id' => $drillGradeId,
                'drill_uploader_id' => $drillUploaderId,
                'drill_bucket' => $drillBucket,
                'work_kind' => $workKind,
            ],
            'statuses' => $this->statusOptions(),
            'matrix' => $this->matrixService->build($boardId, $drillGradeId, $drillUploaderId, $request->user(), $workKind),
            'uploaders' => $this->contentUploaders(),
            'pendingPublishCount' => ContentUploadTask::query()
                ->where('status', ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH)
                ->when($workKind === 'concept', fn ($q) => $q->where('work_type', ContentUploadTask::WORK_TYPE_CONCEPT_PATH_BUILD))
                ->when($workKind === 'content', fn ($q) => $q->where(function ($query) {
                    $query->whereNull('work_type')
                        ->orWhere('work_type', '!=', ContentUploadTask::WORK_TYPE_CONCEPT_PATH_BUILD);
                }))
                ->count(),
        ]);
    }

    public function create(Request $request): Response
    {
        $gradeLevel = $this->gradeContext->resolve($request);
        $uploaders = User::query()
            ->whereHas('groups', fn ($q) => $q->where('code', User::ROLE_CONTENT_UPLOADER))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $textbooks = [];
        $syllabusChapters = [];
        $boards = [];
        $selectedBoard = null;
        $selectedBoardId = null;

        if ($gradeLevel) {
            $this->bookService->mergeAllDuplicateBookChapters();

            $boards = $this->classAssignment->boardsForGrade($gradeLevel);
            $selectedBoardId = $this->gradeContext->resolveBoardId($request);

            if (! $selectedBoardId) {
                $selectedBoardId = $this->classAssignment->defaultBoardIdForGrade($gradeLevel);
                if ($selectedBoardId) {
                    $this->gradeContext->persistBoard($request, $selectedBoardId);
                }
            }

            $boardIds = collect($boards)->pluck('id')->map(fn ($id) => (int) $id);
            if ($selectedBoardId && $boardIds->isNotEmpty() && ! $boardIds->contains($selectedBoardId)) {
                $selectedBoardId = $this->classAssignment->defaultBoardIdForGrade($gradeLevel);
                $this->gradeContext->persistBoard($request, $selectedBoardId);
            }

            $selectedBoard = collect($boards)->firstWhere('id', $selectedBoardId);
            $syllabus = $this->classAssignment->syllabusForGrade($gradeLevel, $selectedBoardId);

            // All books for this class (any board). Board filter hid existing masters when
            // board_id was set differently from the selected board.
            $boardCodeById = collect($boards)
                ->mapWithKeys(fn (array $board) => [(int) $board['id'] => (string) ($board['code'] ?? $board['name'] ?? '')]);

            $textbooks = Textbook::query()
                ->where('grade_level_id', $gradeLevel->id)
                ->with('board:id,code,name')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'board_id', 'practice_line'])
                ->sortBy(function (Textbook $book) use ($selectedBoardId) {
                    $boardId = $book->board_id ? (int) $book->board_id : null;
                    if ($selectedBoardId && $boardId === (int) $selectedBoardId) {
                        return '0-'.$book->name;
                    }
                    if ($boardId === null) {
                        return '1-'.$book->name;
                    }

                    return '2-'.$book->name;
                })
                ->values()
                ->map(function (Textbook $book) use ($boardCodeById, $selectedBoardId) {
                    $boardCode = $book->board?->code
                        ?: ($book->board_id ? ($boardCodeById[(int) $book->board_id] ?? '') : '');
                    $suffix = $book->code;
                    if ($boardCode !== '') {
                        $suffix .= ' · '.$boardCode;
                    }
                    if ($selectedBoardId && $book->board_id && (int) $book->board_id !== (int) $selectedBoardId) {
                        $suffix .= ' · other board';
                    }

                    return [
                        'id' => $book->id,
                        'name' => $book->name,
                        'code' => $book->code,
                        'board_id' => $book->board_id,
                        'matches_selected_board' => ! $book->board_id
                            || ! $selectedBoardId
                            || (int) $book->board_id === (int) $selectedBoardId,
                        'label' => "{$book->name} ({$suffix})",
                    ];
                })
                ->all();

            if ($syllabus) {
                $syllabus->load([
                    'chapters' => fn ($q) => $q->orderBy('sort_order')->with([
                        'topics' => fn ($topics) => $topics->orderBy('sort_order'),
                    ]),
                ]);

                $tasksForGrade = ContentUploadTask::query()
                    ->whereHas('textbookChapter.textbook', fn ($q) => $q->where('grade_level_id', $gradeLevel->id))
                    ->where('status', '!=', ContentUploadTask::STATUS_CANCELLED)
                    ->with(['textbookChapter:id,textbook_id,syllabus_chapter_id,status,mcq_worksheet_id,mcq_worksheet_ids'])
                    ->get();

                $assignedBySyllabus = [];
                foreach ($tasksForGrade as $task) {
                    $syllabusId = (int) ($task->textbookChapter?->syllabus_chapter_id ?? 0);
                    $textbookId = (int) ($task->textbookChapter?->textbook_id ?? 0);
                    if ($syllabusId > 0 && $textbookId > 0) {
                        $assignedBySyllabus[$syllabusId][$textbookId] = true;
                    }
                }

                $textbookChapters = TextbookChapter::query()
                    ->whereHas('textbook', fn ($q) => $q->where('grade_level_id', $gradeLevel->id))
                    ->get(['id', 'textbook_id', 'syllabus_chapter_id', 'status', 'mcq_worksheet_id', 'mcq_worksheet_ids', 'extraction_items']);

                $uploadedBySyllabus = [];
                foreach ($textbookChapters as $textbookChapter) {
                    $syllabusId = (int) ($textbookChapter->syllabus_chapter_id ?? 0);
                    $textbookId = (int) $textbookChapter->textbook_id;
                    if ($syllabusId <= 0 || $textbookId <= 0) {
                        continue;
                    }

                    $isUploaded = $textbookChapter->status === TextbookChapter::STATUS_PUBLISHED
                        || $textbookChapter->mcqWorksheetIds() !== []
                        || (is_array($textbookChapter->extraction_items) && $textbookChapter->extraction_items !== []);

                    if (! $isUploaded) {
                        $hasUploadedTask = $tasksForGrade->contains(function (ContentUploadTask $task) use ($textbookChapter) {
                            return (int) $task->textbook_chapter_id === (int) $textbookChapter->id
                                && in_array($task->status, [
                                    ContentUploadTask::STATUS_UPLOADED,
                                    ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
                                    ContentUploadTask::STATUS_VERIFIED,
                                    ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
                                    ContentUploadTask::STATUS_PUBLISHED,
                                ], true);
                        });
                        $isUploaded = $hasUploadedTask;
                    }

                    if (! $isUploaded) {
                        continue;
                    }

                    $uploadedBySyllabus[$syllabusId][$textbookId] = true;
                }

                $syllabusChapters = $syllabus->chapters
                    ->map(function (SyllabusChapter $chapter) use ($gradeLevel, $uploadedBySyllabus, $assignedBySyllabus) {
                        $syllabusId = (int) $chapter->id;
                        $rate = $this->rateCardService->resolveRateForSyllabusChapter(
                            $gradeLevel->id,
                            $chapter,
                        );

                        return [
                            'id' => $chapter->id,
                            'chapter_number' => $chapter->chapter_number,
                            'name' => $chapter->name,
                            'label' => self::chapterLabel($chapter),
                            'topics' => $chapter->topics
                                ->map(fn ($topic) => [
                                    'id' => $topic->id,
                                    'name' => $topic->name,
                                ])
                                ->values()
                                ->all(),
                            'topics_label' => $chapter->topics
                                ->pluck('name')
                                ->filter()
                                ->implode(' · '),
                            'heading_key' => SyllabusChapter::headingKey($chapter->chapter_number, (string) $chapter->name),
                            'sort_key' => SyllabusChapter::orderKey($chapter->chapter_number),
                            'default_amount_inr' => $rate['amount_inr'],
                            'default_rate_basis' => $rate['rate_basis'],
                            'assigned_for_textbooks' => array_keys($assignedBySyllabus[$syllabusId] ?? []),
                            'uploaded_for_textbooks' => array_keys($uploadedBySyllabus[$syllabusId] ?? []),
                        ];
                    })
                    ->groupBy('heading_key')
                    ->map(function ($group) {
                        $rows = collect($group);
                        $preferred = $rows
                            ->sortByDesc(fn (array $row) => count($row['uploaded_for_textbooks']) * 10 + count($row['assigned_for_textbooks']))
                            ->first();

                        $preferred['assigned_for_textbooks'] = $rows
                            ->flatMap(fn (array $row) => $row['assigned_for_textbooks'])
                            ->unique()
                            ->values()
                            ->all();
                        $preferred['uploaded_for_textbooks'] = $rows
                            ->flatMap(fn (array $row) => $row['uploaded_for_textbooks'])
                            ->unique()
                            ->values()
                            ->all();
                        $preferred['label'] = trim((string) ($preferred['chapter_number'] ?? '')) !== ''
                            ? $preferred['chapter_number'].' — '.$preferred['name']
                            : $preferred['name'];
                        $preferred['topics'] = $rows
                            ->flatMap(fn (array $row) => $row['topics'] ?? [])
                            ->unique('id')
                            ->values()
                            ->all();
                        $preferred['topics_label'] = collect($preferred['topics'])
                            ->pluck('name')
                            ->filter()
                            ->implode(' · ');

                        unset($preferred['heading_key'], $preferred['sort_key']);

                        return $preferred;
                    })
                    ->sortBy(fn (array $row) => SyllabusChapter::orderKey($row['chapter_number'] ?? ''))
                    ->values()
                    ->all();
            }
        }

        $classDefault = $gradeLevel
            ? $this->rateCardService->resolveClassDefaultRate($gradeLevel->id)
            : ['amount_inr' => 0, 'rate_basis' => ContentRateCard::BASIS_PER_QUESTION];

        $bookChapterMapsByTextbook = [];
        if ($gradeLevel && $textbooks !== []) {
            foreach ($textbooks as $bookRow) {
                $book = Textbook::query()->find($bookRow['id']);
                if ($book) {
                    $bookChapterMapsByTextbook[(int) $book->id] = $this->chapterMapService
                        ->mapsForTextbookAdmin($book, $gradeLevel->id);
                }
            }
        }

        return Inertia::render('Admin/ContentTasks/Create', [
            'uploaders' => $uploaders,
            'gradeLevel' => $gradeLevel?->only(['id', 'name']),
            'boards' => $boards,
            'selectedBoard' => $selectedBoard ? [
                'id' => $selectedBoard['id'],
                'code' => $selectedBoard['code'] ?? '',
                'name' => $selectedBoard['name'] ?? '',
            ] : null,
            'selectedBoardId' => $selectedBoardId,
            'textbooks' => $textbooks,
            'syllabusChapters' => $syllabusChapters,
            'bookChapterMapsByTextbook' => $bookChapterMapsByTextbook,
            'classDefaultRateInr' => $classDefault['amount_inr'],
            'classDefaultRateBasis' => $classDefault['rate_basis'],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $gradeLevel = $this->gradeContext->resolve($request);
        abort_unless($gradeLevel, 422, 'Select a class from the top bar first.');

        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'exists:users,id'],
            'board_id' => ['nullable', 'integer', 'exists:boards,id'],
            'textbook_id' => ['nullable', 'integer', Rule::exists('textbooks', 'id')],
            'book_name' => ['required_without:textbook_id', 'nullable', 'string', 'max:255'],
            'book_code' => ['required_without:textbook_id', 'nullable', 'string', 'max:32', 'alpha_dash'],
            'chapter_maps' => ['nullable', 'array', 'min:1'],
            'chapter_maps.*.book_chapter_number' => ['required_with:chapter_maps', 'string', 'max:32'],
            'chapter_maps.*.book_chapter_title' => ['required_with:chapter_maps', 'string', 'max:255'],
            'chapter_maps.*.syllabus_chapter_id' => ['required_with:chapter_maps', 'integer', 'exists:syllabus_chapters,id'],
            'chapter_maps.*.assign' => ['nullable', 'boolean'],
            'syllabus_chapter_ids' => ['required_without:chapter_maps', 'array', 'min:1'],
            'syllabus_chapter_ids.*' => ['integer', 'exists:syllabus_chapters,id'],
            'rate_basis' => ['required', Rule::in([
                ContentRateCard::BASIS_PER_SET,
                ContentRateCard::BASIS_PER_QUESTION,
            ])],
            'offered_amount_inr' => ['nullable', 'integer', 'min:1', 'max:500000'],
            'duplicate_override_reason' => ['nullable', 'string', 'max:2000'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $boardId = isset($validated['board_id'])
            ? (int) $validated['board_id']
            : $this->gradeContext->resolveBoardId($request);

        $usesChapterMaps = ! empty($validated['chapter_maps']);
        $chapterMaps = collect($validated['chapter_maps'] ?? []);
        $assignMaps = $usesChapterMaps
            ? $chapterMaps->filter(fn (array $row) => (bool) ($row['assign'] ?? false))
            : collect();

        if ($usesChapterMaps && $assignMaps->isEmpty()) {
            return back()
                ->withInput()
                ->withErrors(['chapter_maps' => 'Select at least one book chapter to assign to the uploader.']);
        }

        $syllabusIdsToAssign = $usesChapterMaps
            ? $assignMaps->pluck('syllabus_chapter_id')->map(fn ($id) => (int) $id)->all()
            : array_map('intval', $validated['syllabus_chapter_ids']);

        if (! $boardId && $syllabusIdsToAssign !== []) {
            $firstChapterId = (int) ($syllabusIdsToAssign[0] ?? 0);
            if ($firstChapterId > 0) {
                $boardId = SyllabusChapter::query()
                    ->with('syllabusVersion:id,board_id')
                    ->find($firstChapterId)
                    ?->syllabusVersion
                    ?->board_id;
                $boardId = $boardId ? (int) $boardId : null;
            }
        }

        if ($boardId) {
            $this->gradeContext->persistBoard($request, $boardId);
        }

        if (! $boardId) {
            return back()
                ->withInput()
                ->withErrors(['board_id' => 'Select a board before assigning chapters.']);
        }

        $syllabus = $this->classAssignment->syllabusForGrade($gradeLevel, $boardId);
        $allowedChapterIds = $syllabus
            ? $syllabus->chapters()->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $unknownChapters = array_diff(
            $usesChapterMaps
                ? $chapterMaps->pluck('syllabus_chapter_id')->map(fn ($id) => (int) $id)->all()
                : $syllabusIdsToAssign,
            $allowedChapterIds,
        );

        if ($unknownChapters !== []) {
            return back()
                ->withInput()
                ->withErrors([
                    $usesChapterMaps ? 'chapter_maps' : 'syllabus_chapter_ids' => 'Map book chapters to syllabus chapters from the chosen board.',
                ]);
        }

        $rateBasis = $validated['rate_basis'];
        $minAmount = $rateBasis === ContentRateCard::BASIS_PER_QUESTION ? 1 : 100;

        if (isset($validated['offered_amount_inr']) && (int) $validated['offered_amount_inr'] < $minAmount) {
            return back()
                ->withInput()
                ->withErrors([
                    'offered_amount_inr' => $rateBasis === ContentRateCard::BASIS_PER_QUESTION
                        ? 'Per-question rate must be at least ₹1.'
                        : 'Per-chapter rate must be at least ₹100.',
                ]);
        }

        $uploader = User::query()->findOrFail($validated['assigned_to_user_id']);

        if (! $uploader->isContentUploader()) {
            return back()->with('error', 'Selected user is not a content uploader.');
        }

        $amountOverride = isset($validated['offered_amount_inr'])
            ? (int) $validated['offered_amount_inr']
            : null;

        if ($amountOverride === null || $amountOverride <= 0) {
            $missingRate = false;

            foreach ($syllabusIdsToAssign as $syllabusChapterId) {
                $syllabusChapter = SyllabusChapter::query()->find($syllabusChapterId);
                if (! $syllabusChapter) {
                    continue;
                }

                $rate = $this->rateCardService->resolveRateForSyllabusChapter($gradeLevel->id, $syllabusChapter);
                if ($rate['amount_inr'] <= 0) {
                    $missingRate = true;
                    break;
                }
            }

            if ($missingRate) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'offered_amount_inr' => 'No rate in the matrix for this class. Enter a rate override above, or set class rates in the rate matrix first.',
                    ]);
            }
        }

        if (! empty($validated['textbook_id'])) {
            $textbook = Textbook::query()->findOrFail($validated['textbook_id']);
            if ($textbook->grade_level_id !== $gradeLevel->id) {
                return back()->with('error', 'Selected textbook does not belong to the current class.');
            }
            // Book listed under another board: resolve/create the same name+code for this board.
            if ($textbook->board_id && (int) $textbook->board_id !== $boardId) {
                try {
                    $textbook = $this->bookService->resolveTextbookForBoard(
                        $gradeLevel->id,
                        $boardId,
                        (string) $textbook->name,
                        (string) $textbook->code,
                        $request->user()->id,
                    );
                } catch (\InvalidArgumentException $e) {
                    return back()->withInput()->with('error', $e->getMessage());
                }
            } elseif (! $textbook->board_id) {
                $textbook->update(['board_id' => $boardId]);
            }
        } else {
            try {
                $textbook = $this->bookService->resolveTextbookForBoard(
                    $gradeLevel->id,
                    $boardId,
                    (string) $validated['book_name'],
                    (string) $validated['book_code'],
                    $request->user()->id,
                );
            } catch (\InvalidArgumentException $e) {
                return back()->withInput()->with('error', $e->getMessage());
            }
        }

        try {
            $amount = isset($validated['offered_amount_inr'])
                ? (int) $validated['offered_amount_inr']
                : null;

            if ($usesChapterMaps) {
                $maps = $this->chapterMapService->syncMaps(
                    $textbook,
                    $chapterMaps->values()->all(),
                    $request->user()->id,
                );

                $assignSyllabusIds = $assignMaps
                    ->pluck('syllabus_chapter_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $mapIdsToAssign = $maps
                    ->filter(fn ($map) => in_array((int) $map->syllabus_chapter_id, $assignSyllabusIds, true))
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $blocked = [];
                foreach ($mapIdsToAssign as $mapId) {
                    $map = $maps->firstWhere('id', $mapId);
                    if (! $map) {
                        continue;
                    }

                    $existing = TextbookChapter::query()
                        ->where('textbook_id', $textbook->id)
                        ->where('syllabus_chapter_id', $map->syllabus_chapter_id)
                        ->first();

                    if (! $existing) {
                        continue;
                    }

                    $guard = app(ContentDuplicateGuardService::class)->check($existing);
                    if ($guard['blocked']) {
                        $blocked[] = $map->bookLabel();
                    }
                }

                if ($blocked !== []) {
                    return back()
                        ->withInput()
                        ->with('error', 'Already uploaded / assigned — cannot re-select: '.implode(', ', $blocked));
                }

                $result = $this->taskService->assignFromChapterMaps(
                    $textbook,
                    $mapIdsToAssign,
                    $uploader,
                    $request->user(),
                    $amount,
                    $amount !== null ? $rateBasis : null,
                    $validated['duplicate_override_reason'] ?? null,
                    $validated['admin_notes'] ?? null,
                );
            } else {
                $blocked = [];
                foreach ($validated['syllabus_chapter_ids'] as $syllabusChapterId) {
                    $existing = TextbookChapter::query()
                        ->where('textbook_id', $textbook->id)
                        ->where('syllabus_chapter_id', $syllabusChapterId)
                        ->first();

                    if (! $existing) {
                        continue;
                    }

                    $guard = app(ContentDuplicateGuardService::class)->check($existing);
                    if ($guard['blocked']) {
                        $blocked[] = $existing->title ?: ('chapter #'.$syllabusChapterId);
                    }
                }

                if ($blocked !== []) {
                    return back()
                        ->withInput()
                        ->with('error', 'Already uploaded / assigned — cannot re-select: '.implode(', ', $blocked));
                }

                $result = $this->taskService->assignSyllabusChapters(
                    $textbook,
                    $validated['syllabus_chapter_ids'],
                    $uploader,
                    $request->user(),
                    $amount,
                    $amount !== null ? $rateBasis : null,
                    $validated['duplicate_override_reason'] ?? null,
                    $validated['admin_notes'] ?? null,
                );
            }
        } catch (\InvalidArgumentException $e) {
            return back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        $count = count($result['tasks']);
        $emailSent = (bool) $result['email_sent'];

        $success = $count === 1
            ? "1 chapter assigned to {$uploader->name}."
            : "{$count} chapters assigned to {$uploader->name}.";

        $success .= $emailSent
            ? " Assignment email sent to {$uploader->email}."
            : ' Warning: assignment email could not be sent — check mail settings.';

        return redirect()
            ->route('admin.content-tasks.index')
            ->with('success', $success)
            ->with('email_sent', $emailSent)
            ->with('assignment_summary', [
                'uploader' => $uploader->only(['id', 'name', 'email']),
                'count' => $count,
            ]);
    }

    public function show(Request $request, ContentUploadTask $contentTask): Response|RedirectResponse
    {
        $contentTask->loadMissing('textbookChapter');

        // Concept jobs have cards, not MCQ sets. Review & publish opens the concept path.
        if ($contentTask->isConceptPathBuild()
            && ! $request->boolean('manage')
            && filled($contentTask->textbookChapter?->pdf_path)) {
            return redirect()->route('admin.textbooks.concept-path', $contentTask->textbookChapter);
        }

        $contentTask->load([
            'assignee:id,name,email',
            'assigner:id,name',
            'textbookChapter.textbook.gradeLevel',
            'textbookChapter.syllabusChapter.chapterHead',
            'textbookChapter.syllabusChapter.syllabusVersion.board',
            'additionalBookTask.textbookChapter.textbook',
            'parentTask.textbookChapter.textbook',
        ]);

        $verification = $this->verificationPayload($contentTask, $request->user());
        $contentTask->refresh()->load([
            'assignee:id,name,email',
            'assigner:id,name',
            'textbookChapter.textbook.gradeLevel',
            'textbookChapter.syllabusChapter.chapterHead',
            'textbookChapter.syllabusChapter.syllabusVersion.board',
            'additionalBookTask.textbookChapter.textbook',
            'parentTask.textbookChapter.textbook',
        ]);
        $taskPayload = $this->serializeTask($contentTask, detailed: true);
        $geminiPending = (int) ($verification['gemini_pending_count'] ?? 0);
        if ($geminiPending > 0 && ! $contentTask->isFillBlankConversion() && ! $contentTask->isConceptPathBuild()) {
            $taskPayload['can_publish'] = false;
            $taskPayload['can_publish_together'] = false;
            $taskPayload['gemini_blocks_publish'] = true;
        }

        return Inertia::render('Admin/ContentTasks/Show', [
            'task' => $taskPayload,
            'verification' => $contentTask->isFillBlankConversion() ? null : $verification,
            'conversionRows' => $contentTask->isFillBlankConversion()
                ? $this->fillBlankConversion->rows($contentTask->textbookChapter)
                : [],
            'activeSeconds' => $this->sessionService->totalActiveSeconds($contentTask),
            'deleteRequests' => $this->chapterLibrary->pendingDeleteRequestsForTask($contentTask),
            'uploaders' => $this->contentUploaders(),
            'textbooks' => $contentTask->textbookChapter?->textbook
                ? $this->bookService->textbooksForGrade((int) $contentTask->textbookChapter->textbook->grade_level_id)
                : [],
        ]);
    }

    public function reassign(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $uploader = User::query()->findOrFail($validated['assigned_to_user_id']);

        try {
            $result = $this->taskService->reassign(
                $contentTask,
                $uploader,
                $request->user(),
                $validated['note'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $success = "Reassigned from {$result['previous_name']} to {$uploader->name}.";
        $success .= $result['email_sent']
            ? " Assignment email sent to {$uploader->email}."
            : ' Warning: assignment email could not be sent — check mail settings.';

        return back()
            ->with('success', $success)
            ->with('email_sent', $result['email_sent']);
    }

    public function bulkReassign(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:50'],
            'task_ids.*' => ['integer', 'exists:content_upload_tasks,id'],
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $uploader = User::query()->findOrFail($validated['assigned_to_user_id']);

        try {
            $result = $this->taskService->reassignMany(
                $validated['task_ids'],
                $uploader,
                $request->user(),
                $validated['note'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($result['moved_count'] === 0) {
            $firstSkip = $result['skipped'][0] ?? 'None of the selected chapters could be reassigned.';

            return back()->with('error', $firstSkip);
        }

        $from = $result['previous_names'] !== []
            ? ' from '.implode(', ', $result['previous_names'])
            : '';
        $success = "Reassigned {$result['moved_count']} chapter(s){$from} to {$uploader->name}.";

        if ($result['skipped_count'] > 0) {
            $success .= ' '.$result['skipped_count'].' skipped.';
        }

        $success .= $result['email_sent']
            ? " Assignment email sent to {$uploader->email}."
            : ' Warning: assignment email could not be sent — check mail settings.';

        return back()
            ->with('success', $success)
            ->with('email_sent', $result['email_sent']);
    }

    public function saveVerificationQuestion(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $question = Question::query()->findOrFail((int) $request->input('question_id'));
        $validated = $request->validate(ContentVerificationService::validationRulesForQuestion($question));

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $this->verificationService->saveQuestion(
                $run,
                (int) $validated['question_id'],
                $validated,
                $request->user(),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Question saved.');
    }

    public function skipVerificationQuestion(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_id' => ['required', 'integer', 'exists:questions,id'],
            'skip_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $this->verificationService->skipQuestion(
                $run,
                (int) $validated['question_id'],
                $request->user(),
                $validated['skip_reason'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Question skipped — not counted in uploader payment.');
    }

    public function unskipVerificationQuestion(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_id' => ['required', 'integer', 'exists:questions,id'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $this->verificationService->unskipQuestion(
                $run,
                (int) $validated['question_id'],
                $request->user(),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Skip cleared.');
    }

    public function aiReviewVerification(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $result = $this->aiVerificationService->reviewAndApply(
                $contentTask,
                $run,
                $request->user(),
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $message = sprintf(
            'AI reviewed %d question(s): %d approved, %d skipped (not paid), %d need your attention.',
            $result['reviewed'],
            $result['approved'],
            $result['skipped'],
            $result['needs_attention'],
        );

        if ($result['reviewed'] === 0) {
            $message = 'Nothing left to AI-review — all questions are already verified or skipped.';
        }

        return back()
            ->with('success', $message)
            ->with('ai_review', $result);
    }

    public function geminiPasteVerification(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'gemini_paste' => ['required', 'string', 'min:20'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $result = $this->geminiPasteService->applyPaste(
                $contentTask,
                $run,
                $request->user(),
                $validated['gemini_paste'],
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($result['reviewed'] === 0 && $result['unparsed'] === 0) {
            return back()->with('success', 'Nothing left to review — all questions are already verified or skipped.');
        }

        $message = sprintf(
            'Gemini review applied: %d verified, %d skipped, %d need your fix.',
            $result['approved'],
            $result['skipped'],
            $result['needs_attention'],
        );

        if ($result['unparsed'] > 0) {
            $message .= sprintf(' %d question(s) were missing from the paste.', $result['unparsed']);
        }

        return back()
            ->with('success', $message)
            ->with('gemini_review', $result);
    }

    public function resetGeminiReview(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        try {
            $this->verificationService->resetForGeminiReview($contentTask, $request->user());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with(
            'success',
            'Verification reset — all questions are pending again. Copy the Gemini prompt, paste the reply, and fix any flagged sums.',
        );
    }

    public function markVerificationBatch(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['integer', 'exists:questions,id'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $marked = $this->verificationService->markVerifiedBatch(
                $run,
                $validated['question_ids'],
                $request->user(),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $run->refresh();
        $contentTask->refresh();

        if ($contentTask->status === ContentUploadTask::STATUS_VERIFIED) {
            return back()->with(
                'success',
                "Marked {$marked} question(s) verified. All done — use Publish below to finish.",
            );
        }

        return back()->with('success', "Marked {$marked} question(s) verified.");
    }

    public function uploadVerificationDiagram(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_id' => ['required', 'integer', 'exists:questions,id'],
            'diagram' => ['required', 'image', 'max:5120'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $this->verificationService->attachDiagram(
                $run,
                (int) $validated['question_id'],
                $request->file('diagram'),
                $request->user(),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Figure uploaded for this question.');
    }

    public function removeVerificationDiagram(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'integer', 'exists:content_verification_runs,id'],
            'question_id' => ['required', 'integer', 'exists:questions,id'],
        ]);

        $run = $this->authorizeVerificationRun($contentTask, (int) $validated['run_id']);

        try {
            $this->verificationService->removeDiagram(
                $run,
                (int) $validated['question_id'],
                $request->user(),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Figure removed.');
    }

    public function returnForReverification(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array'],
            'items.*.question_id' => ['required', 'integer', 'exists:questions,id'],
            'items.*.remark' => ['nullable', 'string', 'max:500'],
            'items.*.number' => ['nullable', 'integer', 'min:1'],
            'items.*.question_text' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->taskService->returnForReverification(
                $contentTask,
                $request->user(),
                $validated['reason'] ?? null,
                $validated['items'] ?? [],
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $count = count($validated['items'] ?? []);
        $message = $count > 0
            ? "Sent {$count} question(s) back to uploader. They will be emailed."
            : 'Sent back to uploader for re-verification. They will be emailed.';

        return back()->with('success', $message);
    }

    public function requestAdditionalBook(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:partial,not_ok_book'],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $result = $this->taskService->requestAdditionalBook(
                $contentTask,
                $request->user(),
                $validated['decision'],
                $validated['note'],
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $name = $result['task']->assignee?->name ?? 'the uploader';
        $message = "Sent back to {$name}. The current upload stays. They were asked to add another book, paid once for this chapter.";
        $message .= $result['email_sent']
            ? ' Email sent.'
            : ' Warning: email could not be sent — check mail settings.';

        return back()->with('success', $message);
    }

    public function publishTogether(ContentUploadTask $contentTask, Request $request): RedirectResponse
    {
        try {
            $this->taskService->publishTogether($contentTask, $request->user());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Both books published. Payment stays the one chapter rate on this task.');
    }

    public function returnHelpRequestQuestion(Request $request, QuestionResolutionItem $item): RedirectResponse
    {
        abort_unless($item->status === QuestionResolutionItem::STATUS_PENDING, 404);

        $validated = $request->validate([
            'issue' => ['required', 'in:wrong_answer,incomplete,other'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validated['issue'] === 'other' && ! filled(trim((string) ($validated['remark'] ?? '')))) {
            return back()->with('error', 'Add a short note so the uploader knows what to fix.');
        }

        $item->loadMissing('question');

        if (! $item->question) {
            return back()->with('error', 'This question is no longer available.');
        }

        try {
            $this->taskService->returnHelpRequestQuestion(
                $item->question,
                $request->user(),
                $validated['issue'],
                $validated['remark'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'This sum is on the uploader dashboard to correct. They get an email when they open it.');
    }

    public function markHelpRequestCorrected(Request $request, QuestionResolutionItem $item): RedirectResponse
    {
        abort_unless($item->status === QuestionResolutionItem::STATUS_PENDING, 404);

        try {
            app(QuestionResolutionService::class)->markCorrectedByTeacher($item, $request->user());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Marked corrected. The sum is back on the student\'s list to retry.');
    }

    public function publish(ContentUploadTask $contentTask, Request $request): RedirectResponse
    {
        try {
            if ($contentTask->isFillBlankConversion()) {
                $this->fillBlankConversion->publish($contentTask, $request->user());
            } else {
                $this->taskService->publish($contentTask, $request->user());
            }
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', match (true) {
            $contentTask->isFillBlankConversion() => 'Fill-in-blank and written sets published.',
            $contentTask->isConceptPathBuild() => 'Concept path published.',
            default => 'Task marked published.',
        });
    }

    public function clearConversionRows(Request $request, ContentUploadTask $contentTask): RedirectResponse
    {
        abort_unless($contentTask->isFillBlankConversion(), 404);

        $validated = $request->validate([
            'indexes' => ['required', 'array', 'min:1'],
            'indexes.*' => ['integer', 'min:0'],
        ]);

        try {
            $cleared = $this->fillBlankConversion->clearRows($contentTask, $validated['indexes']);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $cleared === 1
            ? 'Removed fill-in-blank for 1 question (MCQ kept).'
            : "Removed fill-in-blank for {$cleared} questions (MCQs kept).");
    }

    public function clearAllConversionRows(ContentUploadTask $contentTask): RedirectResponse
    {
        abort_unless($contentTask->isFillBlankConversion(), 404);

        try {
            $cleared = $this->fillBlankConversion->clearAll($contentTask);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $cleared > 0
            ? "Cleared all fill-in-blank conversion drafts ({$cleared} rows). MCQs unchanged."
            : 'No fill-in-blank drafts to clear.');
    }

    public function assignFillBlankConversion(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'textbook_chapter_id' => ['required', 'integer', 'exists:textbook_chapters,id'],
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'offered_amount_inr' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $chapter = TextbookChapter::query()->findOrFail($validated['textbook_chapter_id']);
        $uploader = User::query()->findOrFail($validated['assigned_to_user_id']);

        if (! $uploader->groups()->where('code', User::ROLE_CONTENT_UPLOADER)->exists()) {
            return back()->with('error', 'Pick a content uploader.');
        }

        try {
            $task = $this->fillBlankConversion->assign(
                $chapter,
                $uploader,
                $request->user(),
                $validated['offered_amount_inr'] ?? null,
                isset($validated['offered_amount_inr']) ? ContentRateCard::BASIS_PER_QUESTION : null,
                $validated['admin_notes'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.content-tasks.show', $task)
            ->with('success', "Fill-in-blank conversion assigned to {$uploader->name}.");
    }

    public function assignConceptPathBuild(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'textbook_chapter_id' => ['nullable', 'integer', 'exists:textbook_chapters,id', 'required_without:textbook_chapter_ids'],
            'textbook_chapter_ids' => ['nullable', 'array', 'min:1', 'required_without:textbook_chapter_id'],
            'textbook_chapter_ids.*' => ['integer', 'exists:textbook_chapters,id'],
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'offered_amount_inr' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $uploader = User::query()->findOrFail($validated['assigned_to_user_id']);

        if (! $uploader->groups()->where('code', User::ROLE_CONTENT_UPLOADER)->exists()) {
            return back()->with('error', 'Pick a content uploader.');
        }

        $chapterIds = collect($validated['textbook_chapter_ids'] ?? [])
            ->push($validated['textbook_chapter_id'] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $chapters = TextbookChapter::query()
            ->whereIn('id', $chapterIds)
            ->get();

        if ($chapters->count() !== count($chapterIds)) {
            return back()->with('error', 'One or more chapters could not be found.');
        }

        try {
            $tasks = $this->conceptPathJobs->assignMany(
                $chapters->all(),
                $uploader,
                $request->user(),
                $validated['offered_amount_inr'] ?? ConceptPathJobService::DEFAULT_AMOUNT_INR,
                $validated['admin_notes'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $count = count($tasks);
        $amount = $tasks[0]->offered_amount_inr ?? ConceptPathJobService::DEFAULT_AMOUNT_INR;

        return back()->with(
            'success',
            $count === 1
                ? "Concept builder (₹{$amount}) assigned to {$uploader->name}."
                : "{$count} concept builder jobs (₹{$amount} each) assigned to {$uploader->name}.",
        );
    }

    public function approveQuestionDelete(Request $request, ContentUploadTask $contentTask, ContentQuestionDeleteRequest $deleteRequest): RedirectResponse
    {
        abort_unless((int) $deleteRequest->content_upload_task_id === (int) $contentTask->id, 404);

        $validated = $request->validate([
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->chapterQuestions->approveDeleteRequest(
                $deleteRequest,
                $request->user(),
                $validated['admin_note'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Question deleted.');
    }

    public function rejectQuestionDelete(Request $request, ContentUploadTask $contentTask, ContentQuestionDeleteRequest $deleteRequest): RedirectResponse
    {
        abort_unless((int) $deleteRequest->content_upload_task_id === (int) $contentTask->id, 404);

        $validated = $request->validate([
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->chapterQuestions->rejectDeleteRequest(
                $deleteRequest,
                $request->user(),
                $validated['admin_note'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Delete request rejected.');
    }

    private static function chapterLabel(SyllabusChapter $chapter): string
    {
        $number = trim((string) $chapter->chapter_number);

        return $number !== '' ? "{$number} — {$chapter->name}" : $chapter->name;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTask(ContentUploadTask $task, bool $detailed = false): array
    {
        $chapter = $task->textbookChapter;

        $data = [
            'id' => $task->id,
            'work_type' => $task->work_type ?: ContentUploadTask::WORK_TYPE_MCQ_UPLOAD,
            'work_type_label' => $task->workTypeLabel(),
            'is_fill_blank_conversion' => $task->isFillBlankConversion(),
            'is_concept_path_build' => $task->isConceptPathBuild(),
            'status' => $task->status,
            'status_label' => $task->statusLabel(),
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
            'published_at' => $task->published_at?->toIso8601String(),
            'assignee' => $task->assignee?->only(['id', 'name', 'email']),
            'can_reassign' => $task->canReassign(),
            'chapter' => $chapter ? [
                'id' => $chapter->id,
                'chapter_number' => $chapter->displayChapterNumber(),
                'title' => $chapter->displayTitle(),
                'chapter_head_name' => $chapter->displayChapterHeadName(),
                'status' => $chapter->status,
                'textbook_name' => $chapter->textbook?->name,
                'textbook_code' => $chapter->textbook?->code,
                'book_author_name' => $chapter->textbook?->name,
                'board_code' => $chapter->syllabusChapter?->syllabusVersion?->board?->code,
                'board_name' => $chapter->syllabusChapter?->syllabusVersion?->board?->name,
                'textbook_id' => $chapter->textbook_id,
                'grade_name' => $chapter->textbook?->gradeLevel?->name,
                'has_pdf' => $this->bookService->hasStoredPdf($chapter),
                'pdf_url' => $chapter->pdfUrl(),
                'concept_path_url' => $this->bookService->hasStoredPdf($chapter)
                    ? route('admin.textbooks.concept-path', $chapter)
                    : null,
            ] : null,
        ];

        if ($detailed) {
            $data['duplicate_override_reason'] = $task->duplicate_override_reason;
            $data['admin_notes'] = $task->admin_notes;
            $data['assigner'] = $task->assigner?->only(['id', 'name']);
            $data['can_return_for_reverification'] = ! $task->isFillBlankConversion() && ! $task->isConceptPathBuild() && in_array($task->status, [
                ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
                ContentUploadTask::STATUS_VERIFIED,
                ContentUploadTask::STATUS_PUBLISHED,
                ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ], true);
            $data['can_verify_questions'] = ! $task->isFillBlankConversion() && ! $task->isConceptPathBuild() && in_array($task->status, [
                ContentUploadTask::STATUS_UPLOADED,
                ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
                ContentUploadTask::STATUS_VERIFIED,
                ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
                ContentUploadTask::STATUS_PUBLISHED,
            ], true);
            $publishable = [
                ContentUploadTask::STATUS_VERIFIED,
                ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ];
            if ($task->needsAdditionalBook()) {
                $publishable[] = ContentUploadTask::STATUS_IN_PROGRESS;
                $publishable[] = ContentUploadTask::STATUS_UPLOADED;
                $publishable[] = ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS;
            }
            $data['can_publish'] = $task->isFillBlankConversion()
                ? $task->status === ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH
                : in_array($task->status, $publishable, true);
            $data['review_decision'] = $task->review_decision;
            $data['review_decision_label'] = $task->reviewDecisionLabel();
            $data['review_decision_note'] = $task->review_decision_note;
            $data['parent_task_id'] = $task->parent_task_id;
            $data['included_in_chapter_rate'] = $task->parent_task_id !== null;
            $data['can_request_additional_book'] = ! $task->parent_task_id
                && ! $task->isFillBlankConversion()
                && ! $task->isConceptPathBuild()
                && ! $task->needsAdditionalBook()
                && in_array($task->status, [
                    ContentUploadTask::STATUS_UPLOADED,
                    ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
                    ContentUploadTask::STATUS_VERIFIED,
                    ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
                ], true);
            $child = $task->additionalBookTask;
            $data['additional_book'] = $child ? [
                'id' => $child->id,
                'status' => $child->status,
                'status_label' => $child->statusLabel(),
                'book_name' => $child->textbookChapter?->textbook?->name,
                'ready' => in_array($child->status, [
                    ContentUploadTask::STATUS_VERIFIED,
                    ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
                    ContentUploadTask::STATUS_PUBLISHED,
                ], true),
            ] : null;
            $data['can_publish_together'] = $task->needsAdditionalBook()
                && ($data['additional_book']['ready'] ?? false);
            $parent = $task->parentTask;
            $data['parent_task'] = $parent ? [
                'id' => $parent->id,
                'book_name' => $parent->textbookChapter?->textbook?->name,
            ] : null;
        }

        return $data;
    }

    /**
     * @return array{
     *     run_id: int,
     *     questions: list<array<string, mixed>>,
     *     summary: array<string, int>,
     *     set_plan: list<array<string, mixed>>,
     *     set_plan_summary: string,
     *     set_plan_parts: int
     * }|null
     */
    private function verificationPayload(ContentUploadTask $task, User $user): ?array
    {
        if ($task->isFillBlankConversion() || $task->isConceptPathBuild()) {
            return null;
        }

        if (! in_array($task->status, [
            ContentUploadTask::STATUS_UPLOADED,
            ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_PUBLISHED,
        ], true)) {
            return null;
        }

        $chapter = $task->textbookChapter;
        if (! $chapter || $chapter->mcqWorksheetIds() === []) {
            return null;
        }

        $setPlan = $this->setPlanService->alignStoredPlanWithWorksheets($chapter);
        $task->setRelation('textbookChapter', $chapter->fresh());

        $verification = $this->verificationService->forTask($task, $user);
        $this->verificationService->maybeCompleteRunIfAllVerified($verification['run']);

        $pendingQuestions = collect($verification['questions'])
            ->filter(fn (array $row) => ! $this->verificationService->isGeminiDoneRow($row))
            ->values()
            ->all();

        return [
            'run_id' => $verification['run']->id,
            'questions' => $verification['questions'],
            'summary' => $verification['summary'],
            'progress' => $this->verificationService->progressForTask($task, $user),
            'gemini_pending_count' => $this->verificationService->countPendingGeminiQuestions($verification['questions']),
            'gemini_prompt' => $this->geminiPasteService->buildPrompt(
                $pendingQuestions,
                $this->geminiPasteService->chapterLabel($task),
            ),
            'gemini_prompt_parts' => $this->geminiPasteService->buildPromptParts(
                $task,
                $verification['questions'],
                $setPlan,
            ),
            'set_plan' => collect($setPlan)->values()->map(function (array $row, int $index) {
                $from = (int) ($row['q_from'] ?? 0);
                $to = (int) ($row['q_to'] ?? 0);

                return [
                    'part' => $index + 1,
                    'set_code' => (string) ($row['set_code'] ?? ''),
                    'q_from' => $from,
                    'q_to' => $to,
                    'question_count' => max(0, $to - $from + 1),
                    'description' => trim((string) ($row['description'] ?? '')),
                ];
            })->all(),
            'set_plan_summary' => $this->setPlanService->summary($setPlan),
            'set_plan_parts' => count($setPlan),
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{id: int, name: string, email: string}>
     */
    private function contentUploaders()
    {
        return User::query()
            ->whereHas('groups', fn ($q) => $q->where('code', User::ROLE_CONTENT_UPLOADER))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    private function authorizeVerificationRun(ContentUploadTask $task, int $runId): ContentVerificationRun
    {
        $run = ContentVerificationRun::query()->findOrFail($runId);

        if ($run->content_upload_task_id !== $task->id) {
            abort(403);
        }

        return $run;
    }

    /**
     * @return list<string>
     */
    private function statusOptions(): array
    {
        return [
            ContentUploadTask::STATUS_PENDING_AGREEMENT,
            ContentUploadTask::STATUS_IN_PROGRESS,
            ContentUploadTask::STATUS_UPLOADED,
            ContentUploadTask::STATUS_VERIFICATION_IN_PROGRESS,
            ContentUploadTask::STATUS_VERIFIED,
            ContentUploadTask::STATUS_SUBMITTED_FOR_PUBLISH,
            ContentUploadTask::STATUS_PUBLISHED,
            ContentUploadTask::STATUS_CANCELLED,
        ];
    }
}
