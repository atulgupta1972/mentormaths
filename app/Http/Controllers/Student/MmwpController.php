<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\MmwpCase;
use App\Models\User;
use App\Services\MmwpService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MmwpController extends Controller
{
    public function __construct(private MmwpService $mmwp) {}

    public function catalog(Request $request): Response
    {
        $user = auth()->user();
        abort_unless($user, 403);

        $chapterId = $request->integer('chapter') ?: null;
        $cases = $this->mmwp->catalogFor($user, $chapterId)->map(fn (MmwpCase $case) => [
            'id' => $case->id,
            'title' => $case->title,
            'topic' => $case->topic,
            'stem' => $case->stem,
            'class_label' => $case->class_label,
            'chapter_label' => $case->chapter_label,
            'syllabus_chapter_id' => $case->syllabus_chapter_id,
            'difficulty' => $case->difficulty,
            'parts_count' => $case->parts_count,
            'open_url' => route('student.mmwp.show', $case),
        ]);

        return Inertia::render('Student/Mmwp/Catalog', [
            'cases' => $cases,
            'chapter_id' => $chapterId,
        ]);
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
