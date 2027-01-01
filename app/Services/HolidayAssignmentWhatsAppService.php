<?php

namespace App\Services;

use App\Models\HolidayAssignment;
use App\Models\HolidayAssignmentRecipient;
use App\Models\Student;
use App\Models\Worksheet;
use App\Support\WhatsApp\WhatsAppSender;
use Carbon\Carbon;

class HolidayAssignmentWhatsAppService
{
    public function __construct(
        private StudentNotificationContactService $contacts,
    ) {}

    /**
     * @param  list<Worksheet>  $worksheets
     * @return array{sent_count: int, failed_count: int, skipped_count: int, results: list<array<string, mixed>>}
     */
    public function sendAnnounce(
        HolidayAssignment $holiday,
        Student $student,
        array $worksheets,
        string $dueDate,
        ?string $notes,
    ): array {
        foreach ($worksheets as $worksheet) {
            $worksheet->loadMissing(['chapter:id,name', 'topic:id,name,syllabus_chapter_id']);
        }

        $message = $this->buildAnnounceMessage($holiday, $student, $worksheets, $dueDate, $notes);
        $recipients = $this->contacts->recipientsForAssignment($student);

        if ($recipients === []) {
            return ['sent_count' => 0, 'failed_count' => 0, 'skipped_count' => 1, 'results' => []];
        }

        $notifications = array_map(fn (array $recipient) => [
            'mobile' => $recipient['mobile'],
            'label' => $recipient['label'],
            'message' => $message,
            'student_id' => $student->id,
            'dashboard_url' => route('dashboard'),
        ], $recipients);

        return WhatsAppSender::sendNotifications('assignment_assigned', $notifications);
    }

    /**
     * @return array{sent_count: int, failed_count: int, skipped_count: int}
     */
    public function sendReminder(HolidayAssignmentRecipient $recipient): array
    {
        $recipient->loadMissing([
            'enrollment.student',
            'holidayAssignment.syllabusChapter',
            'holidayAssignment.gradeLevel',
            'links.worksheet',
        ]);

        $student = $recipient->enrollment?->student;
        if (! $student) {
            return ['sent_count' => 0, 'failed_count' => 0, 'skipped_count' => 1];
        }

        $message = $this->buildReminderMessage($recipient);
        $contacts = $this->contacts->recipientsForAssignment($student);

        if ($contacts === []) {
            return ['sent_count' => 0, 'failed_count' => 0, 'skipped_count' => 1];
        }

        $notifications = array_map(fn (array $row) => [
            'mobile' => $row['mobile'],
            'label' => $row['label'],
            'message' => $message,
            'student_id' => $student->id,
            'dashboard_url' => route('dashboard'),
        ], $contacts);

        $result = WhatsAppSender::sendNotifications('pending_work', $notifications);
        $recipient->update(['last_reminder_at' => now()]);

        return [
            'sent_count' => (int) ($result['sent_count'] ?? 0),
            'failed_count' => (int) ($result['failed_count'] ?? 0),
            'skipped_count' => (int) ($result['skipped_count'] ?? 0),
        ];
    }

    /**
     * @param  list<Worksheet>  $worksheets
     */
    public function buildAnnounceMessage(
        HolidayAssignment $holiday,
        Student $student,
        array $worksheets,
        string $dueDate,
        ?string $notes,
    ): string {
        $dueLabel = Carbon::parse($dueDate)->format('d M Y');
        $chapter = $holiday->syllabusChapter?->name;
        $class = trim(implode(' · ', array_filter([
            $holiday->gradeLevel?->name,
            $holiday->board?->code,
        ])));

        $lines = [
            'Hello, this is Mentor Maths.',
            '',
            "Holiday Assignment {$holiday->code} for {$student->name}",
        ];

        if ($class) {
            $lines[] = "Class: {$class}";
        }

        if ($chapter) {
            $lines[] = "Chapter: {$chapter}";
        }

        $lines[] = '';
        $lines[] = 'Please complete:';

        foreach ($worksheets as $worksheet) {
            $kind = $worksheet->isChapterScope() ? 'Test' : ($worksheet->isMmwp() ? 'Word problem' : 'Practice');
            $lines[] = "• {$worksheet->set_code} — {$kind} ({$worksheet->scopeLabel()})";
        }

        $lines[] = '';
        $lines[] = "Target date: {$dueLabel}";

        if (filled($notes)) {
            $lines[] = '';
            $lines[] = "Note: {$notes}";
        }

        $lines[] = '';
        $lines[] = 'Student dashboard:';
        $lines[] = route('dashboard');
        $lines[] = '';
        $lines[] = 'Reminders will be sent every 12 hours until work is finished.';
        $lines[] = 'Thank you.';

        return implode("\n", $lines);
    }

    public function buildReminderMessage(HolidayAssignmentRecipient $recipient): string
    {
        $holiday = $recipient->holidayAssignment;
        $student = $recipient->enrollment->student;
        $dueLabel = $recipient->due_date?->format('d M Y') ?? '—';
        $chapter = $holiday->syllabusChapter?->name;

        $lines = [
            'Hello, this is Mentor Maths.',
            '',
            "Reminder — Holiday Assignment {$holiday->code} ({$student->name})",
        ];

        if ($chapter) {
            $lines[] = "Chapter: {$chapter}";
        }

        $lines[] = '';
        $lines[] = 'Status:';

        $code = $holiday->code;

        foreach ($recipient->links as $link) {
            $ws = $link->worksheet;
            $label = $ws?->set_code ?? 'Set';

            if ($link->completed_at) {
                $lines[] = "✓ {$code} — {$label} — done on ".$link->completed_at->format('d M Y');
            } else {
                $lines[] = "○ {$code} — {$label} — pending (due {$dueLabel})";
            }
        }

        $lines[] = '';
        $lines[] = 'Please finish pending work:';
        $lines[] = route('dashboard');
        $lines[] = '';
        $lines[] = 'Thank you.';

        return implode("\n", $lines);
    }
}