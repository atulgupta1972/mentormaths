<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\HolidayAssignment;
use App\Models\StudentEnrollment;
use App\Models\MmwpCase;
use App\Models\SyllabusChapter;
use App\Models\SyllabusVersion;
use App\Services\AdminGradeContext;
use App\Services\HolidayAssignmentService;
use App\Services\MmwpService;
use App\Support\AssignmentMailer;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class HolidayAssignmentController extends Controller
{
    public function __construct(
        private HolidayAssignmentService $holidayAssignments,
        private AdminGradeContext $gradeContext,
    ) {}

    public function index(Request $request): Response
    {
        $campaigns = HolidayAssignment::query()
            ->with([
                'gradeLevel:id,name',
                'board:id,code,name',
                'syllabusChapter:id,name',
                'creator:id,name',
            ])
            ->withCount('recipients')
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (HolidayAssignment $row) => [
                'id' => $row->id,
                'code' => $row->code,
                'title' => $row->title,
                'grade_name' => $row->gradeLevel?->name,
                'board_code' => $row->board?->code,
                'chapter_name' => $row->syllabusChapter?->name,
                'recipients_count' => $row->recipients_count,
                'announced_at' => $row->announced_at?->toIso8601String(),
                'created_by' => $row->creator?->name,
            ]);

        return Inertia::render('Admin/HolidayAssignments/Index', [
            'campaigns' => $campaigns,
        ]);
    }

    public function create(Request $request): Response
    {
        $grade = $this->gradeContext->resolve($request);
        $activeYear = AcademicYear::active();
        $databaseReady = $this->holidayAssignmentSchemaReady();

        return Inertia::render('Admin/HolidayAssignments/Create', [
            'suggestedCode' => $databaseReady ? $this->holidayAssignments->nextCode() : 'HA-01',
            'selectedGrade' => $grade?->only(['id', 'name']),
            'activeYear' => $activeYear?->only(['id', 'name']),
            'boards' => Board::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'chapters' => $this->chapterOptions($grade?->id, $request->integer('board_id') ?: null),
            'students' => $this->studentOptions($grade?->id, $request->integer('board_id') ?: null),
            'worksheets' => [],
            'databaseReady' => $databaseReady,
            'filters' => [
                'board_id' => $request->integer('board_id') ?: null,
                'syllabus_chapter_id' => $request->integer('syllabus_chapter_id') ?: null,
            ],
        ]);
    }

    public function worksheets(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
                'syllabus_chapter_id' => ['required', 'integer', 'exists:syllabus_chapters,id'],
            ]);

            $chapterId = (int) $validated['syllabus_chapter_id'];
            $chapter = SyllabusChapter::query()->with('syllabusVersion')->find($chapterId);

            if ($chapter) {
                try {
                    app(MmwpService::class)->syncChapterTests($chapter, $request->user()?->id);
                } catch (\Throwable $exception) {
                    Log::warning('holiday-assignments.worksheets: MMWP sync failed', [
                        'syllabus_chapter_id' => $chapter->id,
                        'message' => $exception->getMessage(),
                    ]);
                }
            }

            $worksheets = $this->holidayAssignments->publishedWorksheetsForChapter(
                (int) $validated['grade_level_id'],
                $chapterId,
            );

            $mmwpPublishedCases = 0;
            if ($chapter) {
                try {
                    $mmwpPublishedCases = MmwpCase::query()
                        ->where('syllabus_chapter_id', $chapter->id)
                        ->where('status', MmwpCase::STATUS_PUBLISHED)
                        ->count();
                } catch (\Throwable) {
                    $mmwpPublishedCases = 0;
                }
            }

            $mmwpWorksheetCount = collect($worksheets)->where('category', 'mmwp')->count();

            $activeYear = AcademicYear::active();
            $chapterYearId = $chapter?->syllabusVersion?->academic_year_id;
            $chapterYearMismatch = $activeYear && $chapterYearId && $chapterYearId !== $activeYear->id;

            return response()->json([
                'worksheets' => $worksheets,
                'mmwp_published_cases' => $mmwpPublishedCases,
                'mmwp_worksheet_count' => $mmwpWorksheetCount,
                'mmwp_admin_url' => $chapter
                    ? url('/admin/mmwp?syllabus_chapter_id='.$chapter->id)
                    : null,
                'chapter_year_mismatch' => $chapterYearMismatch,
            ]);
        } catch (\Throwable $exception) {
            Log::error('holiday-assignments.worksheets failed', [
                'message' => $exception->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'worksheets' => [],
                'mmwp_published_cases' => 0,
                'mmwp_worksheet_count' => 0,
                'mmwp_admin_url' => null,
                'chapter_year_mismatch' => false,
                'error' => 'Could not load worksheets for this chapter.',
            ], 500);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $this->holidayAssignmentSchemaReady()) {
            return back()->withInput()->with(
                'error',
                'Holiday assignment tables are not installed. On the server run: php artisan migrate --force',
            );
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('holiday_assignments', 'code')],
            'title' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
            'board_id' => ['nullable', 'integer', 'exists:boards,id'],
            'syllabus_chapter_id' => ['nullable', 'integer', 'exists:syllabus_chapters,id'],
            'worksheet_ids' => ['required', 'array', 'min:1'],
            'worksheet_ids.*' => ['integer', 'exists:worksheets,id'],
            'due_date' => ['required', 'date', 'after_or_equal:today'],
            'student_enrollment_ids' => ['nullable', 'array'],
            'student_enrollment_ids.*' => ['integer', 'exists:student_enrollments,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'send_whatsapp' => ['boolean'],
        ]);

        $enrollmentIds = collect($validated['student_enrollment_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();

        try {
            $result = $this->holidayAssignments->createAndDispatch(
                $request->user(),
                trim($validated['code']),
                $validated['title'] ?? null,
                (int) $validated['grade_level_id'],
                $validated['board_id'] ? (int) $validated['board_id'] : null,
                $validated['syllabus_chapter_id'] ? (int) $validated['syllabus_chapter_id'] : null,
                array_map('intval', $validated['worksheet_ids']),
                $validated['due_date'],
                $enrollmentIds === [] ? null : $enrollmentIds,
                $validated['notes'] ?? null,
                (bool) ($validated['send_whatsapp'] ?? true),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (QueryException $e) {
            Log::error('holiday-assignments.store database error', [
                'message' => $e->getMessage(),
                'code' => $validated['code'] ?? null,
                'user_id' => $request->user()?->id,
            ]);

            return back()->withInput()->with('error', $this->friendlyDatabaseError($e));
        } catch (\Throwable $e) {
            Log::error('holiday-assignments.store failed', [
                'message' => $e->getMessage(),
                'exception' => $e::class,
                'code' => $validated['code'] ?? null,
                'user_id' => $request->user()?->id,
            ]);

            return back()->withInput()->with(
                'error',
                'Could not create the holiday assignment. Check storage/logs/laravel.log on the server for the exact error.',
            );
        }

        $wa = $result['whatsapp'];
        $manualWhatsApp = AssignmentMailer::extractManualWhatsAppRows($wa);
        $msg = "Holiday Assignment {$result['holiday_assignment']->code} created for {$result['assigned_students']} student(s).";

        if (($wa['sent_count'] ?? 0) > 0) {
            $msg .= " WhatsApp sent to {$wa['sent_count']} recipient(s).";
        }

        if ($manualWhatsApp !== []) {
            $msg .= ' '.count($manualWhatsApp).' WhatsApp message(s) ready to copy — use the green bar below.';
        }

        $warnings = [];
        $sendWhatsApp = (bool) ($validated['send_whatsapp'] ?? true);

        if ($sendWhatsApp && ($wa['sent_count'] ?? 0) === 0 && $manualWhatsApp === [] && $result['assigned_students'] > 0) {
            $warnings[] = WhatsAppSender::canAutoSend()
                ? 'No WhatsApp sent — add parent mobiles on student profiles and enable Notify on parent mobile(s).'
                : 'WhatsApp auto-send is off on the server (WHATSAPP_ENABLED=true, WHATSAPP_DRIVER=meta). Copy messages from the green bar when it appears.';
        }

        if ($sendWhatsApp && ($wa['failed_count'] ?? 0) > 0) {
            $warnings[] = "{$wa['failed_count']} WhatsApp recipient(s) had invalid numbers or send errors — check Admin → WhatsApp outbox.";
        }

        $redirect = redirect()
            ->route('admin.holiday-assignments.index')
            ->with('success', $msg);

        if ($warnings !== []) {
            $redirect = $redirect->with('warning', implode(' ', $warnings));
        }

        if ($manualWhatsApp !== []) {
            $redirect = $redirect->with('whatsapp_notifications', $manualWhatsApp);
        }

        return $redirect;
    }

    public function show(HolidayAssignment $holidayAssignment): Response
    {
        $holidayAssignment->load([
            'gradeLevel:id,name',
            'board:id,code',
            'syllabusChapter:id,name',
            'worksheets' => fn ($q) => $q->withCount('questions'),
            'recipients.enrollment.student:id,name',
            'recipients.links.worksheet:id,set_code',
        ]);

        return Inertia::render('Admin/HolidayAssignments/Show', [
            'campaign' => [
                'id' => $holidayAssignment->id,
                'code' => $holidayAssignment->code,
                'title' => $holidayAssignment->title,
                'grade_name' => $holidayAssignment->gradeLevel?->name,
                'board_code' => $holidayAssignment->board?->code,
                'chapter_name' => $holidayAssignment->syllabusChapter?->name,
                'notes' => $holidayAssignment->notes,
                'announced_at' => $holidayAssignment->announced_at?->toIso8601String(),
                'worksheets' => $holidayAssignment->worksheets->map(fn ($ws) => [
                    'set_code' => $ws->set_code,
                    'question_count' => (int) $ws->questions_count,
                ]),
                'recipients' => $holidayAssignment->recipients->map(fn ($recipient) => [
                    'student_name' => $recipient->enrollment?->student?->name,
                    'due_date' => $recipient->due_date?->format('Y-m-d'),
                    'last_reminder_at' => $recipient->last_reminder_at?->toIso8601String(),
                    'items' => $recipient->links->map(fn ($link) => [
                        'set_code' => $link->worksheet?->set_code,
                        'completed_at' => $link->completed_at?->toIso8601String(),
                    ]),
                ]),
            ],
        ]);
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    private function chapterOptions(?int $gradeLevelId, ?int $boardId = null): array
    {
        if (! $gradeLevelId) {
            return [];
        }

        $versionQuery = SyllabusVersion::query()
            ->with('board:id,code')
            ->where('grade_level_id', $gradeLevelId);

        $activeYear = AcademicYear::active();
        if ($activeYear) {
            $versionQuery->where('academic_year_id', $activeYear->id);
        }

        if ($boardId) {
            $versionQuery->where('board_id', $boardId);
        }

        $versions = $versionQuery->get(['id', 'board_id']);
        $versionIds = $versions->pluck('id');
        $boardCodes = $versions->keyBy('id')->map(fn (SyllabusVersion $version) => $version->board?->code);

        if ($versionIds->isEmpty()) {
            return [];
        }

        return SyllabusChapter::query()
            ->whereIn('syllabus_version_id', $versionIds)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'chapter_number', 'syllabus_version_id'])
            ->map(function (SyllabusChapter $ch) use ($boardId, $boardCodes) {
                $boardCode = $boardCodes[$ch->syllabus_version_id] ?? null;
                $label = trim(($ch->chapter_number ? $ch->chapter_number.' — ' : '').$ch->name);
                if (! $boardId && $boardCode) {
                    $label .= ' ('.$boardCode.')';
                }

                return [
                    'id' => $ch->id,
                    'label' => $label,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, board_code: ?string}>
     */
    private function holidayAssignmentSchemaReady(): bool
    {
        return Schema::hasTable('holiday_assignments')
            && Schema::hasTable('holiday_assignment_worksheets')
            && Schema::hasTable('holiday_assignment_recipients')
            && Schema::hasTable('holiday_assignment_links');
    }

    private function friendlyDatabaseError(QueryException $exception): string
    {
        $message = strtolower($exception->getMessage());

        if (! $this->holidayAssignmentSchemaReady()
            || str_contains($message, 'holiday_assignment')
            || str_contains($message, "doesn't exist")) {
            return 'Holiday assignment tables are missing or outdated on this server. Run: php artisan migrate --force';
        }

        if (str_contains($message, 'duplicate') && str_contains($message, 'code')) {
            return 'That HA code is already used. Refresh the page for the next code (e.g. HA-02) and try again.';
        }

        return 'A database error stopped this save. Run php artisan migrate --force if needed, then check storage/logs/laravel.log.';
    }

    /**
     * @return list<array{id: int, name: string, board_code: ?string}>
     */
    private function studentOptions(?int $gradeLevelId, ?int $boardId): array
    {
        $yearId = AcademicYear::active()?->id;
        if (! $yearId || ! $gradeLevelId) {
            return [];
        }

        $query = StudentEnrollment::query()
            ->with(['student:id,name', 'board:id,code'])
            ->where('academic_year_id', $yearId)
            ->where('grade_level_id', $gradeLevelId)
            ->where('status', StudentEnrollment::STATUS_ACTIVE);

        if ($boardId) {
            $query->where('board_id', $boardId);
        }

        return $query
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment) => mb_strtolower($enrollment->student?->name ?? 'zzz'))
            ->values()
            ->map(fn (StudentEnrollment $enrollment) => [
                'id' => $enrollment->id,
                'name' => $enrollment->student?->name ?? 'Student',
                'board_code' => $enrollment->board?->code,
            ])
            ->values()
            ->all();
    }
}