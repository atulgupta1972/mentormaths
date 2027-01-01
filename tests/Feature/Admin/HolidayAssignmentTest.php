<?php

namespace Tests\Feature\Admin;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\HolidayAssignment;
use App\Models\HolidayAssignmentLink;
use App\Models\HolidayAssignmentRecipient;
use App\Models\SetAssignment;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SyllabusChapter;
use App\Models\SyllabusVersion;
use App\Models\User;
use App\Models\Worksheet;
use App\Services\HolidayAssignmentService;
use App\Support\AssignmentMailer;
use App\Support\PracticeSetScope;
use App\Support\PracticeSetTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HolidayAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_extract_manual_whatsapp_rows_from_send_results(): void
    {
        $rows = AssignmentMailer::extractManualWhatsAppRows([
            'sent_count' => 0,
            'results' => [
                [
                    'sent' => false,
                    'error' => 'manual',
                    'mobile' => '919876543210',
                    'label' => 'Parent 1',
                    'message' => 'Holiday Assignment HA-01',
                ],
                [
                    'sent' => true,
                    'mobile' => '919876543211',
                    'message' => 'Sent',
                ],
            ],
        ]);

        $this->assertCount(1, $rows);
        $this->assertSame('919876543210', $rows[0]['mobile']);
        $this->assertStringContainsString('HA-01', $rows[0]['message']);
    }

    public function test_next_code_starts_at_ha_01_and_increments(): void
    {
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);

        $service = app(HolidayAssignmentService::class);
        $this->assertSame('HA-01', $service->nextCode());

        HolidayAssignment::query()->create([
            'code' => 'HA-01',
            'grade_level_id' => $grade->id,
        ]);

        $this->assertSame('HA-02', $service->nextCode());
    }

    public function test_sync_link_marks_completed_when_assignment_finishes(): void
    {
        [$enrollment, $worksheet] = $this->seedEnrollmentAndWorksheet();
        $assignment = SetAssignment::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'worksheet_id' => $worksheet->id,
            'assigned_at' => now(),
            'due_date' => now()->addWeek(),
            'status' => SetAssignment::STATUS_ASSIGNED,
        ]);

        $holiday = HolidayAssignment::query()->create([
            'code' => 'HA-99',
            'grade_level_id' => $enrollment->grade_level_id,
        ]);

        $recipient = HolidayAssignmentRecipient::query()->create([
            'holiday_assignment_id' => $holiday->id,
            'student_enrollment_id' => $enrollment->id,
            'due_date' => now()->addWeek(),
        ]);

        $link = HolidayAssignmentLink::query()->create([
            'holiday_assignment_recipient_id' => $recipient->id,
            'worksheet_id' => $worksheet->id,
            'set_assignment_id' => $assignment->id,
        ]);

        $assignment->update(['status' => SetAssignment::STATUS_COMPLETED]);
        app(HolidayAssignmentService::class)->syncLinkFromAssignment($assignment->fresh());

        $this->assertNotNull($link->fresh()->completed_at);
    }

    public function test_admin_can_open_holiday_assignments_index(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->get(route('admin.holiday-assignments.index'))
            ->assertOk();
    }

    public function test_worksheets_endpoint_returns_published_sets_for_chapter(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 5', 'sort_order' => 5, 'is_active' => true]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $syllabus = SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'chapter_number' => '4',
            'name' => 'Fractions',
            'sort_order' => 4,
        ]);

        Worksheet::query()->create([
            'title' => 'Chapter test',
            'set_number' => 1,
            'set_code' => 'C5CBSE-CH04-M',
            'tier' => PracticeSetTier::CHAPTER_TEST,
            'scope' => PracticeSetScope::CHAPTER,
            'syllabus_chapter_id' => $chapter->id,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.holiday-assignments.worksheets', [
                'grade_level_id' => $grade->id,
                'syllabus_chapter_id' => $chapter->id,
            ]))
            ->assertOk()
            ->assertJsonPath('worksheets.0.set_code', 'C5CBSE-CH04-M')
            ->assertJsonPath('worksheets.0.category', 'chapter_test');
    }

    public function test_holiday_create_queues_whatsapp_when_parent_notify_is_set(): void
    {
        config([
            'whatsapp.enabled' => false,
            'whatsapp.driver' => 'manual',
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $syllabus = SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'name' => 'Working with Fractions',
            'sort_order' => 1,
        ]);

        $student = Student::query()->create([
            'name' => 'Notify Test',
            'parent2_name' => 'Neeru',
            'parent2_mobile' => '9212689124',
            'notify_parent2_mobile' => true,
            'school_name' => 'School',
        ]);

        StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        $worksheet = Worksheet::query()->create([
            'title' => 'Chapter test',
            'set_number' => 1,
            'set_code' => 'T731',
            'tier' => PracticeSetTier::CHAPTER_TEST,
            'scope' => PracticeSetScope::CHAPTER,
            'syllabus_chapter_id' => $chapter->id,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.holiday-assignments.store'), [
                'code' => 'HA-77',
                'grade_level_id' => $grade->id,
                'board_id' => $board->id,
                'syllabus_chapter_id' => $chapter->id,
                'worksheet_ids' => [$worksheet->id],
                'due_date' => now()->addWeek()->toDateString(),
                'send_whatsapp' => true,
            ])
            ->assertRedirect(route('admin.holiday-assignments.index'))
            ->assertSessionHas('whatsapp_notifications');

        $notifications = session('whatsapp_notifications');
        $this->assertIsArray($notifications);
        $this->assertNotEmpty($notifications);
        $this->assertStringContainsString('9212689124', (string) ($notifications[0]['mobile'] ?? ''));
    }

    public function test_admin_can_create_holiday_assignment_for_whole_class(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 5', 'sort_order' => 5, 'is_active' => true]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $syllabus = SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'chapter_number' => '2',
            'name' => 'Fractions',
            'sort_order' => 2,
        ]);

        $student = Student::query()->create([
            'name' => 'Holiday Pupil',
            'parent1_name' => 'Parent',
            'parent1_mobile' => '9876543210',
            'school_name' => 'School',
        ]);

        StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        $worksheet = Worksheet::query()->create([
            'title' => 'Starter',
            'set_number' => 1,
            'set_code' => 'SF521',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::TOPIC,
            'syllabus_chapter_id' => $chapter->id,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.holiday-assignments.store'), [
                'code' => 'HA-01',
                'grade_level_id' => $grade->id,
                'board_id' => $board->id,
                'syllabus_chapter_id' => $chapter->id,
                'worksheet_ids' => [$worksheet->id],
                'due_date' => now()->addWeek()->toDateString(),
                'send_whatsapp' => false,
            ])
            ->assertRedirect(route('admin.holiday-assignments.index'));

        $this->assertDatabaseHas('holiday_assignments', ['code' => 'HA-01']);
        $this->assertDatabaseHas('set_assignments', [
            'worksheet_id' => $worksheet->id,
        ]);
    }

    public function test_admin_can_create_holiday_assignment_for_selected_students(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 5', 'sort_order' => 5, 'is_active' => true]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $syllabus = SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'name' => 'Fractions',
            'sort_order' => 1,
        ]);

        $student = Student::query()->create([
            'name' => 'Selected Pupil',
            'parent1_name' => 'Parent',
            'parent1_mobile' => '9876543211',
            'school_name' => 'School',
        ]);

        $enrollment = StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        $worksheet = Worksheet::query()->create([
            'title' => 'Starter',
            'set_number' => 1,
            'set_code' => 'SF522',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::CHAPTER,
            'syllabus_chapter_id' => $chapter->id,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.holiday-assignments.store'), [
                'code' => 'HA-03',
                'grade_level_id' => $grade->id,
                'board_id' => $board->id,
                'syllabus_chapter_id' => $chapter->id,
                'worksheet_ids' => [$worksheet->id],
                'student_enrollment_ids' => [$enrollment->id],
                'due_date' => now()->addWeek()->toDateString(),
                'send_whatsapp' => false,
            ])
            ->assertRedirect(route('admin.holiday-assignments.index'));

        $this->assertDatabaseHas('holiday_assignment_recipients', [
            'student_enrollment_id' => $enrollment->id,
        ]);
    }

    public function test_published_worksheets_for_chapter_mark_mmwp_category(): void
    {
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $syllabus = SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'name' => 'Finding The Unknown',
            'sort_order' => 1,
        ]);

        Worksheet::query()->create([
            'title' => 'MMWP',
            'set_number' => 1,
            'set_code' => 'T727M',
            'mmwp_test_number' => 2,
            'tier' => PracticeSetTier::CHAPTER_TEST,
            'scope' => PracticeSetScope::CHAPTER,
            'syllabus_chapter_id' => $chapter->id,
            'notes' => 'mmwp',
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $rows = app(HolidayAssignmentService::class)->publishedWorksheetsForChapter($grade->id, $chapter->id);

        $this->assertCount(1, $rows);
        $this->assertSame('mmwp', $rows[0]['category']);
        $this->assertTrue($rows[0]['is_mmwp']);
        $this->assertSame(2, $rows[0]['mmwp_test_number']);
    }

    /**
     * @return array{0: StudentEnrollment, 1: Worksheet}
     */
    private function seedEnrollmentAndWorksheet(): array
    {
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);

        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);

        $student = Student::query()->create([
            'name' => 'Test Student',
            'parent1_name' => 'Parent',
            'parent1_mobile' => '9876543210',
            'school_name' => 'School',
        ]);

        $enrollment = StudentEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'school_name' => 'School',
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        $worksheet = Worksheet::query()->create([
            'title' => 'Starter set',
            'set_number' => 1,
            'set_code' => 'S711',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::TOPIC,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        return [$enrollment, $worksheet];
    }
}