<?php

namespace Tests\Feature\Admin;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\CoachingClass;
use App\Models\CoachingClassTeacher;
use App\Models\GradeLevel;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\EnrollmentSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class StudyPlanWhatsAppSendTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Config::set('whatsapp.enabled', true);
        Config::set('whatsapp.driver', 'log');
        Config::set('whatsapp.channels.study_plan_status', true);
        Config::set('whatsapp.templates.enabled', false);
    }

    public function test_admin_can_send_study_plan_whatsapp_now(): void
    {
        [$admin, $student] = $this->seedCoachingStudent();

        $this->actingAs($admin)
            ->post(route('admin.school-study-plan.send-whatsapp', $student))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_cron_dry_run_lists_students(): void
    {
        $this->seedCoachingStudent();

        $this->artisan('whatsapp:send-study-plan-status', ['--dry-run' => true])
            ->expectsOutputToContain('Would send study-plan WhatsApp')
            ->assertSuccessful();
    }

    /**
     * @return array{0: User, 1: Student}
     */
    private function seedCoachingStudent(): array
    {
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);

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

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $student = Student::query()->create([
            'name' => 'Gate Student',
            'school_name' => 'School',
            'parent2_name' => 'Parent',
            'parent2_mobile' => '9416035195',
            'notify_parent2_mobile' => true,
            'enrollment_source' => EnrollmentSource::COACHING,
            'coaching_class_id' => $class->id,
            'coaching_class_teacher_id' => $teacher->id,
        ]);

        StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        return [$admin, $student];
    }
}
