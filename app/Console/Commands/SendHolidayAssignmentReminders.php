<?php

namespace App\Console\Commands;

use App\Models\HolidayAssignmentRecipient;
use App\Services\HolidayAssignmentWhatsAppService;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Console\Command;

class SendHolidayAssignmentReminders extends Command
{
    protected $signature = 'holiday-assignments:send-reminders {--dry-run : List recipients only}';

    protected $description = 'Send Holiday Assignment WhatsApp reminders (every 12h) to parents when work is pending';

    public function handle(HolidayAssignmentWhatsAppService $whatsApp): int
    {
        if (! config('holiday_assignments.reminders_enabled', true)) {
            $this->warn('Holiday assignment reminders are disabled.');

            return self::SUCCESS;
        }

        if (! WhatsAppSender::canAutoSend()) {
            $this->warn('WhatsApp auto-send is not configured.');

            return self::SUCCESS;
        }

        $cutoff = now()->subHours((int) config('holiday_assignments.reminder_hours', 12));

        $recipients = HolidayAssignmentRecipient::query()
            ->with([
                'enrollment.student',
                'holidayAssignment',
                'links',
            ])
            ->whereHas('links', fn ($q) => $q->whereNull('completed_at'))
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_reminder_at')
                    ->orWhere('last_reminder_at', '<=', $cutoff);
            })
            ->get();

        if ($recipients->isEmpty()) {
            $this->info('No holiday assignment reminders due.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($recipients as $recipient) {
            if ($this->option('dry-run')) {
                $this->line("Would remind: HA {$recipient->holidayAssignment->code} — enrollment #{$recipient->student_enrollment_id}");

                continue;
            }

            $result = $whatsApp->sendReminder($recipient);
            $sent += (int) $result['sent_count'];
            $failed += (int) $result['failed_count'];
            $skipped += (int) $result['skipped_count'];
        }

        $this->info("Holiday assignment reminders: {$sent} sent, {$failed} failed, {$skipped} skipped.");

        return ($failed > 0 && $sent === 0) ? self::FAILURE : self::SUCCESS;
    }
}