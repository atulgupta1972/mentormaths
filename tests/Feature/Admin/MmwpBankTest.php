<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\EnsureBasicsDrillComplete;
use App\Http\Middleware\EnsureFormulaDrillComplete;
use App\Http\Middleware\EnsureMensurationMatchComplete;
use App\Http\Middleware\EnsureParentContactMapped;
use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\MmwpCase;
use App\Models\MmwpPart;
use App\Models\Question;
use App\Models\SetAssignment;
use App\Models\SetAttempt;
use App\Models\Student;
use App\Models\StudentChapterCoverage;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SyllabusChapter;
use App\Models\SyllabusVersion;
use App\Models\User;
use App\Models\Worksheet;
use App\Services\AdminGradeContext;
use App\Services\ClassCoverageService;
use App\Services\MmwpService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MmwpBankTest extends TestCase
{
    use RefreshDatabase;

    public function test_starter_bank_has_ten_case_studies(): void
    {
        $this->assertSame(10, MmwpCase::query()->count());
        $shepherd = MmwpCase::query()->where('slug', 'shepherd-and-the-three-gates')->firstOrFail();
        $this->assertCount(4, $shepherd->parts);
        $this->assertSame('90', $shepherd->parts()->where('part_label', '(iii)')->value('correct_answer'));
    }

    public function test_prompt_asks_for_five_cases_and_fill_blanks(): void
    {
        $prompt = app(MmwpService::class)->cursorPrompt(null, ['total' => 5]);

        $this->assertStringContainsString('exactly 5 MMWP cases', $prompt);
        $this->assertStringContainsString('____', $prompt);
        $this->assertStringContainsString('"cases"', $prompt);
        $this->assertStringNotContainsString('case1.png', $prompt);
    }

    public function test_quadrilateral_chapter_opens_in_figure_mode(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();
        $chapter->update(['name' => 'Quadrilaterals', 'chapter_number' => 'p2-ch4']);

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->where('figures', true));
    }

    public function test_figure_prompt_asks_for_a_zip_of_case_images(): void
    {
        $prompt = app(MmwpService::class)->cursorPrompt(null, ['total' => 5, 'figures' => true]);

        $this->assertStringContainsString('case1.png', $prompt);
        $this->assertStringContainsString('case5.png', $prompt);
        $this->assertStringContainsString('needs_diagram', $prompt);
        $this->assertStringContainsString('figure_spec', $prompt);
        $this->assertStringContainsString('upload the zip', $prompt);
    }

    public function test_admin_can_import_and_preview_a_case(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Imported tile case',
                        'topic' => 'HCF',
                        'difficulty' => 'Medium',
                        'stem' => 'A floor is 9 m by 6 m.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The largest tile side is ____ m.',
                                'answer_format' => 'integer',
                                'correct_answer' => '3',
                                'method_hint' => 'Use HCF.',
                                'explanation' => 'HCF of 9 and 6 is 3.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The number of tiles is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '6',
                                'method_hint' => 'Count tiles both ways.',
                                'explanation' => '3 by 2 tiles = 6.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $case = MmwpCase::query()->where('title', 'Imported tile case')->firstOrFail();
        $this->assertSame($chapter->id, $case->syllabus_chapter_id);
        $this->assertSame('Class 7', $case->class_label);
        $this->assertSame('Ch 7 · Finding The Unknown', $case->chapter_label);

        $this->actingAs($admin)
            ->get(route('admin.mmwp.play', $case))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Play')
                ->has('case.parts', 2));

        $partIds = $case->parts()->pluck('id')->all();
        $this->actingAs($admin)
            ->postJson(route('admin.mmwp.check', $case), [
                'answers' => [
                    $partIds[0] => '3',
                    $partIds[1] => '6',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('all_ok', true);
    }

    public function test_coverage_and_student_chapter_show_imported_class7_cases(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            EnsureParentContactMapped::class,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'School garden fence',
                        'topic' => 'Simple equations',
                        'difficulty' => 'Easy',
                        'stem' => 'A school garden fence uses x posts and 4 extra posts, 19 posts in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation in x.',
                                'explanation' => 'x extra 4 posts make 19, so x+4=19.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4 from both sides.',
                                'explanation' => 'x = 19 - 4 = 15.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', [
                'board_id' => $chapter->syllabusVersion->board_id,
                'grade_level_id' => $chapter->syllabusVersion->grade_level_id,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->has('dashboard.chapters')
                ->where('dashboard.chapters', fn ($chapters) => collect($chapters)->contains(
                    fn ($row) => (int) ($row['id'] ?? 0) === $chapter->id
                        && ($row['status'] ?? '') === 'done'
                        && (int) ($row['cases_count'] ?? 0) === 1
                )));

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Class 7 Student',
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

        $this->actingAs($user)
            ->get(route('student.mmwp.catalog'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Catalog')
                ->has('sets', 1)
                ->where('sets.0.chapter_id', $chapter->id)
                ->where('sets.0.class_label', 'Class 7')
                ->where('sets.0.case_count', 1)
                ->where('sets.0.blank_count', 2)
                ->missing('cases'));

        $open = $this->actingAs($user)
            ->get(route('student.mmwp.chapter', $chapter));
        $assignment = SetAssignment::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->first();
        $this->assertNotNull($assignment);
        $open->assertRedirect(route('student.assignments.show', $assignment));

        $this->actingAs($admin)
            ->withSession([AdminGradeContext::SESSION_KEY => $grade->id])
            ->get(route('student.mmwp.catalog'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Catalog')
                ->has('sets', 1)
                ->where('sets.0.chapter_id', $chapter->id)
                ->missing('cases'));

        $class9 = GradeLevel::query()->create(['name' => 'Class 9', 'sort_order' => 9, 'is_active' => true]);
        $this->actingAs($admin)
            ->withSession([AdminGradeContext::SESSION_KEY => $class9->id])
            ->get(route('student.mmwp.catalog'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Catalog')
                ->has('sets', 0));

        $coverage = app(ClassCoverageService::class)->forEnrollment($enrollment);
        $chapterRow = collect($coverage['chapters'])->firstWhere('id', $chapter->id);
        $this->assertNotNull($chapterRow);
        $this->assertCount(1, $chapterRow['mmwp_cases']);
        $this->assertSame('School garden fence', $chapterRow['mmwp_cases'][0]['title']);
        $this->assertCount(1, $chapterRow['mmwp_sets']);
        $this->assertSame('MMWP', $chapterRow['mmwp_sets'][0]['short_label']);
        $this->assertSame(2, $chapterRow['mmwp_sets'][0]['question_count']);
        $this->assertTrue($chapterRow['mmwp_sets'][0]['is_mmwp']);

        $worksheet = Worksheet::query()
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('notes', 'mmwp')
            ->first();
        $this->assertNotNull($worksheet);
        $this->assertTrue($worksheet->isChapterTest());
        $this->assertSame(2, $worksheet->questions()->count());
        $this->assertTrue($worksheet->questions()->get()->every(fn ($question) => $question->isFillInBlank()));
    }

    public function test_study_plan_still_opens_when_mmwp_part_column_is_missing(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            EnsureParentContactMapped::class,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'School garden fence',
                        'topic' => 'Simple equations',
                        'difficulty' => 'Easy',
                        'stem' => 'A school garden fence uses x posts and 4 extra posts, 19 posts in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation in x.',
                                'explanation' => 'x extra 4 posts make 19, so x+4=19.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4 from both sides.',
                                'explanation' => 'x = 19 - 4 = 15.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Schema::table('questions', function (Blueprint $table) {
            $table->dropForeign(['mmwp_part_id']);
            $table->dropUnique(['mmwp_part_id']);
            $table->dropColumn('mmwp_part_id');
        });

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Class 7 Student',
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

        $this->actingAs($admin)
            ->withSession([AdminGradeContext::SESSION_KEY => $grade->id])
            ->get(route('admin.school-study-plan.index', ['student_id' => $student->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/SchoolStudyPlan/Index')
                ->has('classCoverage.chapters', 1)
                ->where('classCoverage.load_error', null));

        $this->actingAs($user)
            ->get(route('student.mmwp.catalog'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Catalog')
                ->has('sets', 1)
                ->where('sets.0.chapter_id', $chapter->id));
    }

    public function test_opening_study_plan_does_not_rebuild_mmwp_assignments_for_every_student(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'School garden fence',
                        'topic' => 'Simple equations',
                        'difficulty' => 'Easy',
                        'stem' => 'A school garden fence uses x posts and 4 extra posts, 19 posts in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation in x.',
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'number',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4 from both sides.',
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();

        foreach (['Student A', 'Student B'] as $name) {
            $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
            $student = Student::query()->create([
                'user_id' => $user->id,
                'name' => $name,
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
            app(ClassCoverageService::class)->markUnderStudy($enrollment, $chapter);
        }

        $worksheet = Worksheet::query()
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('notes', 'mmwp')
            ->firstOrFail();
        $before = SetAssignment::query()->where('worksheet_id', $worksheet->id)->count();

        $this->actingAs($admin)
            ->withSession([AdminGradeContext::SESSION_KEY => $grade->id])
            ->get(route('admin.school-study-plan.index', ['student_id' => Student::query()->where('name', 'Student A')->value('id')]))
            ->assertOk();

        $this->assertSame($before, SetAssignment::query()->where('worksheet_id', $worksheet->id)->count());
        $this->assertSame(2, $before);
    }

    public function test_dashboard_lists_done_and_pending_chapters_for_board_and_class(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $done = $this->class7Chapter();
        $pending = SyllabusChapter::query()->create([
            'syllabus_version_id' => $done->syllabus_version_id,
            'chapter_number' => '6',
            'name' => 'Integers',
            'sort_order' => 6,
        ]);

        app(MmwpService::class)->saveCases([[
            'title' => 'Garden posts',
            'topic' => 'Equations',
            'difficulty' => 'Easy',
            'stem' => 'A garden uses x posts and 4 extra posts, 19 in all.',
            'parts' => [
                [
                    'part_label' => '(i)',
                    'question_text' => 'The equation is ____.',
                    'answer_format' => 'text',
                    'correct_answer' => 'x+4=19',
                    'decimal_places' => null,
                    'method_hint' => 'Write one equation.',
                    'explanation' => 'x+4=19.',
                    'marks' => 1,
                ],
                [
                    'part_label' => '(ii)',
                    'question_text' => 'x is ____.',
                    'answer_format' => 'integer',
                    'correct_answer' => '15',
                    'decimal_places' => null,
                    'method_hint' => 'Subtract 4.',
                    'explanation' => 'x = 15.',
                    'marks' => 1,
                ],
            ],
        ]], $done, $admin->id);

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', [
                'board_id' => $done->syllabusVersion->board_id,
                'grade_level_id' => $done->syllabusVersion->grade_level_id,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->where('dashboard.done_count', 1)
                ->where('dashboard.pending_count', 1)
                ->where('dashboard.chapters', fn ($chapters) => collect($chapters)->contains(
                    fn ($row) => (int) ($row['id'] ?? 0) === $pending->id && ($row['status'] ?? '') === 'pending'
                )));
    }

    public function test_admin_can_import_ten_cases_for_one_chapter(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();
        $cases = [];
        for ($i = 1; $i <= 10; $i++) {
            $cases[] = [
                'title' => 'Garden case '.$i,
                'topic' => 'Simple equations',
                'difficulty' => $i === 1 ? 'Easy' : 'Medium',
                'stem' => 'A garden uses x posts and '.$i.' extra posts.',
                'parts' => [
                    [
                        'label' => '(i)',
                        'question' => 'The extra posts are ___.',
                        'answer_format' => 'number',
                        'correct_answer' => (string) $i,
                        'method_hint' => 'Read the extra posts from the stem.',
                        'explanation' => 'The extra posts are '.$i.'.',
                        'marks' => 1,
                    ],
                    [
                        'label' => '(ii)',
                        'question' => 'The equation uses ____.',
                        'answer_format' => 'text',
                        'correct_answer' => 'x',
                        'method_hint' => 'Use one variable.',
                        'explanation' => 'The unknown is x.',
                        'marks' => 1,
                    ],
                ],
            ];
        }

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode(['cases' => $cases]),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(10, MmwpCase::query()->where('syllabus_chapter_id', $chapter->id)->count());
    }

    public function test_import_accepts_expression_answers_and_short_blanks(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();
        $chapter->update([
            'chapter_number' => 'CH4',
            'name' => 'Expressions of Algebra',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Stationery bill',
                        'topic' => 'Algebraic expressions',
                        'difficulty' => 'Medium',
                        'stem' => 'A shop sells x pens at Rs 12 each and 3 notebooks.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The cost of the pens is ___.',
                                'answer_format' => 'expression',
                                'correct_answer' => '12x',
                                'method_hint' => 'Multiply the number of pens by the price.',
                                'explanation' => 'x pens at Rs 12 cost 12x.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The total bill is [blank].',
                                'answer_format' => 'algebraic',
                                'correct_answer' => '12x+36',
                                'method_hint' => 'Add the notebook cost.',
                                'explanation' => '12x + 36.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $case = MmwpCase::query()->where('title', 'Stationery bill')->firstOrFail();
        $this->assertSame('CH4 · Expressions of Algebra', $case->chapter_label);
        $this->assertSame('text', $case->parts()->orderBy('sort_order')->value('answer_format'));
        $this->assertStringContainsString('____', $case->parts()->orderBy('sort_order')->value('question_text'));
    }

    public function test_failed_import_keeps_the_pasted_json_and_shows_the_reason(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();
        $json = '{"cases":[{"title":"Broken case","stem":"A short stem.","parts":[]}]}';

        $this->actingAs($admin)
            ->from(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => $json,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->where('pageError', 'Case 1 needs at least 2 fill-blank parts.')
                ->where('oldJson', $json));
    }

    public function test_chapter_label_does_not_double_ch_prefix(): void
    {
        $chapter = $this->class7Chapter();
        $chapter->chapter_number = 'P2 CH2';
        $chapter->name = 'Operations with Integers';

        $this->assertSame(
            'P2 CH2 · Operations with Integers',
            app(MmwpService::class)->chapterLabel($chapter),
        );
    }

    public function test_unlinked_filter_lists_the_starter_cases(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', [
                'board_id' => $chapter->syllabusVersion->board_id,
                'grade_level_id' => $chapter->syllabusVersion->grade_level_id,
                'unlinked' => 1,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->where('showUnlinked', true)
                ->where('dashboard.unlinked_count', 10)
                ->has('cases', 10)
                ->where('cases.0.title', 'Shepherd and the three gates'));
    }

    public function test_admin_can_save_all_unlinked_starter_cases_to_one_chapter(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->assertSame(10, MmwpCase::query()->whereNull('syllabus_chapter_id')->count());

        $this->actingAs($admin)
            ->post(route('admin.mmwp.link-unlinked'), [
                'syllabus_chapter_id' => $chapter->id,
            ])
            ->assertRedirect(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->assertSessionHas('success');

        $this->assertSame(0, MmwpCase::query()->whereNull('syllabus_chapter_id')->count());
        $this->assertSame(10, MmwpCase::query()->where('syllabus_chapter_id', $chapter->id)->count());
        $this->assertSame('Class 7', MmwpCase::query()->where('slug', 'shepherd-and-the-three-gates')->value('class_label'));
        $this->assertSame('Ch 7 · Finding The Unknown', MmwpCase::query()->where('slug', 'shepherd-and-the-three-gates')->value('chapter_label'));
    }

    public function test_student_word_problem_set_is_a_sequential_test_that_blocks_wrong_answers(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            EnsureFormulaDrillComplete::class,
            EnsureMensurationMatchComplete::class,
            EnsureBasicsDrillComplete::class,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'School garden fence',
                        'topic' => 'Simple equations',
                        'difficulty' => 'Easy',
                        'stem' => 'A school garden fence uses x posts and 4 extra posts, 19 posts in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation in x.',
                                'explanation' => 'x extra 4 posts make 19, so x+4=19.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4 from both sides.',
                                'explanation' => 'x = 19 - 4 = 15.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Class 7 Student',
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
        StudentChapterCoverage::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'syllabus_chapter_id' => $chapter->id,
            'status' => StudentChapterCoverage::STATUS_UNDER_STUDY,
            'marked_under_study_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('student.mmwp.chapter', $chapter))
            ->assertRedirect();

        $assignment = SetAssignment::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->firstOrFail();

        $this->actingAs($user)
            ->get(route('student.assignments.show', $assignment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/PracticeSets/Assignment')
                ->where('assignment.is_mmwp', true)
                ->where('assignment.is_guided', true)
                ->where('assignment.practice_set.kind_label', 'Test'));

        $this->actingAs($user)
            ->post(route('student.assignments.start', $assignment))
            ->assertRedirect();

        $attempt = SetAttempt::query()
            ->where('set_assignment_id', $assignment->id)
            ->firstOrFail();
        $this->assertTrue($attempt->isGuided());

        $questions = $assignment->practiceSet->questions()->with('blankAnswer')->orderBy('worksheet_question.sort_order')->get();
        $this->assertCount(2, $questions);
        $firstId = $questions[0]->id;
        $secondId = $questions[1]->id;
        $firstAnswer = (string) $questions[0]->blankAnswer->correct_answer;

        $this->actingAs($user)
            ->get(route('student.attempts.show', $attempt))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/PracticeSets/GuidedAttempt')
                ->where('finished', false)
                ->where('progress.current', 1)
                ->where('progress.total', 2)
                ->where('must_correct', true)
                ->where('can_give_up', true)
                ->where('can_report_issue', false)
                ->where('question.id', $firstId));

        $this->actingAs($user)
            ->from(route('student.attempts.show', $attempt))
            ->post(route('student.attempts.guided.answer', $attempt), [
                'answer_text' => 'wrong-answer',
            ])
            ->assertRedirect(route('student.attempts.show', $attempt));

        $attempt->refresh();
        $this->assertSame(0, (int) $attempt->current_question_index);
        $this->assertSame(SetAttempt::STATUS_IN_PROGRESS, $attempt->status);

        $this->actingAs($user)
            ->get(route('student.attempts.show', $attempt))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/PracticeSets/GuidedAttempt')
                ->where('progress.current', 1)
                ->where('question.id', $firstId)
                ->where('phase', 'retry'));

        $this->actingAs($user)
            ->from(route('student.attempts.show', $attempt))
            ->post(route('student.attempts.guided.answer', $attempt), [
                'answer_text' => $firstAnswer,
            ])
            ->assertRedirect(route('student.attempts.show', $attempt));

        $attempt->refresh();
        $this->assertSame(1, (int) $attempt->current_question_index);

        $this->actingAs($user)
            ->get(route('student.attempts.show', $attempt))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/PracticeSets/GuidedAttempt')
                ->where('progress.current', 2)
                ->where('question.id', $secondId)
                ->where('can_give_up', true));

        $this->actingAs($user)
            ->from(route('student.attempts.show', $attempt))
            ->post(route('student.attempts.guided.answer', $attempt), [
                'answer_text' => 'wrong-again',
            ])
            ->assertRedirect(route('student.attempts.show', $attempt));

        $attempt->refresh();
        $this->assertSame(1, (int) $attempt->current_question_index);

        $this->actingAs($user)
            ->from(route('student.attempts.show', $attempt))
            ->post(route('student.attempts.guided.give-up', $attempt))
            ->assertRedirect(route('student.attempts.result', $attempt));

        $attempt->refresh();
        $this->assertSame(SetAttempt::STATUS_SUBMITTED, $attempt->status);
        $this->assertTrue((bool) $attempt->guidedQuestions()->where('question_id', $secondId)->value('gave_up'));
    }

    public function test_in_progress_word_problem_batch_attempt_opens_as_one_sum_test(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            EnsureFormulaDrillComplete::class,
            EnsureMensurationMatchComplete::class,
            EnsureBasicsDrillComplete::class,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'School garden fence',
                        'topic' => 'Simple equations',
                        'difficulty' => 'Easy',
                        'stem' => 'A school garden fence uses x posts and 4 extra posts, 19 posts in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation in x.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4 from both sides.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Class 7 Student',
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

        $this->actingAs($user)
            ->get(route('student.mmwp.chapter', $chapter))
            ->assertRedirect();

        $assignment = SetAssignment::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->firstOrFail();

        $attempt = SetAttempt::query()->create([
            'set_assignment_id' => $assignment->id,
            'attempt_number' => 1,
            'mode' => SetAttempt::MODE_BATCH,
            'started_at' => now(),
            'status' => SetAttempt::STATUS_IN_PROGRESS,
        ]);
        $assignment->update(['status' => SetAssignment::STATUS_IN_PROGRESS]);

        $this->actingAs($user)
            ->get(route('student.attempts.show', $attempt))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/PracticeSets/GuidedAttempt')
                ->where('progress.current', 1)
                ->where('progress.total', 2)
                ->where('must_correct', true));

        $this->assertTrue($attempt->fresh()->isGuided());
    }

    public function test_one_word_problem_shows_all_its_parts_and_is_submitted_together(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            EnsureFormulaDrillComplete::class,
            EnsureMensurationMatchComplete::class,
            EnsureBasicsDrillComplete::class,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $case = fn (string $title, array $answers) => [
            'title' => $title,
            'topic' => 'Simple equations',
            'difficulty' => 'Easy',
            'stem' => $title.' story.',
            'parts' => collect($answers)->map(fn ($answer, $index) => [
                'label' => '('.($index + 1).')',
                'question' => 'Part '.($index + 1).' is ____.',
                'answer_format' => 'integer',
                'correct_answer' => $answer,
                'method_hint' => 'Think.',
                'marks' => 1,
            ])->all(),
        ];

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode(['cases' => [
                    $case('Fence', ['11', '12', '13']),
                    $case('Garden', ['21', '22']),
                ]]),
            ])
            ->assertRedirect();

        $year = AcademicYear::query()->where('is_active', true)->firstOrFail();
        $grade = GradeLevel::query()->where('name', 'Class 7')->firstOrFail();
        $board = Board::query()->where('code', 'CBSE')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_STUDENT]);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'name' => 'Class 7 Student',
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
        StudentChapterCoverage::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'syllabus_chapter_id' => $chapter->id,
            'status' => StudentChapterCoverage::STATUS_UNDER_STUDY,
            'marked_under_study_at' => now(),
        ]);

        $this->actingAs($user)->get(route('student.mmwp.chapter', $chapter))->assertRedirect();
        $assignment = SetAssignment::query()->where('student_enrollment_id', $enrollment->id)->firstOrFail();
        $this->actingAs($user)->post(route('student.assignments.start', $assignment))->assertRedirect();
        $attempt = SetAttempt::query()->where('set_assignment_id', $assignment->id)->firstOrFail();

        $ids = $assignment->practiceSet->questions()->pluck('questions.id')->all();
        $show = route('student.attempts.show', $attempt);

        $this->actingAs($user)->get($show)->assertOk()->assertInertia(fn ($page) => $page
            ->where('case_view.number', 1)
            ->where('case_view.total', 2)
            ->where('case_view.stem', 'Fence story.')
            ->has('case_view.parts', 3));

        // Parts 1 and 3 right, part 2 wrong: the same word problem stays on screen.
        $this->actingAs($user)->from($show)
            ->post(route('student.attempts.guided.case-answer', $attempt), [
                'answers' => [$ids[0] => '11', $ids[1] => '99', $ids[2] => '13'],
            ])
            ->assertRedirect($show);

        $this->actingAs($user)->get($show)->assertOk()->assertInertia(fn ($page) => $page
            ->where('case_view.number', 1)
            ->where('case_view.parts.0.state', 'correct')
            ->where('case_view.parts.1.state', 'open')
            ->where('case_view.parts.1.tried_wrong', true)
            ->where('case_view.parts.2.state', 'correct'));

        // Need help on the stuck part moves to the next word problem.
        $this->actingAs($user)->from($show)
            ->post(route('student.attempts.guided.give-up', $attempt), ['question_id' => $ids[1]])
            ->assertRedirect($show);

        $this->actingAs($user)->get($show)->assertOk()->assertInertia(fn ($page) => $page
            ->where('case_view.number', 2)
            ->has('case_view.parts', 2));

        $this->actingAs($user)->from($show)
            ->post(route('student.attempts.guided.case-answer', $attempt), ['answers' => [$ids[3] => '21', $ids[4] => '22']])
            ->assertRedirect(route('student.attempts.result', $attempt));

        $attempt->refresh();
        $this->assertSame(SetAttempt::STATUS_SUBMITTED, $attempt->status);
        $this->assertSame(4, (int) $attempt->first_try_correct_count);
        $this->assertSame(1, (int) $attempt->given_up_count);
        $this->assertSame(5, (int) $attempt->max_score);
    }

    public function test_a_chapter_can_hold_several_word_problem_tests(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();
        $json = fn (string ...$titles) => json_encode(['cases' => array_map(fn (string $title) => [
            'title' => $title,
            'stem' => $title.' story.',
            'parts' => [
                ['question' => 'First is ____.', 'correct_answer' => '1'],
                ['question' => 'Second is ____.', 'correct_answer' => '2'],
            ],
        ], $titles)]);
        $save = fn (array $data) => $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), ['syllabus_chapter_id' => $chapter->id, ...$data])
            ->assertSessionHas('success');
        $tests = fn () => Worksheet::query()
            ->where('notes', 'mmwp')
            ->where('status', Worksheet::STATUS_PUBLISHED)
            ->orderBy('mmwp_test_number')
            ->get()
            ->mapWithKeys(fn (Worksheet $worksheet) => [$worksheet->mmwp_test_number => $worksheet->questions()->count()])
            ->all();

        $save(['json' => $json('One', 'Two', 'Three')]);
        $save(['json' => $json('Four')]);
        $this->assertSame([1 => 6, 2 => 2], $tests());

        $save(['json' => $json('Five'), 'test_number' => 2]);
        $this->assertSame([1 => 6, 2 => 4], $tests());

        $questionIds = Question::query()->whereNotNull('mmwp_part_id')->orderBy('id')->pluck('id')->all();
        $split = fn (int $size) => $this->actingAs($admin)
            ->post(route('admin.mmwp.split'), ['syllabus_chapter_id' => $chapter->id, 'size' => $size])
            ->assertSessionHas('success');

        $split(2);
        $this->assertSame([1 => 4, 2 => 4, 3 => 2], $tests());

        $split(5);
        $this->assertSame([1 => 10], $tests());
        $this->assertSame($questionIds, Question::query()->whereNotNull('mmwp_part_id')->orderBy('id')->pluck('id')->all());
    }

    public function test_admin_bank_shows_answer_kind_and_correct_answer_for_each_part(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Garden posts',
                        'stem' => 'A garden uses x posts and 4 extra posts, 19 in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'method_hint' => 'Write the total as an equation.',
                                'explanation' => 'x+4=19.',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'method_hint' => 'Subtract 4.',
                                'explanation' => 'x = 15.',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Index')
                ->where('cases.0.parts.0.answer_format', 'text')
                ->where('cases.0.parts.0.answer_format_label', 'Symbol or text')
                ->where('cases.0.parts.0.correct_answer', 'x+4=19')
                ->where('cases.0.parts.1.answer_format_label', 'Whole number')
                ->where('cases.0.parts.1.correct_answer', '15')
                ->has('cases.0.edit_url'));
    }

    public function test_admin_can_edit_word_problem_answers_and_student_blank_is_updated(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Garden posts',
                        'stem' => 'A garden uses x posts and 4 extra posts, 19 in all.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The equation is ____.',
                                'answer_format' => 'text',
                                'correct_answer' => 'x+4=19',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The value of x is ____.',
                                'answer_format' => 'integer',
                                'correct_answer' => '15',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect();

        $case = MmwpCase::query()->where('title', 'Garden posts')->firstOrFail();
        $parts = $case->parts()->orderBy('sort_order')->get();

        $this->actingAs($admin)
            ->get(route('admin.mmwp.edit', $case))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Mmwp/Edit')
                ->where('case.parts.1.correct_answer', '15'));

        $this->actingAs($admin)
            ->put(route('admin.mmwp.update', $case), [
                'title' => 'Garden posts',
                'topic' => 'Simple equations',
                'difficulty' => 'Easy',
                'stem' => 'A garden uses x posts and 4 extra posts, 19 in all.',
                'parts' => [
                    [
                        'id' => $parts[0]->id,
                        'part_label' => '(i)',
                        'question_text' => 'The equation is ____.',
                        'answer_format' => 'text',
                        'correct_answer' => 'x+4=19',
                        'marks' => 1,
                    ],
                    [
                        'id' => $parts[1]->id,
                        'part_label' => '(ii)',
                        'question_text' => 'The value of x is ____.',
                        'answer_format' => 'integer',
                        'correct_answer' => '19',
                        'method_hint' => 'Add the extra posts to x.',
                        'explanation' => 'x = 19.',
                        'marks' => 1,
                    ],
                ],
            ])
            ->assertRedirect(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]));

        $this->assertSame('19', (string) MmwpPart::query()->whereKey($parts[1]->id)->value('correct_answer'));

        $question = Question::query()->where('mmwp_part_id', $parts[1]->id)->firstOrFail();
        $this->assertSame('19', $question->blankAnswer()->value('correct_answer'));
        $this->assertSame('integer', $question->blankAnswer()->value('answer_format'));
    }

    public function test_pasted_json_with_figures_asks_for_a_zip(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->from(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'figures' => true,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Figure garden',
                        'needs_diagram' => true,
                        'diagram_file' => 'case1.png',
                        'stem' => 'In the figure, a garden is a parallelogram.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'CD is ____ m.',
                                'answer_format' => 'integer',
                                'correct_answer' => '18',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'BC is ____ m.',
                                'answer_format' => 'integer',
                                'correct_answer' => '11',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHas('error')
            ->assertSessionHasInput('json');

        $this->actingAs($admin)
            ->get(route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('oldJson', fn ($json) => str_contains((string) $json, 'Figure garden')));

        $this->assertSame(0, MmwpCase::query()->where('title', 'Figure garden')->count());
    }

    public function test_no_figures_mode_saves_pasted_json_without_images(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'figures' => false,
                'json' => json_encode([
                    'cases' => [[
                        'title' => 'Text only Pythagoras case',
                        'needs_diagram' => true,
                        'diagram_file' => 'case1.png',
                        'stem' => 'A right triangle has legs 6 cm and 8 cm.',
                        'parts' => [
                            [
                                'label' => '(i)',
                                'question' => 'The hypotenuse is ____ cm.',
                                'answer_format' => 'integer',
                                'correct_answer' => '10',
                                'marks' => 1,
                            ],
                            [
                                'label' => '(ii)',
                                'question' => 'The perimeter is ____ cm.',
                                'answer_format' => 'integer',
                                'correct_answer' => '24',
                                'marks' => 1,
                            ],
                        ],
                    ]],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error');

        $case = MmwpCase::query()->where('title', 'Text only Pythagoras case')->firstOrFail();
        $this->assertNull($case->diagram_path);
    }

    public function test_admin_can_import_mmwp_zip_with_figures(): void
    {
        $this->withoutVite();
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $chapter = $this->class7Chapter();

        $tempZip = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mmwp-fig-'.uniqid('', true).'.zip';
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tempZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('cases.json', json_encode([
            'cases' => [[
                'title' => 'Figure garden',
                'topic' => 'Parallelogram properties',
                'difficulty' => 'Easy',
                'needs_diagram' => true,
                'diagram_file' => 'case1.png',
                'stem' => 'In the figure, a garden is parallelogram ABCD.',
                'parts' => [
                    [
                        'label' => '(i)',
                        'question' => 'CD is ____ m.',
                        'answer_format' => 'integer',
                        'correct_answer' => '18',
                        'marks' => 1,
                    ],
                    [
                        'label' => '(ii)',
                        'question' => 'BC is ____ m.',
                        'answer_format' => 'integer',
                        'correct_answer' => '11',
                        'marks' => 1,
                    ],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->assertNotFalse($png);
        $zip->addFromString('case1.png', $png);
        $zip->close();

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'syllabus_chapter_id' => $chapter->id,
                'pack' => new UploadedFile($tempZip, 'mmwp-figures.zip', 'application/zip', null, true),
            ])
            ->assertRedirect();

        @unlink($tempZip);

        $case = MmwpCase::query()->where('title', 'Figure garden')->firstOrFail();
        $this->assertNotNull($case->diagram_path);
        Storage::disk('public')->assertExists($case->diagram_path);

        $part = $case->parts()->orderBy('sort_order')->firstOrFail();
        $question = Question::query()->where('mmwp_part_id', $part->id)->firstOrFail();
        $this->assertNotNull($question->diagram_path);
        Storage::disk('public')->assertExists($question->diagram_path);

        $this->actingAs($admin)
            ->get(route('admin.mmwp.play', $case))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Mmwp/Play')
                ->where('case.diagram_url', $case->fresh()->diagram_url));
    }

    public function test_import_without_chapter_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('admin.mmwp.store'), [
                'json' => '{"cases":[]}',
            ])
            ->assertSessionHasErrors('syllabus_chapter_id');
    }

    private function class7Chapter(): SyllabusChapter
    {
        $grade = GradeLevel::query()->create(['name' => 'Class 7', 'sort_order' => 7, 'is_active' => true]);
        $board = Board::query()->create(['code' => 'CBSE', 'name' => 'CBSE', 'is_active' => true]);
        $year = AcademicYear::query()->create([
            'name' => '2026-27',
            'starts_on' => '2026-03-01',
            'ends_on' => '2027-02-28',
            'is_active' => true,
        ]);
        $subject = Subject::query()->create(['code' => 'MATHS', 'name' => 'Mathematics']);
        $version = SyllabusVersion::query()->create([
            'board_id' => $board->id,
            'grade_level_id' => $grade->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
        ]);

        return SyllabusChapter::query()->create([
            'syllabus_version_id' => $version->id,
            'chapter_number' => '7',
            'name' => 'Finding The Unknown',
            'sort_order' => 7,
        ]);
    }
}
