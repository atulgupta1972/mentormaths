<?php

namespace Tests\Feature\Student;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\StudentLearningBlocker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ParentContactGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Config::set('exam_gates.parent_contact_required', true);
        Config::set('exam_gates.first_term_marks_required', false);
        Config::set('exam_gates.chapter_terms_required', false);
    }

    public function test_student_without_parent_mobile_is_sent_to_parent_contact_page(): void
    {
        $user = $this->makeStudentUser(parentMobile: null);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('student.parent-contact.show'))
            ->assertSessionHas(StudentLearningBlocker::PROMPT_FLASH, true);

        $this->actingAs($user)
            ->get(route('student.parent-contact.show'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/ParentContact')
                ->where('hasParentMobile', false)
                ->where('introSent', false)
                ->where('learningBlocker.key', 'parent_contact'));
    }

    public function test_saving_parent_and_confirming_whatsapp_unlocks_dashboard(): void
    {
        $user = $this->makeStudentUser(parentMobile: null);
        $student = $user->student;

        $this->actingAs($user)
            ->post(route('student.parent-contact.store'), [
                'parent_name' => 'Lokesh Mittal',
                'parent_mobile' => '9416035195',
            ])
            ->assertRedirect(route('student.parent-contact.show'));

        $student->refresh();
        $this->assertSame('Lokesh Mittal', $student->parent1_name);
        $this->assertSame('9416035195', $student->parent1_mobile);
        $this->assertTrue((bool) $student->notify_parent1_mobile);
        $this->assertNull($student->parent_whatsapp_intro_sent_at);

        $this->actingAs($user)
            ->post(route('student.parent-contact.confirm'))
            ->assertRedirect(route('dashboard'));

        $student->refresh();
        $this->assertNotNull($student->parent_whatsapp_intro_sent_at);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_confirm_without_parent_mobile_is_rejected(): void
    {
        $user = $this->makeStudentUser(parentMobile: null);

        $this->actingAs($user)
            ->post(route('student.parent-contact.confirm'))
            ->assertRedirect(route('student.parent-contact.show'));

        $this->assertNull($user->student->fresh()->parent_whatsapp_intro_sent_at);
    }

    public function test_existing_parent_with_intro_timestamp_is_not_blocked(): void
    {
        $user = $this->makeStudentUser(parentMobile: '9876543210', introSent: true);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk();
    }

    private function makeStudentUser(?string $parentMobile, bool $introSent = false): User
    {
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);

        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Gate Student',
            'parent1_name' => $parentMobile ? 'Parent' : null,
            'parent1_mobile' => $parentMobile,
            'notify_parent1_mobile' => (bool) $parentMobile,
            'school_name' => 'School',
            'parent_whatsapp_intro_sent_at' => $introSent ? now() : null,
        ]);

        StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        return $user->fresh(['student']);
    }
}
