<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Board;
use App\Models\MmwpCase;
use App\Models\SyllabusChapter;
use App\Services\AdminGradeContext;
use App\Services\MmwpService;
use App\Support\DiagramQuestionSupport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MmwpController extends Controller
{
    public function __construct(
        private MmwpService $mmwp,
        private AdminGradeContext $gradeContext,
    ) {}

    public function index(Request $request): Response
    {
        $chapterId = $request->integer('syllabus_chapter_id') ?: null;
        $chapter = $chapterId
            ? SyllabusChapter::query()->with(['syllabusVersion.gradeLevel', 'syllabusVersion.board', 'topics'])->find($chapterId)
            : null;

        if ($chapter?->syllabusVersion) {
            $this->gradeContext->persist($request, $chapter->syllabusVersion->grade_level_id);
            $this->gradeContext->persistBoard($request, $chapter->syllabusVersion->board_id);
        }

        if ($request->exists('board_id')) {
            $this->gradeContext->persistBoard($request, $request->integer('board_id') ?: null);
        }
        if ($request->exists('grade_level_id')) {
            $this->gradeContext->persist($request, $request->integer('grade_level_id') ?: null);
        }

        $grade = $this->gradeContext->resolve($request);
        $boardId = $this->gradeContext->resolveBoardId($request);
        if (! $boardId && ! $request->exists('board_id')) {
            $boardId = Board::query()->where('code', 'CBSE')->where('is_active', true)->value('id');
            if ($boardId) {
                $this->gradeContext->persistBoard($request, (int) $boardId);
            }
        }

        $gradeId = $grade?->id;
        $showUnlinked = $request->boolean('unlinked');
        $choices = $this->mmwp->filterChoices();
        $dashboard = $this->mmwp->coverageDashboard($boardId ? (int) $boardId : null, $gradeId);

        $cases = MmwpCase::query()
            ->with('parts')
            ->withCount('parts')
            ->when($showUnlinked, fn ($query) => $query->whereNull('syllabus_chapter_id'))
            ->when(! $showUnlinked && $chapterId, fn ($query) => $query->where('syllabus_chapter_id', $chapterId))
            ->when(! $showUnlinked && ! $chapterId && $gradeId, fn ($query) => $query->where('grade_level_id', $gradeId))
            ->when(! $showUnlinked && ! $chapterId && ! $gradeId && $boardId, function ($query) use ($boardId) {
                $query->whereHas('chapter.syllabusVersion', fn ($inner) => $inner->where('board_id', $boardId));
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (MmwpCase $case) {
                $review = $this->mmwp->editPayload($case);

                return [
                    'id' => $case->id,
                    'title' => $case->title,
                    'topic' => $case->topic,
                    'stem' => $case->stem,
                    'diagram_url' => $case->diagram_url,
                    'class_label' => $case->class_label,
                    'chapter_label' => $case->chapter_label,
                    'difficulty' => $case->difficulty,
                    'parts_count' => $case->parts_count,
                    'test_number' => $case->test_number,
                    'status' => $case->status,
                    'syllabus_chapter_id' => $case->syllabus_chapter_id,
                    'play_url' => route('admin.mmwp.play', $case),
                    'edit_url' => route('admin.mmwp.edit', $case),
                    'parts' => $review['parts'],
                ];
            });

        return Inertia::render('Admin/Mmwp/Index', [
            'cases' => $cases,
            'dashboard' => $dashboard,
            'boards' => $choices['boards'],
            'grades' => $choices['grades'],
            'chapters' => $this->mmwp->chapterChoices($boardId ? (int) $boardId : null, $gradeId),
            'selectedBoardId' => $boardId ? (int) $boardId : null,
            'selectedGradeId' => $gradeId,
            'selectedChapterId' => $chapter?->id,
            'showUnlinked' => $showUnlinked,
            'tests' => $chapter ? $this->mmwp->testSummaries($chapter) : [],
            'chapter' => $chapter ? [
                'id' => $chapter->id,
                'label' => ($chapter->syllabusVersion?->board?->code ?? '').' '
                    .($chapter->syllabusVersion?->gradeLevel?->name ?? '')
                    .' · '.$this->mmwp->chapterLabel($chapter),
            ] : null,
            'cursorPrompt' => session('mmwp_cursor_prompt'),
            'promptChapterId' => session('mmwp_prompt_chapter_id'),
            'targetCount' => session('mmwp_target_count', 5),
            'focus' => session('mmwp_focus', ''),
            'figures' => session()->has('mmwp_figures')
                ? (bool) session('mmwp_figures')
                : DiagramQuestionSupport::looksLikeGeometryChapter($chapter),
            'pageError' => session('error'),
            'oldJson' => (string) old('json', ''),
        ]);
    }

    public function prompt(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['required', 'exists:syllabus_chapters,id'],
            'total' => ['nullable', 'integer', 'min:1', 'max:12'],
            'focus' => ['nullable', 'string', 'max:500'],
            'figures' => ['nullable', 'boolean'],
        ]);

        $chapter = SyllabusChapter::query()->findOrFail($validated['syllabus_chapter_id']);
        $figures = $request->boolean('figures');

        $prompt = $this->mmwp->cursorPrompt($chapter, [
            'total' => (int) ($validated['total'] ?? 5),
            'focus' => $validated['focus'] ?? '',
            'figures' => $figures,
        ]);

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id])
            ->with('mmwp_cursor_prompt', $prompt)
            ->with('mmwp_prompt_chapter_id', $chapter->id)
            ->with('mmwp_target_count', (int) ($validated['total'] ?? 5))
            ->with('mmwp_focus', $validated['focus'] ?? '')
            ->with('mmwp_figures', $figures);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['required', 'exists:syllabus_chapters,id'],
            'json' => ['nullable', 'string', 'required_without:pack'],
            'pack' => ['nullable', 'file', 'mimes:zip', 'max:51200', 'required_without:json'],
            'test_number' => ['nullable', 'integer', 'min:1', 'max:999'],
            'figures' => ['nullable', 'boolean'],
        ], [
            'json.required_without' => 'Paste the MMWP JSON, or upload a zip with cases.json and figure images.',
            'pack.required_without' => 'Paste the MMWP JSON, or upload a zip with cases.json and figure images.',
            'pack.mimes' => 'Upload a .zip file (cases.json + PNG/JPG figures).',
        ]);

        $chapter = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel'])
            ->findOrFail($validated['syllabus_chapter_id']);

        $tempDir = null;
        try {
            if ($request->hasFile('pack')) {
                $parsed = $this->mmwp->parseZip($request->file('pack'));
                $cases = $parsed['cases'];
                $tempDir = $parsed['temp_dir'];
            } else {
                $cases = $this->mmwp->parseImport((string) ($validated['json'] ?? ''));
                $wantsFigures = $request->exists('figures') ? $request->boolean('figures') : null;
                if ($wantsFigures === false) {
                    $cases = $this->mmwp->withoutFigureRequirements($cases);
                } elseif ($this->mmwp->casesNeedFigures($cases)) {
                    throw new \InvalidArgumentException('This JSON asks for figures. Click No figures to save it without images, or zip cases.json with case1.png, case2.png, … and upload the zip.');
                }
            }
            $saved = $this->mmwp->saveCases($cases, $chapter, $request->user()?->id, isset($validated['test_number']) ? (int) $validated['test_number'] : null);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Could not save these MMWP cases. '.$e->getMessage());
        } finally {
            $this->mmwp->cleanupTempDir($tempDir);
        }

        $class = $chapter->syllabusVersion?->gradeLevel?->name ?: 'the class';

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id])
            ->with('success', count($saved).' MMWP case'.(count($saved) === 1 ? '' : 's').' saved for '.$class.' · '.$this->mmwp->chapterLabel($chapter).' · Test '.$saved[0]->test_number.'.');
    }

    public function split(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['required', 'exists:syllabus_chapters,id'],
            'size' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $chapter = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel'])
            ->findOrFail($validated['syllabus_chapter_id']);

        $count = $this->mmwp->splitChapterTests($chapter, (int) $validated['size'], $request->user()?->id);

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id])
            ->with('success', 'This chapter now has '.$count.' word-problem test'.($count === 1 ? '' : 's').'.');
    }

    public function linkUnlinked(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['required', 'exists:syllabus_chapters,id'],
        ]);

        $chapter = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel'])
            ->findOrFail($validated['syllabus_chapter_id']);

        try {
            $saved = $this->mmwp->linkUnlinkedCases($chapter);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $class = $chapter->syllabusVersion?->gradeLevel?->name ?: 'the class';

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id])
            ->with('success', $saved.' MMWP case'.($saved === 1 ? '' : 's').' saved for '.$class.' · '.$this->mmwp->chapterLabel($chapter).'.');
    }

    public function link(Request $request, MmwpCase $mmwp): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['required', 'exists:syllabus_chapters,id'],
        ]);

        $chapter = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel'])
            ->findOrFail($validated['syllabus_chapter_id']);

        try {
            $this->mmwp->linkCase($mmwp, $chapter);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $class = $chapter->syllabusVersion?->gradeLevel?->name ?: 'the class';

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id])
            ->with('success', $mmwp->title.' saved for '.$class.' · '.$this->mmwp->chapterLabel($chapter).'.');
    }

    public function edit(MmwpCase $mmwp): Response
    {
        $back = $mmwp->syllabus_chapter_id
            ? route('admin.mmwp.index', ['syllabus_chapter_id' => $mmwp->syllabus_chapter_id])
            : route('admin.mmwp.index');

        return Inertia::render('Admin/Mmwp/Edit', [
            'case' => $this->mmwp->editPayload($mmwp),
            'back_url' => $back,
            'play_url' => route('admin.mmwp.play', $mmwp),
        ]);
    }

    public function update(Request $request, MmwpCase $mmwp): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'topic' => ['nullable', 'string', 'max:255'],
            'stem' => ['required', 'string'],
            'difficulty' => ['nullable', 'string', 'max:20'],
            'parts' => ['required', 'array', 'min:2'],
            'parts.*.id' => ['required', 'integer'],
            'parts.*.part_label' => ['nullable', 'string', 'max:40'],
            'parts.*.question_text' => ['required', 'string'],
            'parts.*.answer_format' => ['required', 'string', 'max:20'],
            'parts.*.correct_answer' => ['required', 'string', 'max:255'],
            'parts.*.decimal_places' => ['nullable', 'integer', 'min:0', 'max:8'],
            'parts.*.method_hint' => ['nullable', 'string'],
            'parts.*.explanation' => ['nullable', 'string'],
            'parts.*.marks' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        try {
            $updated = $this->mmwp->updateCase($mmwp, $validated);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $back = $updated->syllabus_chapter_id
            ? route('admin.mmwp.index', ['syllabus_chapter_id' => $updated->syllabus_chapter_id])
            : route('admin.mmwp.index');

        return redirect()
            ->to($back)
            ->with('success', $updated->title.' answers saved.');
    }

    public function play(MmwpCase $mmwp): Response
    {
        abort_unless($mmwp->isPublished() || auth()->user()?->isAdmin(), 404);

        return Inertia::render('Student/Mmwp/Play', [
            ...$this->mmwp->playPayload($mmwp, auth()->user()),
            'check_url' => route('admin.mmwp.check', $mmwp),
            'back_url' => route('admin.mmwp.index'),
            'is_staff_preview' => true,
        ]);
    }

    public function check(Request $request, MmwpCase $mmwp)
    {
        $validated = $request->validate([
            'answers' => ['required', 'array'],
        ]);

        return response()->json($this->mmwp->checkCase($mmwp, $validated['answers'], null, true));
    }
}
