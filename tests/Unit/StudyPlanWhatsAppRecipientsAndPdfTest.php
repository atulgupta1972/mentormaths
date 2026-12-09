<?php

namespace Tests\Unit;

use App\Models\CoachingClass;
use App\Models\CoachingClassTeacher;
use App\Models\Student;
use App\Services\StudentProgressWhatsAppService;
use App\Services\StudyPlanPerformancePdfService;
use App\Support\EnrollmentSource;
use App\Support\WhatsApp\WhatsAppTemplateBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyPlanWhatsAppRecipientsAndPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_study_plan_recipients_include_mentor_and_parents_without_duplicates(): void
    {
        $class = CoachingClass::query()->create([
            'name' => 'Bright',
            'city' => 'Delhi',
            'is_active' => true,
        ]);
        $teacher = CoachingClassTeacher::query()->create([
            'coaching_class_id' => $class->id,
            'name' => 'ATUL GUPTA',
            'mobile' => '8826962333',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $student = Student::query()->create([
            'name' => 'arainna mittal',
            'school_name' => 'DPS',
            'student_mobile' => '9205360795',
            'notify_student_mobile' => true,
            'parent1_name' => null,
            'parent1_mobile' => null,
            'notify_parent1_mobile' => false,
            'parent2_name' => 'Lokesh Mittal',
            'parent2_mobile' => '9416035195',
            'notify_parent2_mobile' => true,
            'enrollment_source' => EnrollmentSource::COACHING,
            'coaching_class_id' => $class->id,
            'coaching_class_teacher_id' => $teacher->id,
        ]);

        $recipients = app(StudentProgressWhatsAppService::class)->studyPlanRecipients($student);
        $mobiles = collect($recipients)->pluck('mobile')->all();

        $this->assertCount(2, $recipients);
        $this->assertContains('8826962333', $mobiles);
        $this->assertContains('9416035195', $mobiles);
        $this->assertFalse(collect($recipients)->contains(fn ($r) => ($r['key'] ?? '') === 'student'));
    }

    public function test_study_plan_recipients_dedupe_when_parent_matches_mentor(): void
    {
        $class = CoachingClass::query()->create([
            'name' => 'Bright',
            'city' => 'Delhi',
            'is_active' => true,
        ]);
        $teacher = CoachingClassTeacher::query()->create([
            'coaching_class_id' => $class->id,
            'name' => 'ATUL GUPTA',
            'mobile' => '8826962333',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $student = Student::query()->create([
            'name' => 'Same Number',
            'school_name' => 'DPS',
            'parent1_name' => 'ATUL GUPTA',
            'parent1_mobile' => '918826962333',
            'notify_parent1_mobile' => true,
            'enrollment_source' => EnrollmentSource::COACHING,
            'coaching_class_id' => $class->id,
            'coaching_class_teacher_id' => $teacher->id,
        ]);

        $recipients = app(StudentProgressWhatsAppService::class)->studyPlanRecipients($student);

        $this->assertCount(1, $recipients);
        $this->assertSame('mentor', $recipients[0]['key']);
    }

    public function test_study_plan_pdf_renders_non_empty_bytes(): void
    {
        $pdf = app(StudyPlanPerformancePdfService::class)->render([
            'student_name' => 'Vishvesh',
            'class_name' => 'Class 7',
            'as_of_label' => '8 Dec 2026',
            'study_plan' => [
                'total' => 100,
                'done' => 40,
                'correct' => 36,
                'completion_pct' => 40,
                'score_pct' => 90,
                'scored_count' => 36,
                'revision_total' => 20,
                'revision_done' => 5,
                'revision_correct' => 5,
                'revision_completion_pct' => 25,
                'revision_score_pct' => 100,
                'revision_scored_count' => 5,
                'open_wrongs' => 2,
                'chapter_count' => 1,
                'chapter_labels' => ['Ch 6'],
            ],
            'chapter_rows' => [[
                'chapter_number' => 'Ch 6',
                'name' => 'Number Play',
                'topics' => 'Parity',
                'completion_label' => '18% 13/72',
                'score_label' => '100% 13/13',
                'revision_completion_label' => '0% 0/10',
                'revision_score_label' => '— 0/0',
                'concept_label' => 'Not done',
                'studied_label' => 'Studied',
                'term_label' => '2nd',
            ]],
        ]);

        $this->assertNotSame('', $pdf);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_study_plan_template_includes_document_header_when_media_id_present(): void
    {
        $template = WhatsAppTemplateBuilder::forStudyPlanStatus(
            ['A', 'B', 'C', 'D', 'E', 'https://example.com'],
            'media-123',
            'study-plan.pdf',
        );

        $this->assertSame('mentor_maths_study_plan', $template['name']);
        $this->assertSame('header', $template['components'][0]['type']);
        $this->assertSame('document', $template['components'][0]['parameters'][0]['type']);
        $this->assertSame('media-123', $template['components'][0]['parameters'][0]['document']['id']);
        $this->assertSame('body', $template['components'][1]['type']);
        $this->assertCount(6, $template['components'][1]['parameters']);
    }
}
