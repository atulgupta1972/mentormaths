<?php

namespace App\Services;

use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class StudyPlanWhatsAppReportService
{
    public function __construct(
        private ClassCoverageService $coverageService,
        private StudentProgressSummaryService $summaryService,
        private StudentProgressWhatsAppService $whatsAppService,
        private StudyPlanPerformancePdfService $pdfService,
    ) {}

    /**
     * Build summary + PDF and send to notify parents + mentor.
     *
     * @return array{
     *     sent_count: int,
     *     failed_count: int,
     *     skipped_count: int,
     *     results: list<array<string, mixed>>,
     *     error: ?string,
     *     pdf_attached: bool
     * }
     */
    public function sendForEnrollment(StudentEnrollment $enrollment, bool $force = false, ?User $actor = null): array
    {
        $enrollment->loadMissing(['student', 'gradeLevel:id,name']);
        $student = $enrollment->student;

        if (! $student) {
            return $this->emptyResult('no_student');
        }

        if (! WhatsAppSender::channelEnabled('study_plan_status')) {
            return $this->emptyResult('channel_disabled');
        }

        $asOf = now();
        $performance = $this->coverageService->studyPlanPerformance($enrollment);

        if ($performance === null && ! $force) {
            return $this->emptyResult('no_study_plan');
        }

        $balance = $this->summaryService->buildBalanceReminder($enrollment, $asOf->copy()->endOfDay());

        $summary = [
            'student_name' => $student->name,
            'class_name' => $enrollment->gradeLevel?->name,
            'as_of_label' => $asOf->timezone(config('app.timezone', 'Asia/Kolkata'))->format('d M Y'),
            'dashboard_url' => route('dashboard'),
            'study_plan' => $performance ?? [
                'total' => 0,
                'done' => 0,
                'correct' => 0,
                'completion_pct' => null,
                'score_pct' => null,
                'scored_count' => 0,
                'revision_total' => 0,
                'revision_done' => 0,
                'revision_correct' => 0,
                'revision_completion_pct' => null,
                'revision_score_pct' => null,
                'revision_scored_count' => 0,
                'correction_done' => 0,
                'correction_pending' => 0,
                'open_wrongs' => 0,
                'chapter_count' => 0,
                'chapter_labels' => [],
            ],
            'chapter_rows' => $this->pdfService->chapterRowsForEnrollment($enrollment),
            'pending_count' => (int) ($balance['stats']['pending_count'] ?? 0),
            'overdue_count' => (int) ($balance['stats']['overdue_count'] ?? 0),
        ];

        $notifications = $this->whatsAppService->notificationsForStudyPlanStatus($student, $summary);

        if ($notifications === []) {
            return $this->emptyResult('no_recipients');
        }

        $tmpPath = null;
        $mediaId = null;
        $filename = $this->pdfService->filename($student, $summary);
        $pdfAttached = false;

        try {
            $pdfBytes = $this->pdfService->render($summary);
            $tmpPath = storage_path('app/tmp/'.Str::uuid().'-'.$filename);
            File::ensureDirectoryExists(dirname($tmpPath));
            File::put($tmpPath, $pdfBytes);

            if (WhatsAppSender::canAutoSend()) {
                $upload = WhatsAppSender::driver()->uploadMedia($tmpPath, 'application/pdf', $filename);
                if ($upload['ok'] && filled($upload['media_id'] ?? null)) {
                    $mediaId = $upload['media_id'];
                    $pdfAttached = true;
                }
            }

            if ($mediaId) {
                $notifications = array_map(function (array $notification) use ($mediaId, $filename) {
                    $notification['document_media_id'] = $mediaId;
                    $notification['document_filename'] = $filename;

                    return $notification;
                }, $notifications);
            }

            $result = WhatsAppSender::sendNotifications('study_plan_status', $notifications);
            $result['error'] = null;
            $result['pdf_attached'] = $pdfAttached;

            return $result;
        } finally {
            if ($tmpPath && File::exists($tmpPath)) {
                File::delete($tmpPath);
            }
        }
    }

    /**
     * @return array{sent_count: int, failed_count: int, skipped_count: int, results: list<array<string, mixed>>, error: ?string, pdf_attached: bool}
     */
    private function emptyResult(?string $error): array
    {
        return [
            'sent_count' => 0,
            'failed_count' => 0,
            'skipped_count' => 0,
            'results' => [],
            'error' => $error,
            'pdf_attached' => false,
        ];
    }
}
