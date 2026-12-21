<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MmwpCase;
use App\Models\SyllabusChapter;
use App\Services\AdminGradeContext;
use App\Services\MmwpService;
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
        $grade = $this->gradeContext->resolve($request);
        $chapterId = $request->integer('syllabus_chapter_id') ?: null;
        $chapter = $chapterId
            ? SyllabusChapter::query()->with(['syllabusVersion.gradeLevel', 'syllabusVersion.board', 'topics'])->find($chapterId)
            : null;

        $cases = MmwpCase::query()
            ->withCount('parts')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MmwpCase $case) => [
                'id' => $case->id,
                'title' => $case->title,
                'topic' => $case->topic,
                'class_label' => $case->class_label,
                'chapter_label' => $case->chapter_label,
                'difficulty' => $case->difficulty,
                'parts_count' => $case->parts_count,
                'status' => $case->status,
                'play_url' => route('admin.mmwp.play', $case),
            ]);

        return Inertia::render('Admin/Mmwp/Index', [
            'cases' => $cases,
            'chapters' => $this->chapterOptions($grade?->id),
            'selectedChapterId' => $chapter?->id,
            'chapter' => $chapter ? [
                'id' => $chapter->id,
                'label' => ($chapter->syllabusVersion?->board?->code ?? '').' '
                    .($chapter->syllabusVersion?->gradeLevel?->name ?? '')
                    .' · Ch '.$chapter->chapter_number.' '.$chapter->name,
            ] : null,
            'cursorPrompt' => session('mmwp_cursor_prompt'),
            'targetCount' => session('mmwp_target_count', 5),
            'focus' => session('mmwp_focus', ''),
            'pageError' => session('error'),
        ]);
    }

    public function prompt(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['nullable', 'exists:syllabus_chapters,id'],
            'total' => ['nullable', 'integer', 'min:1', 'max:12'],
            'focus' => ['nullable', 'string', 'max:500'],
        ]);

        $chapter = ! empty($validated['syllabus_chapter_id'])
            ? SyllabusChapter::query()->find($validated['syllabus_chapter_id'])
            : null;

        $prompt = $this->mmwp->cursorPrompt($chapter, [
            'total' => (int) ($validated['total'] ?? 5),
            'focus' => $validated['focus'] ?? '',
        ]);

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter?->id])
            ->with('mmwp_cursor_prompt', $prompt)
            ->with('mmwp_target_count', (int) ($validated['total'] ?? 5))
            ->with('mmwp_focus', $validated['focus'] ?? '');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'syllabus_chapter_id' => ['nullable', 'exists:syllabus_chapters,id'],
            'json' => ['required', 'string'],
        ]);

        $chapter = ! empty($validated['syllabus_chapter_id'])
            ? SyllabusChapter::query()->find($validated['syllabus_chapter_id'])
            : null;

        try {
            $cases = $this->mmwp->parseImport($validated['json']);
            $saved = $this->mmwp->saveCases($cases, $chapter, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter?->id])
            ->with('success', count($saved).' MMWP case'.(count($saved) === 1 ? '' : 's').' saved to the question bank.');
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

    /**
     * @return list<array{id: int, label: string}>
     */
    private function chapterOptions(?int $gradeLevelId): array
    {
        $query = SyllabusChapter::query()
            ->join('syllabus_versions', 'syllabus_versions.id', '=', 'syllabus_chapters.syllabus_version_id')
            ->join('grade_levels', 'grade_levels.id', '=', 'syllabus_versions.grade_level_id')
            ->join('boards', 'boards.id', '=', 'syllabus_versions.board_id')
            ->orderBy('grade_levels.sort_order')
            ->orderBy('syllabus_chapters.sort_order')
            ->select(
                'syllabus_chapters.id',
                'syllabus_chapters.chapter_number',
                'syllabus_chapters.name',
                'grade_levels.name as grade_name',
                'boards.code as board_code',
            );

        if ($gradeLevelId) {
            $query->where('syllabus_versions.grade_level_id', $gradeLevelId);
        }

        return $query->limit(200)->get()->map(fn ($chapter) => [
            'id' => $chapter->id,
            'label' => "{$chapter->board_code} {$chapter->grade_name} — Ch {$chapter->chapter_number} {$chapter->name}",
        ])->all();
    }
}
