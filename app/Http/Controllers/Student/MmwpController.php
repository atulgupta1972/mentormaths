<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\MmwpCase;
use App\Models\SyllabusChapter;
use App\Models\User;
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

    public function catalog(Request $request): Response
    {
        $user = auth()->user();
        abort_unless($user, 403);

        $chapterId = $request->integer('chapter') ?: null;
        $gradeId = $user->isStudent() ? null : $this->gradeContext->resolve($request)?->id;

        return Inertia::render('Student/Mmwp/Catalog', [
            'sets' => $this->mmwp->catalogSetsFor($user, $chapterId, $gradeId ? (int) $gradeId : null),
            'chapter_id' => $chapterId,
        ]);
    }

    public function chapter(Request $request, SyllabusChapter $syllabusChapter): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user, 403);

        return redirect()->to($this->mmwp->openChapterSet($user, $syllabusChapter, $request->integer('test') ?: null));
    }

    public function show(MmwpCase $mmwp): Response
    {
        $user = $this->abortUnlessCanOpen($mmwp);

        return Inertia::render('Student/Mmwp/Play', [
            ...$this->mmwp->playPayload($mmwp, $user),
            'check_url' => route('student.mmwp.check', $mmwp),
            'back_url' => $mmwp->syllabus_chapter_id
                ? route('student.mmwp.catalog', ['chapter' => $mmwp->syllabus_chapter_id])
                : route('student.mmwp.catalog'),
            'is_staff_preview' => false,
        ]);
    }

    public function check(Request $request, MmwpCase $mmwp)
    {
        $user = $this->abortUnlessCanOpen($mmwp);
        $validated = $request->validate([
            'answers' => ['required', 'array'],
            'reveal' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->mmwp->checkCase(
            $mmwp,
            $validated['answers'],
            $user,
            (bool) ($validated['reveal'] ?? false),
        ));
    }

    private function abortUnlessCanOpen(MmwpCase $case): User
    {
        $user = auth()->user();
        abort_unless($user, 403);
        abort_unless($this->mmwp->studentCanOpen($user, $case), 404);

        return $user;
    }
}
