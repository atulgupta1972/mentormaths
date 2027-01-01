<?php

namespace App\Support;

use App\Mail\AssignmentAssigned;
use App\Mail\AssignmentCompleted;
use App\Models\SetAttempt;
use App\Models\Student;
use App\Models\User;
use App\Models\Worksheet;
use App\Support\AttemptResultSummary;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AssignmentMailer
{
    /**
     * @return array{sent: bool, email: ?string, error: ?string}
     */
    public static function sendCompleted(SetAttempt $attempt): array
    {
        $attempt->loadMissing('assignment.enrollment.student');
        $student = $attempt->assignment->enrollment->student;

        if (! $student) {
            return ['sent' => false, 'email' => null, 'error' => 'no_student', 'whatsapp' => null];
        }

        $relations = [
            'answers.question.topic.chapter',
            'guidedQuestions.question.topic.chapter',
            'assignment.practiceSet.topic.chapter',
            'assignment.practiceSet.chapter',
            'assignment.practiceSet.questions.topic.chapter',
            'assignment.attempts',
        ];

        $summary = AttemptResultSummary::forAdmin($attempt->fresh($relations));

        try {
            $whatsapp = AttemptCompletionWhatsAppMailer::sendCompleted($student, $summary);
        } catch (\Throwable $e) {
            Log::error('Failed to send completion WhatsApp.', [
                'attempt_id' => $attempt->id,
                'student_id' => $student->id,
                'error' => $e->getMessage(),
            ]);

            $whatsapp = [
                'sent_count' => 0,
                'failed_count' => 1,
                'skipped_count' => 0,
                'results' => [],
                'error' => 'send_failed',
            ];
        }

        $studentEmail = self::resolveStudentEmail($student);
        $adminEmail = RegistrationMailer::resolveAdminNotifyEmail();
        $mentorEmail = AccessCodeMailer::resolveMentorEmail($student);

        if (! $studentEmail && ! $adminEmail && ! $mentorEmail) {
            return ['sent' => false, 'email' => null, 'error' => 'no_email', 'whatsapp' => $whatsapp];
        }

        // Mentor/teacher primary when available; always CC admin; include student when mentor is To.
        if ($mentorEmail) {
            $to = $mentorEmail;
            $ccs = array_values(array_filter([
                $studentEmail && strcasecmp($studentEmail, $mentorEmail) !== 0 ? $studentEmail : null,
                $adminEmail && strcasecmp($adminEmail, $mentorEmail) !== 0 ? $adminEmail : null,
            ]));
        } else {
            $to = $studentEmail ?: $adminEmail;
            $ccs = array_values(array_filter([
                $studentEmail && $adminEmail && strcasecmp($adminEmail, $studentEmail) !== 0
                    ? $adminEmail
                    : null,
            ]));
        }

        if (! $to) {
            return ['sent' => false, 'email' => null, 'error' => 'no_email', 'whatsapp' => $whatsapp];
        }

        try {
            $pending = Mail::to($to);

            if ($ccs !== []) {
                $pending->cc($ccs);
            }

            $pending->send(new AssignmentCompleted($student, $summary));

            return ['sent' => true, 'email' => $to, 'error' => null, 'whatsapp' => $whatsapp];
        } catch (\Throwable $e) {
            Log::error('Failed to send completion email.', [
                'attempt_id' => $attempt->id,
                'student_id' => $student->id,
                'student_email' => $studentEmail,
                'admin_email' => $adminEmail,
                'error' => $e->getMessage(),
            ]);

            return ['sent' => false, 'email' => $to, 'error' => 'send_failed', 'whatsapp' => $whatsapp];
        }
    }

    public static function sendAssigned(
        Student $student,
        Worksheet $worksheet,
        string $dueDate,
        ?string $notes = null,
    ): array {
        return self::sendAssignedMany($student, [$worksheet], $dueDate, $notes);
    }

    /**
     * @param  list<Worksheet>  $worksheets
     * @return array{sent: bool, email: ?string, error: ?string}
     */
    public static function sendAssignedMany(
        Student $student,
        array $worksheets,
        string $dueDate,
        ?string $notes = null,
    ): array {
        if ($worksheets === []) {
            return ['sent' => false, 'email' => null, 'error' => 'no_worksheets'];
        }

        $email = self::resolveStudentEmail($student);

        if (! $email) {
            $whatsapp = AssignmentWhatsAppMailer::sendAssignedMany($student, $worksheets, $dueDate, $notes);

            return [
                'sent' => false,
                'email' => null,
                'error' => 'no_email',
                'whatsapp' => $whatsapp,
            ];
        }

        try {
            $pending = Mail::to($email);

            $ccEmails = self::collectAssignmentCcEmails($student, $email);

            if ($ccEmails !== []) {
                $pending->cc($ccEmails);
            }

            $pending->send(new AssignmentAssigned($student, $worksheets, $dueDate, $notes));

            $viaLog = config('mail.default') === 'log';

            $whatsapp = AssignmentWhatsAppMailer::sendAssignedMany($student, $worksheets, $dueDate, $notes);

            return [
                'sent' => true,
                'email' => $email,
                'error' => null,
                'via_log' => $viaLog,
                'whatsapp' => $whatsapp,
            ];
        } catch (\Throwable $e) {
            Log::error('Failed to send assignment email.', [
                'student_id' => $student->id,
                'email' => $email,
                'worksheet_ids' => collect($worksheets)->pluck('id')->all(),
                'error' => $e->getMessage(),
            ]);

            $whatsapp = AssignmentWhatsAppMailer::sendAssignedMany($student, $worksheets, $dueDate, $notes);

            return [
                'sent' => false,
                'email' => $email,
                'error' => 'send_failed',
                'whatsapp' => $whatsapp,
            ];
        }
    }

    /**
     * @param  list<Student>  $students
     * @return array{sent: int, skipped: int, failed: int}
     */
    public static function sendBulkAssigned(
        array $students,
        Worksheet $worksheet,
        string $dueDate,
        ?string $notes = null,
    ): array {
        $counts = self::emptyBulkCounts();

        foreach ($students as $student) {
            $result = self::sendAssigned($student, $worksheet, $dueDate, $notes);
            self::mergeStudentMailResult($counts, $result);
        }

        return $counts;
    }

    /**
     * @param  array<int, list<Worksheet>>  $worksheetsByStudentId
     * @return array{sent: int, skipped: int, failed: int}
     */
    public static function sendClassMultiAssigned(
        array $worksheetsByStudentId,
        string $dueDate,
        ?string $notes = null,
    ): array {
        $counts = self::emptyBulkCounts();

        foreach ($worksheetsByStudentId as $studentId => $worksheets) {
            if ($worksheets === []) {
                continue;
            }

            $student = Student::query()->find($studentId);

            if (! $student) {
                $counts['skipped']++;

                continue;
            }

            $result = self::sendAssignedMany($student, $worksheets, $dueDate, $notes);
            self::mergeStudentMailResult($counts, $result);
        }

        return $counts;
    }

    /**
     * @return array{sent: int, skipped: int, failed: int, whatsapp_sent: int, whatsapp_failed: int, whatsapp_skipped: int, whatsapp_manual: list<array<string, mixed>>}
     */
    private static function emptyBulkCounts(): array
    {
        return [
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'whatsapp_sent' => 0,
            'whatsapp_failed' => 0,
            'whatsapp_skipped' => 0,
            'whatsapp_manual' => [],
        ];
    }

    /**
     * @param  array{sent: int, skipped: int, failed: int, whatsapp_sent: int, whatsapp_failed: int, whatsapp_skipped: int, whatsapp_manual: list<array<string, mixed>>}  $counts
     * @param  array{sent: bool, email: ?string, error: ?string, whatsapp?: array<string, mixed>}  $result
     */
    private static function mergeStudentMailResult(array &$counts, array $result): void
    {
        if ($result['sent']) {
            $counts['sent']++;
            if (! empty($result['via_log'])) {
                $counts['via_log'] = true;
            }
        } elseif ($result['error'] === 'no_email') {
            $counts['skipped']++;
        } else {
            $counts['failed']++;
        }

        self::mergeWhatsAppBulkResult($counts, $result['whatsapp'] ?? null);
    }

    /**
     * @param  array{sent: int, skipped: int, failed: int, whatsapp_sent: int, whatsapp_failed: int, whatsapp_skipped: int, whatsapp_manual: list<array<string, mixed>>}  $counts
     * @param  array<string, mixed>|null  $whatsapp
     */
    private static function mergeWhatsAppBulkResult(array &$counts, ?array $whatsapp): void
    {
        if (! is_array($whatsapp)) {
            return;
        }

        $counts['whatsapp_sent'] += (int) ($whatsapp['sent_count'] ?? 0);
        $counts['whatsapp_failed'] += (int) ($whatsapp['failed_count'] ?? 0);
        $counts['whatsapp_skipped'] += (int) ($whatsapp['skipped_count'] ?? 0);

        foreach ($whatsapp['results'] ?? [] as $row) {
            if (! is_array($row) || ($row['sent'] ?? false)) {
                continue;
            }

            if (($row['error'] ?? null) !== 'manual') {
                continue;
            }

            $counts['whatsapp_manual'][] = [
                'mobile' => $row['mobile'] ?? '',
                'label' => $row['label'] ?? 'WhatsApp',
                'message' => $row['message'] ?? '',
            ];
        }
    }

    /**
     * @return list<string>
     */
    public static function collectAssignmentCcEmails(Student $student, string $primaryTo): array
    {
        $ccs = [];

        $push = function (?string $address) use (&$ccs, $primaryTo): void {
            if (! self::isDeliverableEmail($address)) {
                return;
            }

            if (strcasecmp($address, $primaryTo) === 0) {
                return;
            }

            foreach ($ccs as $existing) {
                if (strcasecmp($existing, $address) === 0) {
                    return;
                }
            }

            $ccs[] = $address;
        };

        $push(RegistrationMailer::resolveAdminNotifyEmail());
        $push(self::resolveMentorCcEmail($student));

        if ($student->notify_parent1_email) {
            $push($student->parent1_email);
        }

        if ($student->notify_parent2_email) {
            $push($student->parent2_email);
        }

        $student->loadMissing('user');
        $push($student->user?->email);
        $push($student->email);

        return $ccs;
    }

    public static function resolveMentorCcEmail(Student $student): ?string
    {
        $student->loadMissing(['mentorUser', 'coachingClassTeacher']);

        if ($student->mentorUser && self::isDeliverableEmail($student->mentorUser->email)) {
            return $student->mentorUser->email;
        }

        if ($student->coachingClassTeacher) {
            $teacherEmail = $student->coachingClassTeacher->email;
            if (self::isDeliverableEmail($teacherEmail)) {
                return $teacherEmail;
            }

            if ($student->coachingClassTeacher->user_id) {
                $loginEmail = User::query()->whereKey($student->coachingClassTeacher->user_id)->value('email');
                if (self::isDeliverableEmail($loginEmail)) {
                    return $loginEmail;
                }
            }
        }

        return AccessCodeMailer::resolveMentorEmail($student);
    }

    public static function resolveStudentEmail(Student $student): ?string
    {
        if (self::isDeliverableEmail($student->email)) {
            return $student->email;
        }

        $userId = $student->getAttribute('user_id');

        if ($userId === null && $student->exists) {
            $userId = Student::query()->whereKey($student->id)->value('user_id');
        }

        if ($userId) {
            $student->loadMissing('user');

            if ($student->user && self::isDeliverableEmail($student->user->email)) {
                return $student->user->email;
            }

            $loginEmail = User::query()->whereKey($userId)->value('email');

            if (self::isDeliverableEmail($loginEmail)) {
                return $loginEmail;
            }
        }

        return null;
    }

    public static function isDeliverableEmail(?string $email): bool
    {
        if (! filled($email) || ! str_contains($email, '@')) {
            return false;
        }

        return ! str_ends_with(strtolower($email), '@mathsfoundation.local');
    }

    /**
     * @param  array{sent: bool, email: ?string, error: ?string}  $result
     */
    public static function flashSuffixForSingle(array $result, string $studentName): ?string
    {
        $parts = [];

        if ($result['sent']) {
            $to = $result['email'] ?? 'recipient';
            $emailPart = " Email sent to {$to}";

            if (! empty($result['via_log'])) {
                $emailPart .= ' (log mailer only — not delivered; set MAIL_MAILER=smtp in .env).';
            } else {
                $emailPart .= ' (admin and mentor CC\'d when on file).';
            }

            $parts[] = $emailPart;
        } elseif ($result['error'] === 'no_email') {
            $parts[] = " No email sent for {$studentName} — add a contact email on their profile or ensure their login account is linked.";
        } elseif (($result['error'] ?? null) !== null) {
            $parts[] = " Email could not be sent for {$studentName}.";
        }

        $whatsapp = $result['whatsapp'] ?? null;

        if (is_array($whatsapp) && ($whatsapp['sent_count'] ?? 0) > 0) {
            $parts[] = " WhatsApp sent to {$whatsapp['sent_count']} recipient(s).";
        }

        return $parts === [] ? null : implode('', $parts);
    }

    /**
     * Manual-driver WhatsApp rows for the green copy bar (class assign + holiday assign).
     *
     * @param  array<string, mixed>|null  $whatsapp
     * @return list<array{mobile: string, label: string, message: string}>
     */
    public static function extractManualWhatsAppRows(?array $whatsapp): array
    {
        if (! is_array($whatsapp)) {
            return [];
        }

        $rows = [];

        foreach ($whatsapp['results'] ?? [] as $row) {
            if (! is_array($row) || ($row['sent'] ?? false)) {
                continue;
            }

            if (($row['error'] ?? null) !== 'manual') {
                continue;
            }

            $message = trim((string) ($row['message'] ?? ''));

            if ($message === '') {
                continue;
            }

            $rows[] = [
                'mobile' => (string) ($row['mobile'] ?? $row['to'] ?? ''),
                'label' => (string) ($row['label'] ?? 'WhatsApp'),
                'message' => $message,
            ];
        }

        return $rows;
    }

    /**
     * @param  array{sent: int, skipped: int, failed: int, whatsapp_sent?: int, whatsapp_failed?: int, whatsapp_skipped?: int, whatsapp_manual?: list<array<string, mixed>>}  $counts
     */
    public static function flashSuffixForBulk(array $counts): ?string
    {
        $whatsappSent = (int) ($counts['whatsapp_sent'] ?? 0);
        $whatsappManual = count($counts['whatsapp_manual'] ?? []);

        if ($counts['sent'] === 0 && $counts['skipped'] === 0 && $counts['failed'] === 0
            && $whatsappSent === 0 && $whatsappManual === 0 && ($counts['whatsapp_failed'] ?? 0) === 0) {
            return null;
        }

        $parts = [];

        if ($counts['sent'] > 0) {
            $parts[] = "{$counts['sent']} email".($counts['sent'] === 1 ? '' : 's').' sent';
        }

        if ($whatsappSent > 0) {
            $parts[] = "{$whatsappSent} WhatsApp sent";
        }

        if ($whatsappManual > 0) {
            $parts[] = "{$whatsappManual} WhatsApp ready to send (use the green bar below)";
        }

        if ($counts['skipped'] > 0) {
            $parts[] = "{$counts['skipped']} skipped (no deliverable email on file)";
        }

        if (($counts['whatsapp_failed'] ?? 0) > 0) {
            $parts[] = "{$counts['whatsapp_failed']} WhatsApp failed";
        }

        if ($counts['failed'] > 0) {
            $parts[] = "{$counts['failed']} email failed";
        }

        return ' '.implode('; ', $parts).'.';
    }
}
