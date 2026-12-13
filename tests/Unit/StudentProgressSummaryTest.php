<?php

namespace Tests\Unit;

use App\Mail\StudentProgressSummary;
use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\SetAssignment;
use App\Models\SetAttempt;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Worksheet;
use App\Services\StudentProgressSummaryService;
use App\Services\StudentProgressWhatsAppService;
use App\Support\PracticeSetScope;
use App\Support\PracticeSetTier;
use App\Support\StudentProgressMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StudentProgressSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_groups_completed_pending_and_review_items(): void
    {
        [$enrollment, $completedAssignment, $pendingAssignment] = $this->seedAssignments();

        SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(30),
            'score' => 1,
            'max_score' => 1,
            'time_seconds' => 120,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now());

        $this->assertSame(1, $summary['stats']['completed_count']);
        $this->assertSame(1, $summary['stats']['pending_count']);
        $this->assertSame('S901', $summary['completed'][0]['set_code']);
        $this->assertSame('S902', $summary['pending'][0]['set_code']);
    }

    public function test_completed_sets_are_ordered_by_submission_date_asc(): void
    {
        [$enrollment, $firstAssignment, $secondAssignment] = $this->seedAssignments();

        $laterWorksheet = Worksheet::query()->create([
            'title' => 'Later set',
            'set_number' => 3,
            'set_code' => 'S903',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::TOPIC,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $laterAssignment = SetAssignment::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'worksheet_id' => $laterWorksheet->id,
            'assigned_at' => now()->subDays(3),
            'due_date' => now()->addWeek(),
            'status' => SetAssignment::STATUS_COMPLETED,
        ]);

        SetAttempt::query()->create([
            'set_assignment_id' => $firstAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDays(2),
            'completed_at' => now()->subDays(2)->setTime(10, 0),
            'score' => 8,
            'max_score' => 10,
            'time_seconds' => 120,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        SetAttempt::query()->create([
            'set_assignment_id' => $laterAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay()->setTime(15, 0),
            'score' => 9,
            'max_score' => 10,
            'time_seconds' => 130,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now());

        $this->assertSame(2, $summary['stats']['completed_count']);
        $this->assertSame(['S901', 'S903'], array_column($summary['completed'], 'set_code'));
        $this->assertArrayHasKey('completed_by_chapter', $summary);
        $this->assertSame(1, $summary['stats']['pending_count']);
        $this->assertSame('S902', $summary['pending'][0]['set_code']);
    }

    public function test_summary_includes_chapter_and_date_performance_charts(): void
    {
        [$enrollment, $completedAssignment] = $this->seedAssignments();

        SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(30),
            'score' => 8,
            'max_score' => 10,
            'time_seconds' => 120,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now());

        $this->assertNotEmpty($summary['chapter_performance']);
        $this->assertNotEmpty($summary['date_performance']);
        $this->assertStringStartsWith('data:image/png;base64,', $summary['charts']['chapter_bar_chart']);
        $this->assertStringStartsWith('data:image/png;base64,', $summary['charts']['date_line_chart']);
    }

    public function test_whatsapp_message_includes_completed_and_pending_lines(): void
    {
        [$enrollment, $completedAssignment] = $this->seedAssignments();

        SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(30),
            'score' => 1,
            'max_score' => 1,
            'time_seconds' => 120,
            'active_seconds' => 900,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $summary = app(StudentProgressSummaryService::class)->build(
            $enrollment,
            now(),
            now()->subDays(6),
            'Please finish overdue work this week.',
        );
        $student = $enrollment->student;

        $student->update([
            'parent1_mobile' => '9876543210',
            'notify_parent1_mobile' => true,
        ]);

        $message = app(StudentProgressWhatsAppService::class)->buildMessage($summary);

        $this->assertStringContainsString('Progress summary for Test Student', $message);
        $this->assertStringContainsString('Period:', $message);
        $this->assertStringContainsString('Time spent: 15 min', $message);
        $this->assertStringContainsString('Days logged in:', $message);
        $this->assertStringContainsString('Mentor remark:', $message);
        $this->assertStringContainsString('Please finish overdue work this week.', $message);
        $this->assertStringContainsString('Completed in period (1):', $message);
        $this->assertStringContainsString('100% (1/1)', $message);
        $this->assertStringContainsString('Overall score: 100% (1/1)', $message);
        $this->assertStringContainsString('Set · Type · Topic · Score · Review', $message);
        $this->assertStringContainsString('Pending (1):', $message);
        $this->assertStringContainsString('S902', $message);
    }

    public function test_period_range_shows_only_work_completed_in_those_days(): void
    {
        [$enrollment, $firstAssignment, $secondAssignment] = $this->seedAssignments();

        SetAttempt::query()->create([
            'set_assignment_id' => $firstAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDays(20),
            'completed_at' => now()->subDays(20)->setTime(10, 0),
            'score' => 8,
            'max_score' => 10,
            'time_seconds' => 120,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        SetAttempt::query()->create([
            'set_assignment_id' => $secondAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay()->setTime(15, 0),
            'score' => 9,
            'max_score' => 10,
            'time_seconds' => 130,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        // Mark second as completed assignment status for consistency.
        $secondAssignment->update(['status' => SetAssignment::STATUS_COMPLETED]);

        $summary = app(StudentProgressSummaryService::class)->build(
            $enrollment,
            now(),
            now()->subDays(6),
        );

        $this->assertTrue($summary['period_filtered']);
        $this->assertSame(1, $summary['stats']['completed_count']);
        $this->assertSame(['S902'], array_column($summary['completed'], 'set_code'));
        $this->assertNotEmpty($summary['completed_by_date']);
        $this->assertSame(
            substr(now()->subDay()->toDateString(), 0, 10),
            $summary['completed_by_date'][0]['date'],
        );
    }

    public function test_review_items_include_question_text_for_failed_questions(): void
    {
        [$enrollment, $completedAssignment] = $this->seedAssignments();

        $topicId = null;
        $worksheet = $completedAssignment->practiceSet;
        $worksheet->update(['syllabus_topic_id' => null]);

        // Attach a real question with a wrong answer so review drill-down has text.
        $year = AcademicYear::query()->first();
        $board = Board::query()->first();
        $grade = GradeLevel::query()->first();
        $subject = Subject::query()->first();
        $syllabus = \App\Models\SyllabusVersion::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'board_id' => $board->id,
            'subject_id' => $subject->id,
        ]);
        $chapter = \App\Models\SyllabusChapter::query()->create([
            'syllabus_version_id' => $syllabus->id,
            'name' => 'Integers',
            'chapter_number' => 1,
            'sort_order' => 1,
        ]);
        $topic = \App\Models\SyllabusTopic::query()->create([
            'syllabus_chapter_id' => $chapter->id,
            'name' => 'Addition',
            'sort_order' => 1,
        ]);
        $worksheet->update(['syllabus_topic_id' => $topic->id]);

        $question = \App\Models\Question::query()->create([
            'syllabus_topic_id' => $topic->id,
            'question_text' => 'What is (-3)+5?',
            'type' => \App\Models\Question::TYPE_MCQ,
            'source' => \App\Models\Question::SOURCE_AI,
            'bank_purpose' => \App\Support\QuestionBankPurpose::PRACTICE_SET,
        ]);
        $wrong = \App\Models\QuestionOption::query()->create([
            'question_id' => $question->id,
            'option_text' => '-8',
            'is_correct' => false,
            'sort_order' => 1,
        ]);
        \App\Models\QuestionOption::query()->create([
            'question_id' => $question->id,
            'option_text' => '2',
            'is_correct' => true,
            'sort_order' => 2,
        ]);
        $worksheet->questions()->attach($question->id, ['sort_order' => 1]);

        $attempt = SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(30),
            'score' => 0,
            'max_score' => 1,
            'time_seconds' => 120,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        \App\Models\SetAttemptAnswer::query()->create([
            'set_attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'question_option_id' => $wrong->id,
            'is_correct' => false,
        ]);

        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now());
        $items = $summary['completed'][0]['review_items'];

        $this->assertNotEmpty($items);
        $this->assertSame('What is (-3)+5?', $items[0]['question_text']);
        $this->assertStringContainsString('2', (string) $items[0]['correct_answer']);
        $this->assertStringContainsString('-8', (string) $items[0]['student_answer']);
    }

    public function test_engagement_counts_login_days_and_time_spent_in_range(): void
    {
        [$enrollment, $completedAssignment] = $this->seedAssignments();
        $user = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_STUDENT]);
        $enrollment->student->update(['user_id' => $user->id]);

        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->subDays(2)->toDateString(),
        ]);
        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->subDay()->toDateString(),
        ]);

        SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDays(2)->setTime(10, 0),
            'completed_at' => now()->subDays(2)->setTime(10, 30),
            'score' => 1,
            'max_score' => 1,
            'active_seconds' => 1800,
            'time_seconds' => 1800,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $from = now()->subDays(3)->startOfDay();
        $to = now()->endOfDay();
        $summary = app(StudentProgressSummaryService::class)->build($enrollment, $to, $from);

        $this->assertSame(4, $summary['engagement']['total_days']);
        $this->assertSame(2, $summary['engagement']['days_logged_in']);
        $this->assertSame(2, $summary['engagement']['days_not_logged_in']);
        $this->assertSame(1800, $summary['engagement']['time_spent_seconds']);
        $this->assertSame('30 min', $summary['engagement']['time_spent_label']);
    }

    public function test_login_activity_shows_work_left_open_during_login(): void
    {
        [$enrollment, $completedAssignment, $pendingAssignment] = $this->seedAssignments();
        $user = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_STUDENT]);
        $enrollment->student->update(['user_id' => $user->id]);

        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->subDays(2)->toDateString(),
        ]);
        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->subDay()->toDateString(),
        ]);
        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->toDateString(),
        ]);

        SetAttempt::query()->create([
            'set_assignment_id' => $completedAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDays(2)->setTime(10, 0),
            'completed_at' => now()->subDays(2)->setTime(10, 10),
            'score' => 1,
            'max_score' => 1,
            'active_seconds' => 600,
            'time_seconds' => 600,
            'status' => SetAttempt::STATUS_SUBMITTED,
            'submission_timing' => SetAttempt::TIMING_ON_TIME,
        ]);

        $open = SetAttempt::query()->create([
            'set_assignment_id' => $pendingAssignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now()->subDays(10)->setTime(9, 0),
            'active_seconds' => 5400,
            'time_seconds' => 5400,
            'status' => SetAttempt::STATUS_IN_PROGRESS,
        ]);
        SetAttempt::query()->whereKey($open->id)->update([
            'updated_at' => now()->subDay()->setTime(16, 0),
        ]);

        $from = now()->subDays(3)->startOfDay();
        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now(), $from);
        $activity = $summary['login_activity'];

        $this->assertSame(1, $summary['stats']['completed_count']);
        $this->assertStringContainsString('Logged in 3 days.', $activity['headline']);
        $this->assertStringContainsString('1 submitted, 1 still open', $activity['headline']);

        $byDate = collect($activity['days'])->keyBy('date');
        $today = $byDate[now()->toDateString()];
        $this->assertSame([], $today['items']);

        $openDay = $byDate[now()->subDay()->toDateString()];
        $openItem = collect($openDay['items'])->firstWhere('title', 'S902');
        $this->assertNotNull($openItem);
        $this->assertSame('Opened, not submitted', $openItem['status']);
        $this->assertSame('open', $openItem['tone']);
        $this->assertSame('1h 30m', $openItem['time_label']);
        $this->assertStringContainsString('Opened before these dates', (string) $openItem['note']);
        $this->assertSame($pendingAssignment->id, $openItem['assignment_id']);

        $doneDay = $byDate[now()->subDays(2)->toDateString()];
        $doneItem = collect($doneDay['items'])->firstWhere('title', 'S901');
        $this->assertNotNull($doneItem);
        $this->assertSame('Submitted', $doneItem['status']);
        $this->assertSame('done', $doneItem['tone']);
        $this->assertSame('10 min', $doneItem['time_label']);
    }

    public function test_login_activity_includes_concept_cards_without_breaking_the_preview(): void
    {
        [$enrollment] = $this->seedAssignments();
        $user = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_STUDENT]);
        $enrollment->student->update(['user_id' => $user->id]);

        $version = \App\Models\SyllabusVersion::query()->create([
            'board_id' => $enrollment->board_id,
            'grade_level_id' => $enrollment->grade_level_id,
            'subject_id' => \App\Models\Subject::query()->first()->id,
            'academic_year_id' => $enrollment->academic_year_id,
            'status' => 'published',
        ]);
        $chapter = \App\Models\SyllabusChapter::query()->create([
            'syllabus_version_id' => $version->id,
            'name' => 'Integers',
            'sort_order' => 1,
        ]);
        $textbook = \App\Models\Textbook::query()->create([
            'grade_level_id' => $enrollment->grade_level_id,
            'board_id' => $enrollment->board_id,
            'name' => 'Class 7 book',
            'code' => 'C7',
            'is_active' => true,
        ]);
        $textbookChapter = \App\Models\TextbookChapter::query()->create([
            'textbook_id' => $textbook->id,
            'syllabus_chapter_id' => $chapter->id,
            'chapter_number' => 1,
            'title' => 'Integers in the book',
            'pdf_path' => 'integers.pdf',
            'status' => 'published',
        ]);

        \App\Models\StudentConceptPathProgress::query()->create([
            'user_id' => $user->id,
            'student_enrollment_id' => $enrollment->id,
            'textbook_chapter_id' => $textbookChapter->id,
            'syllabus_chapter_id' => $chapter->id,
            'status' => \App\Models\StudentConceptPathProgress::STATUS_IN_PROGRESS,
            'cards_total' => 12,
            'cards_completed' => 4,
            'started_at' => now()->subDay(),
            'last_activity_at' => now()->subDay(),
        ]);

        \App\Models\UserLoginDay::query()->create([
            'user_id' => $user->id,
            'login_date' => now()->subDay()->toDateString(),
        ]);

        $summary = app(StudentProgressSummaryService::class)->build(
            $enrollment,
            now(),
            now()->subDays(3)->startOfDay(),
        );

        $this->assertStringNotContainsString('Could not load what they did', $summary['login_activity']['headline']);
        $item = collect($summary['login_activity']['days'])
            ->flatMap(fn (array $day) => $day['items'])
            ->firstWhere('kind', 'concept');

        $this->assertNotNull($item);
        $this->assertSame('Concept cards', $item['title']);
        $this->assertSame('Integers', $item['detail']);
        $this->assertSame('4 of 12 cards', $item['progress']);
        $this->assertSame('Started, not finished', $item['status']);
    }

    public function test_send_progress_summary_email(): void
    {
        Mail::fake();

        [$enrollment] = $this->seedAssignments();
        $student = $enrollment->student;
        $student->update([
            'email' => 'parent@example.com',
            'parent1_email' => 'parent1@example.com',
            'notify_contact_email' => true,
            'notify_parent1_email' => true,
        ]);

        config(['mail.registration_notify' => 'admin@example.com']);

        $summary = app(StudentProgressSummaryService::class)->build($enrollment, now());
        $result = StudentProgressMailer::send($student, $summary);

        $this->assertTrue($result['sent']);
        $this->assertEqualsCanonicalizing(
            ['parent@example.com', 'parent1@example.com'],
            $result['emails'],
        );

        Mail::assertSent(StudentProgressSummary::class, function (StudentProgressSummary $mail) {
            return $mail->hasTo('parent@example.com')
                && $mail->hasTo('parent1@example.com')
                && $mail->hasCc('admin@example.com');
        });
    }

    /**
     * @return array{0: StudentEnrollment, 1: SetAssignment, 2: SetAssignment}
     */
    private function seedAssignments(): array
    {
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);

        $board = Board::query()->create([
            'code' => 'CBSE',
            'name' => 'CBSE',
            'is_active' => true,
        ]);

        $grade = GradeLevel::query()->create([
            'name' => 'Class 7',
            'sort_order' => 7,
            'is_active' => true,
        ]);

        Subject::query()->create([
            'code' => 'MATHS',
            'name' => 'Mathematics',
        ]);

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

        $completedWorksheet = Worksheet::query()->create([
            'title' => 'Done set',
            'set_number' => 1,
            'set_code' => 'S901',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::TOPIC,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $pendingWorksheet = Worksheet::query()->create([
            'title' => 'Pending set',
            'set_number' => 2,
            'set_code' => 'S902',
            'tier' => PracticeSetTier::STARTER,
            'scope' => PracticeSetScope::TOPIC,
            'status' => Worksheet::STATUS_PUBLISHED,
        ]);

        $completedAssignment = SetAssignment::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'worksheet_id' => $completedWorksheet->id,
            'assigned_at' => now()->subDays(2),
            'due_date' => now()->addWeek(),
            'status' => SetAssignment::STATUS_COMPLETED,
        ]);

        $pendingAssignment = SetAssignment::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'worksheet_id' => $pendingWorksheet->id,
            'assigned_at' => now()->subDay(),
            'due_date' => now()->addWeek(),
            'status' => SetAssignment::STATUS_ASSIGNED,
        ]);

        return [$enrollment, $completedAssignment, $pendingAssignment];
    }
}
