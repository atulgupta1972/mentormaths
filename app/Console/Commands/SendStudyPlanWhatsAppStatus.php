<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\StudentEnrollment;
use App\Services\StudyPlanWhatsAppReportService;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Console\Command;

class SendStudyPlanWhatsAppStatus extends Command
{
    protected $signature = 'whatsapp:send-study-plan-status
                            {--dry-run : Show what would be sent without sending}
                            {--force : Send even when no chapters are marked studied / under study}';

    protected $description = 'Send study-plan performance (text + PDF) via WhatsApp to notify parents and mentor';

    public function handle(StudyPlanWhatsAppReportService $reportService): int
    {
        if (! config('whatsapp.schedule.study_plan_status_enabled', true)) {
            $this->warn('Study-plan WhatsApp status is disabled (WHATSAPP_STUDY_PLAN_STATUS_ENABLED=false).');

            return self::SUCCESS;
        }

        if (! WhatsAppSender::canAutoSend() && ! $this->option('dry-run')) {
            $this->error('WhatsApp auto-send is not configured.');

            return self::FAILURE;
        }

        if (! WhatsAppSender::channelEnabled('study_plan_status')) {
            $this->warn('Study-plan WhatsApp channel is disabled (WHATSAPP_STUDY_PLAN_STATUS=false).');

            return self::SUCCESS;
        }

        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            $this->error('No active academic year.');

            return self::FAILURE;
        }

        $enrollments = StudentEnrollment::query()
            ->with(['student', 'gradeLevel:id,name'])
            ->where('academic_year_id', $activeYear->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->get();

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;

            if (! $student) {
                $skipped++;

                continue;
            }

            if ($this->option('dry-run')) {
                $this->line(sprintf(
                    'Would send study-plan WhatsApp (text + PDF) for %s (%s)',
                    $student->name,
                    $enrollment->gradeLevel?->name ?? 'class?',
                ));

                continue;
            }

            $result = $reportService->sendForEnrollment(
                $enrollment,
                (bool) $this->option('force'),
            );

            if (($result['error'] ?? null) === 'no_study_plan' || ($result['error'] ?? null) === 'no_recipients') {
                $skipped++;

                continue;
            }

            if ($result['sent_count'] > 0) {
                $sent += $result['sent_count'];
                $pdfNote = ($result['pdf_attached'] ?? false) ? ' + PDF' : '';
                $this->info("WhatsApp sent for {$student->name} ({$result['sent_count']} recipient(s){$pdfNote})");
            } elseif ($result['skipped_count'] > 0) {
                $skipped++;
            }

            if ($result['failed_count'] > 0) {
                $failed += $result['failed_count'];
                $this->warn("WhatsApp failed for {$student->name} ({$result['failed_count']} recipient(s))");
            }
        }

        $this->info("Study-plan WhatsApp status: {$sent} sent, {$skipped} skipped, {$failed} failed.");

        return self::SUCCESS;
    }
}
