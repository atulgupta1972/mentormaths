<?php

namespace App\Support;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\StudyPlanWhatsAppReportService;

class StudentStudyPlanWhatsAppMailer
{
    /**
     * @param  array<string, mixed>  $summary  Unused when enrollment is provided; kept for backward compatibility.
     * @return array{sent_count: int, failed_count: int, skipped_count: int, results: list<array<string, mixed>>, error: ?string, pdf_attached?: bool}
     */
    public static function send(Student $student, array $summary = [], bool $force = false, ?User $actor = null): array
    {
        $enrollment = $student->currentEnrollment();

        if (! $enrollment instanceof StudentEnrollment) {
            return [
                'sent_count' => 0,
                'failed_count' => 0,
                'skipped_count' => 0,
                'results' => [],
                'error' => 'no_enrollment',
                'pdf_attached' => false,
            ];
        }

        return app(StudyPlanWhatsAppReportService::class)->sendForEnrollment($enrollment, $force, $actor);
    }
}
