<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Board;
use App\Models\GradeLevel;
use App\Models\MmwpCase;
use App\Models\MmwpPart;
use App\Models\Question;
use App\Models\SetAssignment;
use App\Models\StudentEnrollment;
use App\Models\StudentMmwpProgress;
use App\Models\Subject;
use App\Models\SyllabusChapter;
use App\Models\SyllabusTopic;
use App\Models\SyllabusVersion;
use App\Models\User;
use App\Models\Worksheet;
use App\Support\AnswerValidationService;
use App\Support\PracticeSetScope;
use App\Support\PracticeSetTier;
use App\Support\QuestionBankPurpose;
use App\Support\QuestionMethodHint;
use App\Support\WorksheetDeliveryMode;
use App\Support\WorksheetPurpose;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

class MmwpService
{
    public const WORKSHEET_NOTES = 'mmwp';

    public function __construct(
        private AnswerValidationService $answers,
        private QuestionDiagramService $diagrams,
    ) {}

    /**
     * @param  array{total?: int, focus?: string, figures?: bool, class_label?: string, chapter_label?: string}  $options
     */
    public function cursorPrompt(?SyllabusChapter $chapter, array $options = []): string
    {
        $total = max(1, min(12, (int) ($options['total'] ?? 5)));
        $focus = trim((string) ($options['focus'] ?? ''));
        $figures = (bool) ($options['figures'] ?? false);
        $chapter?->loadMissing(['topics', 'syllabusVersion.board', 'syllabusVersion.gradeLevel', 'syllabusVersion.academicYear']);

        $version = $chapter?->syllabusVersion;
        $classLabel = trim((string) ($options['class_label'] ?? $version?->gradeLevel?->name ?? 'Class'));
        $chapterLabel = trim((string) ($options['chapter_label'] ?? ($chapter
            ? $this->chapterLabel($chapter)
            : 'Chapter')));

        $topics = $chapter?->topics?->pluck('name')->filter()->values()->all() ?? [];
        $topicLine = $topics !== []
            ? '- Prefer these chapter topics when tagging: '.implode('; ', $topics)
            : '- Tag each case with a short topic from the chapter';
        $focusLine = $focus !== '' ? "\n- Extra focus from the teacher: {$focus}" : '';
        $stemRule = $figures
            ? '- Stem is a short real-life paragraph (shop, school, travel, farm, festival, sports, kitchen, bank). Each case MUST use a figure. Start the stem with "In the figure," and describe only the real-life setting; the labelled lengths and angles stay on the figure.'
            : '- Stem is a short real-life paragraph (shop, school, travel, farm, festival, sports, kitchen, bank). No diagram required.';
        $figureRules = $figures ? $this->figurePromptBlock($total) : '';
        $figureJson = $figures
            ? <<<'JSON'

      "needs_diagram": true,
      "diagram_file": "case1.png",
      "figure_spec": "Draw parallelogram ABCD. Label AB = 18 m, AD = 11 m, angle A = 70 degrees. Do not write the answers on the figure.",
JSON
            : '';

        return <<<PROMPT
You are writing MentorMaths Word Problems (MMWP) — school-exam case studies, not one-line drills.

Schools now set 4-mark case questions: one real-life stem, then sub-parts (i), (ii), (iii) with OR choices. Teachers already generate such papers with AI. MentorMaths converts that pattern into fill-in-the-blank practice that stays on ONE screen.

Return ONLY valid JSON (no markdown fences).

Context:
- Product: MentorMaths MMWP
- Class: {$classLabel}
- Chapter: {$chapterLabel}
- Create exactly {$total} MMWP cases
- Each case is one word-problem situation with 3 or 4 fill-in-the-blank parts
{$topicLine}{$focusLine}

CASE RULES:
{$stemRule}
- After the stem, write "Based on the above information:" then parts (i), (ii), (iii). Part (iii) may be one blank, not an OR pair.
- Every part MUST contain exactly one blank shown as ____
- The student fills the blank; they do not write a paragraph.
- Convert "give reason" into a fill-blank such as "105 sheep is ____ (Yes/No)" or "The concept is ____".
- Convert expressions into fill-blanks: "The cost expression is ____".
- Use class-appropriate numbers. Class 4–5: whole numbers. Class 6–8: integers, fractions, or simple expressions in x.
- Mix difficulty: at least one Easy, two Medium, and two Hard when total is 5.
- Numbers must be consistent. Recalculate every answer.
- Do not copy a published school paper word-for-word. Make a fresh situation.
{$figureRules}

ANSWER RULES:
- answer_format is integer, decimal, fraction, or text
- correct_answer is the bare answer only: "30", "7.5", "2/3", "Yes", "No", "LCM", "75x+375"
- For expressions, omit spaces in correct_answer
- method_hint is theory only — no final answer
- explanation shows working and ends with the same value as correct_answer
- marks: 1 for (i)/(ii), 2 for (iii) when the working is longer

JSON format:
{
  "cases": [
    {
      "title": "Short case title",
      "topic": "Chapter topic",
      "difficulty": "Medium",{$figureJson}
      "stem": "A real-life paragraph with the given data.",
      "parts": [
        {
          "label": "(i)",
          "question": "The smallest number is ____.",
          "answer_format": "integer",
          "correct_answer": "30",
          "method_hint": "Find the LCM of the group sizes.",
          "explanation": "LCM of 2, 3 and 5 is 30.",
          "marks": 1
        }
      ]
    }
  ]
}
PROMPT;
    }

    private function figurePromptBlock(int $total): string
    {
        $last = 'case'.$total.'.png';

        return <<<PROMPT

FIGURE / ZIP RULES:
- Every case needs a figure. Set "needs_diagram": true and "diagram_file": "caseN.png" (case 1 is case1.png, case 2 is case2.png, … last is {$last}).
- Add "figure_spec": exact drawing instructions — shape, vertex letters, labelled lengths and angles, parallel marks. Do not write the answers on the figure.
- Questions may say "In the figure" and must still contain exactly one ____ blank.
- After the JSON is ready: draw each PNG from figure_spec, put cases.json plus case1.png … {$last} in one folder, zip that folder, then upload the zip on the MMWP page. Do not paste JSON alone for figure sums.
PROMPT;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseImport(string $raw): array
    {
        $json = trim($raw);
        $json = preg_replace('/^\xEF\xBB\xBF/', '', $json) ?? $json;
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $json, $match) === 1) {
            $json = trim($match[1]);
        }

        $data = json_decode($json, true);
        if (! is_array($data)) {
            if (preg_match('/\{\s*"cases"\s*:\s*\[[\s\S]*\]\s*\}/', $json, $match) === 1) {
                $data = json_decode($match[0], true);
            } elseif (preg_match('/\[[\s\S]*\]/', $json, $match) === 1) {
                $data = json_decode($match[0], true);
            }
        }
        if (is_array($data) && array_is_list($data)) {
            $data = ['cases' => $data];
        }
        if (! is_array($data) || ! is_array($data['cases'] ?? null) || $data['cases'] === []) {
            $reason = json_last_error() !== JSON_ERROR_NONE ? ' '.json_last_error_msg().'.' : '';
            throw new InvalidArgumentException('Paste MMWP JSON with a "cases" array.'.$reason);
        }

        $cases = [];
        foreach (array_values($data['cases']) as $index => $case) {
            if (! is_array($case)) {
                throw new InvalidArgumentException('Case '.($index + 1).' is not an object.');
            }
            $title = trim((string) ($case['title'] ?? ''));
            $stem = trim((string) ($case['stem'] ?? $case['situation'] ?? ''));
            $parts = [];
            if (is_array($case['parts'] ?? null)) {
                $parts = $case['parts'];
            } elseif (is_array($case['questions'] ?? null)) {
                $parts = $case['questions'];
            }
            if ($title === '' || $stem === '') {
                throw new InvalidArgumentException('Case '.($index + 1).' needs a title and a stem.');
            }
            if (count($parts) < 2) {
                throw new InvalidArgumentException('Case '.($index + 1).' needs at least 2 fill-blank parts.');
            }

            $cleanParts = [];
            foreach (array_values($parts) as $partIndex => $part) {
                if (! is_array($part)) {
                    throw new InvalidArgumentException('Case '.($index + 1).' part '.($partIndex + 1).' is invalid.');
                }
                $question = $this->normalizeBlank(trim((string) ($part['question'] ?? $part['question_text'] ?? '')));
                $rawAnswer = $part['correct_answer'] ?? $part['answer'] ?? '';
                $answer = is_scalar($rawAnswer) ? trim((string) $rawAnswer) : '';
                $format = $this->normalizeAnswerFormat((string) ($part['answer_format'] ?? 'integer'));
                if ($question === '' || $answer === '') {
                    throw new InvalidArgumentException('Case '.($index + 1).' part '.($partIndex + 1).' needs a question and answer.');
                }
                if (! str_contains($question, '____')) {
                    throw new InvalidArgumentException('Case '.($index + 1).' part '.($partIndex + 1).' must include ____.');
                }
                if (! in_array($format, ['integer', 'decimal', 'fraction', 'text'], true)) {
                    throw new InvalidArgumentException('Case '.($index + 1).' part '.($partIndex + 1).' has an unknown answer_format.');
                }
                if (mb_strlen($answer) > 255) {
                    throw new InvalidArgumentException('Case '.($index + 1).' part '.($partIndex + 1).' answer is too long.');
                }
                $cleanParts[] = [
                    'part_label' => mb_substr(trim((string) ($part['label'] ?? $part['part_label'] ?? '('.($partIndex + 1).')')), 0, 40),
                    'question_text' => $question,
                    'answer_format' => $format,
                    'correct_answer' => $answer,
                    'decimal_places' => isset($part['decimal_places']) ? (int) $part['decimal_places'] : null,
                    'method_hint' => trim((string) ($part['method_hint'] ?? '')),
                    'explanation' => trim((string) ($part['explanation'] ?? '')),
                    'marks' => max(1, (int) ($part['marks'] ?? 1)),
                ];
            }

            $needsDiagram = filter_var($case['needs_diagram'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || trim((string) ($case['diagram_file'] ?? '')) !== '';

            $cases[] = [
                'title' => mb_substr($title, 0, 255),
                'topic' => mb_substr(trim((string) ($case['topic'] ?? '')), 0, 255),
                'difficulty' => mb_substr(trim((string) ($case['difficulty'] ?? 'Medium')) ?: 'Medium', 0, 20),
                'stem' => $stem,
                'needs_diagram' => $needsDiagram,
                'diagram_file' => mb_substr(trim((string) ($case['diagram_file'] ?? '')), 0, 120),
                'diagram_source_path' => null,
                'parts' => $cleanParts,
            ];
        }

        return $cases;
    }

    /**
     * @return array{cases: list<array<string, mixed>>, temp_dir: string}
     */
    public function parseZip(UploadedFile $zip): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new InvalidArgumentException('Zip support is not enabled on this server.');
        }

        $tempDir = storage_path('app/temp/mmwp-import-'.Str::uuid());
        File::ensureDirectoryExists($tempDir);

        $archive = new ZipArchive;
        $opened = $archive->open($zip->getRealPath());
        if ($opened !== true) {
            $this->cleanupTempDir($tempDir);
            throw new InvalidArgumentException('Could not open the zip file.');
        }
        if (! $archive->extractTo($tempDir)) {
            $archive->close();
            $this->cleanupTempDir($tempDir);
            throw new InvalidArgumentException('Could not extract the zip file.');
        }
        $archive->close();

        try {
            $jsonPath = $this->findCasesJson($tempDir);
            if ($jsonPath === null) {
                throw new InvalidArgumentException('Zip must contain cases.json (or any .json file with a "cases" array).');
            }
            $json = file_get_contents($jsonPath);
            if ($json === false) {
                throw new InvalidArgumentException('Could not read JSON from the zip file.');
            }

            $cases = $this->parseImport($json);
            $images = $this->collectZipImages($tempDir);

            foreach ($cases as $index => $case) {
                $path = $this->resolveCaseDiagram($case, $index, $images);
                $needs = (bool) ($case['needs_diagram'] ?? false) || $path !== null;
                if ($needs && $path === null) {
                    $name = $case['diagram_file'] !== '' ? $case['diagram_file'] : 'case'.($index + 1).'.png';
                    throw new InvalidArgumentException('Case '.($index + 1).' needs figure '.$name.' in the zip.');
                }
                $cases[$index]['needs_diagram'] = $needs;
                $cases[$index]['diagram_source_path'] = $path;
            }

            return [
                'cases' => $cases,
                'temp_dir' => $tempDir,
            ];
        } catch (Throwable $e) {
            $this->cleanupTempDir($tempDir);
            throw $e;
        }
    }

    public function cleanupTempDir(?string $directory): void
    {
        if (is_string($directory) && $directory !== '' && is_dir($directory)) {
            File::deleteDirectory($directory);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     */
    public function casesNeedFigures(array $cases): bool
    {
        foreach ($cases as $case) {
            if (! empty($case['needs_diagram'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @return list<array<string, mixed>>
     */
    public function withoutFigureRequirements(array $cases): array
    {
        foreach ($cases as $index => $case) {
            $cases[$index]['needs_diagram'] = false;
            $cases[$index]['diagram_file'] = '';
            $cases[$index]['diagram_source_path'] = null;
        }

        return $cases;
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @return list<MmwpCase>
     */
    public function saveCases(array $cases, SyllabusChapter $chapter, ?int $userId, ?int $testNumber = null): array
    {
        $chapter->loadMissing('syllabusVersion.gradeLevel');
        if (! $chapter->syllabusVersion?->grade_level_id) {
            throw new InvalidArgumentException('Choose the class chapter before saving MMWP cases.');
        }

        return DB::transaction(function () use ($cases, $chapter, $userId, $testNumber) {
            $testNumber = $testNumber ?: $this->nextTestNumber($chapter);
            $saved = [];
            $sort = (int) MmwpCase::query()->max('sort_order');

            foreach ($cases as $case) {
                $sort++;
                $slug = $this->uniqueSlug($case['title']);
                $row = MmwpCase::query()->create([
                    'slug' => $slug,
                    'grade_level_id' => $chapter->syllabusVersion->grade_level_id,
                    'syllabus_chapter_id' => $chapter->id,
                    'class_label' => $chapter->syllabusVersion->gradeLevel?->name,
                    'chapter_label' => $this->chapterLabel($chapter),
                    'topic' => $case['topic'] ?: null,
                    'title' => $case['title'],
                    'stem' => $case['stem'],
                    'difficulty' => $case['difficulty'],
                    'status' => MmwpCase::STATUS_PUBLISHED,
                    'sort_order' => $sort,
                    'test_number' => $testNumber,
                    'created_by' => $userId,
                ]);

                foreach ($case['parts'] as $partIndex => $part) {
                    $row->parts()->create([
                        ...$part,
                        'part_label' => mb_substr((string) ($part['part_label'] ?? '('.($partIndex + 1).')'), 0, 40),
                        'sort_order' => $partIndex + 1,
                    ]);
                }

                if (! empty($case['diagram_source_path']) && is_file((string) $case['diagram_source_path'])) {
                    $this->attachCaseDiagram($row, (string) $case['diagram_source_path']);
                }

                $saved[] = $row->load('parts');
            }

            $this->syncChapterTests($chapter, $userId);

            return $saved;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function editPayload(MmwpCase $case): array
    {
        $case->loadMissing('parts');

        return [
            'id' => $case->id,
            'title' => $case->title,
            'topic' => $case->topic,
            'stem' => $case->stem,
            'diagram_url' => $case->diagram_url,
            'difficulty' => $case->difficulty,
            'class_label' => $case->class_label,
            'chapter_label' => $case->chapter_label,
            'test_number' => $case->test_number,
            'syllabus_chapter_id' => $case->syllabus_chapter_id,
            'parts' => $case->parts->map(fn (MmwpPart $part) => [
                'id' => $part->id,
                'part_label' => $part->part_label,
                'question_text' => $part->question_text,
                'answer_format' => $part->answer_format,
                'answer_format_label' => $this->answers->formatLabel($part->answer_format),
                'correct_answer' => $part->correct_answer,
                'decimal_places' => $part->decimal_places,
                'method_hint' => $part->method_hint,
                'explanation' => $part->explanation,
                'marks' => $part->marks,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCase(MmwpCase $case, array $data): MmwpCase
    {
        $title = trim((string) ($data['title'] ?? ''));
        $stem = trim((string) ($data['stem'] ?? ''));
        $partsInput = is_array($data['parts'] ?? null) ? array_values($data['parts']) : [];

        if ($title === '' || $stem === '') {
            throw new InvalidArgumentException('The word problem needs a title and a stem.');
        }

        $case->loadMissing('parts');
        $existing = $case->parts->keyBy('id');
        if ($partsInput === [] || count($partsInput) !== $existing->count()) {
            throw new InvalidArgumentException('Keep every part of this word problem when saving.');
        }

        $cleanParts = [];
        foreach ($partsInput as $index => $partData) {
            if (! is_array($partData)) {
                throw new InvalidArgumentException('Part '.($index + 1).' is invalid.');
            }

            $partId = (int) ($partData['id'] ?? 0);
            if (! $existing->has($partId)) {
                throw new InvalidArgumentException('Part '.($index + 1).' does not belong to this word problem.');
            }

            $question = $this->normalizeBlank(trim((string) ($partData['question_text'] ?? $partData['question'] ?? '')));
            $rawAnswer = $partData['correct_answer'] ?? $partData['answer'] ?? '';
            $answer = is_scalar($rawAnswer) ? trim((string) $rawAnswer) : '';
            $format = $this->normalizeAnswerFormat((string) ($partData['answer_format'] ?? 'integer'));

            if ($question === '' || $answer === '') {
                throw new InvalidArgumentException('Part '.($index + 1).' needs a question and an answer.');
            }
            if (! str_contains($question, '____')) {
                throw new InvalidArgumentException('Part '.($index + 1).' must include ____.');
            }
            if (! in_array($format, ['integer', 'decimal', 'fraction', 'text'], true)) {
                throw new InvalidArgumentException('Part '.($index + 1).' has an unknown answer kind.');
            }
            if (mb_strlen($answer) > 255) {
                throw new InvalidArgumentException('Part '.($index + 1).' answer is too long.');
            }

            $decimalPlaces = $partData['decimal_places'] ?? null;
            $cleanParts[] = [
                'id' => $partId,
                'part_label' => mb_substr(trim((string) ($partData['part_label'] ?? $existing[$partId]->part_label)), 0, 40),
                'question_text' => $question,
                'answer_format' => $format,
                'correct_answer' => $answer,
                'decimal_places' => $decimalPlaces === null || $decimalPlaces === '' ? null : (int) $decimalPlaces,
                'method_hint' => trim((string) ($partData['method_hint'] ?? '')),
                'explanation' => trim((string) ($partData['explanation'] ?? '')),
                'marks' => max(1, (int) ($partData['marks'] ?? 1)),
            ];
        }

        return DB::transaction(function () use ($case, $title, $stem, $data, $cleanParts) {
            $case->update([
                'title' => mb_substr($title, 0, 255),
                'topic' => mb_substr(trim((string) ($data['topic'] ?? '')), 0, 255) ?: null,
                'difficulty' => mb_substr(trim((string) ($data['difficulty'] ?? $case->difficulty)) ?: 'Medium', 0, 20),
                'stem' => $stem,
            ]);

            foreach ($cleanParts as $partData) {
                $partId = $partData['id'];
                unset($partData['id']);
                $part = MmwpPart::query()->whereKey($partId)->where('mmwp_case_id', $case->id)->first();
                $part?->update($partData);
            }

            $case->refresh()->load('parts');

            if ($case->syllabus_chapter_id) {
                $chapter = SyllabusChapter::query()->find($case->syllabus_chapter_id);
                if ($chapter) {
                    $this->syncChapterTests($chapter, $case->created_by);
                }
            }

            return $case;
        });
    }

    public function linkCase(MmwpCase $case, SyllabusChapter $chapter): MmwpCase
    {
        $chapter->loadMissing('syllabusVersion.gradeLevel');
        if (! $chapter->syllabusVersion?->grade_level_id) {
            throw new InvalidArgumentException('Choose the class chapter before saving this MMWP case.');
        }

        $case->update([
            'test_number' => (int) $case->syllabus_chapter_id === (int) $chapter->id ? $case->test_number : 1,
            'grade_level_id' => $chapter->syllabusVersion->grade_level_id,
            'syllabus_chapter_id' => $chapter->id,
            'class_label' => $chapter->syllabusVersion->gradeLevel?->name,
            'chapter_label' => $this->chapterLabel($chapter),
        ]);

        $this->syncChapterTests($chapter, $case->created_by);

        return $case->refresh();
    }

    public function linkUnlinkedCases(SyllabusChapter $chapter): int
    {
        $chapter->loadMissing('syllabusVersion.gradeLevel');
        if (! $chapter->syllabusVersion?->grade_level_id) {
            throw new InvalidArgumentException('Choose the class chapter before saving these MMWP cases.');
        }

        $saved = MmwpCase::query()
            ->whereNull('syllabus_chapter_id')
            ->update([
                'grade_level_id' => $chapter->syllabusVersion->grade_level_id,
                'syllabus_chapter_id' => $chapter->id,
                'class_label' => $chapter->syllabusVersion->gradeLevel?->name,
                'chapter_label' => $this->chapterLabel($chapter),
                'updated_at' => now(),
            ]);

        $this->syncChapterTests($chapter);

        return $saved;
    }

    /**
     * @param  list<int>  $chapterIds
     */
    public function ensureChapterTests(array $chapterIds): void
    {
        $chapterIds = array_values(array_unique(array_filter(array_map('intval', $chapterIds))));
        if ($chapterIds === [] || ! $this->chapterTestSchemaReady()) {
            return;
        }

        $chapterIdsWithCases = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->whereIn('syllabus_chapter_id', $chapterIds)
            ->distinct()
            ->pluck('syllabus_chapter_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $chapterIdsWithWorksheets = Worksheet::query()
            ->where('scope', PracticeSetScope::CHAPTER)
            ->where('notes', self::WORKSHEET_NOTES)
            ->whereIn('syllabus_chapter_id', $chapterIds)
            ->pluck('syllabus_chapter_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $syncIds = array_values(array_unique([...$chapterIdsWithCases, ...$chapterIdsWithWorksheets]));

        if ($syncIds === []) {
            return;
        }

        $chapters = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel', 'topics'])
            ->whereIn('id', $syncIds)
            ->get();

        foreach ($chapters as $chapter) {
            try {
                $this->syncChapterTests($chapter);
            } catch (Throwable $e) {
                Log::warning('MMWP chapter test sync failed.', [
                    'syllabus_chapter_id' => $chapter->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    private function chapterTestSchemaReady(): bool
    {
        return Schema::hasTable('mmwp_parts')
            && Schema::hasColumn('questions', 'mmwp_part_id')
            && Schema::hasColumn('mmwp_cases', 'test_number')
            && Schema::hasColumn('worksheets', 'mmwp_test_number');
    }

    public function nextTestNumber(SyllabusChapter $chapter): int
    {
        return (int) MmwpCase::query()->where('syllabus_chapter_id', $chapter->id)->max('test_number') + 1;
    }

    /**
     * Regroup the chapter's word problems into tests of the given size, in saved order.
     */
    public function splitChapterTests(SyllabusChapter $chapter, int $size, ?int $userId = null): int
    {
        $size = max(1, $size);
        $cases = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->where('syllabus_chapter_id', $chapter->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        DB::transaction(function () use ($cases, $size) {
            foreach ($cases->values() as $index => $case) {
                $case->update(['test_number' => intdiv($index, $size) + 1]);
            }
        });

        $this->syncChapterTests($chapter, $userId);

        return (int) ceil($cases->count() / $size);
    }

    /**
     * @return list<array{number: int, cases_count: int, blank_count: int, set_code: ?string}>
     */
    public function testSummaries(SyllabusChapter $chapter): array
    {
        $codes = Worksheet::query()
            ->where('scope', PracticeSetScope::CHAPTER)
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('notes', self::WORKSHEET_NOTES)
            ->get(['mmwp_test_number', 'set_code'])
            ->mapWithKeys(fn (Worksheet $worksheet) => [(int) ($worksheet->mmwp_test_number ?: 1) => $worksheet->set_code]);

        return MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->where('syllabus_chapter_id', $chapter->id)
            ->withCount('parts')
            ->get()
            ->groupBy('test_number')
            ->sortKeys()
            ->map(fn (Collection $cases, $number) => [
                'number' => (int) $number,
                'cases_count' => $cases->count(),
                'blank_count' => (int) $cases->sum('parts_count'),
                'set_code' => $codes->get((int) $number),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, Worksheet> published word-problem tests keyed by test number
     */
    public function syncChapterTests(SyllabusChapter $chapter, ?int $userId = null): array
    {
        $chapter->loadMissing(['syllabusVersion.gradeLevel', 'topics']);

        $existing = Worksheet::query()
            ->where('scope', PracticeSetScope::CHAPTER)
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('notes', self::WORKSHEET_NOTES)
            ->orderBy('id')
            ->get();

        if (! $this->chapterTestSchemaReady()) {
            return $existing->isEmpty() ? [] : [1 => $existing->first()];
        }

        $numbers = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->where('syllabus_chapter_id', $chapter->id)
            ->distinct()
            ->pluck('test_number')
            ->merge($existing->map(fn (Worksheet $worksheet) => $worksheet->mmwp_test_number ?: 1))
            ->map(fn ($number) => (int) $number)
            ->unique()
            ->sort();

        $tests = [];
        foreach ($numbers as $number) {
            $worksheet = $this->syncTest($chapter, $number, $userId);
            if ($worksheet && $worksheet->status === Worksheet::STATUS_PUBLISHED) {
                $tests[$number] = $worksheet;
            }
        }

        return $tests;
    }

    private function syncTest(SyllabusChapter $chapter, int $testNumber, ?int $userId = null): ?Worksheet
    {
        $cases = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('test_number', $testNumber)
            ->with('parts')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $worksheet = Worksheet::query()
            ->where('scope', PracticeSetScope::CHAPTER)
            ->where('syllabus_chapter_id', $chapter->id)
            ->where('notes', self::WORKSHEET_NOTES)
            ->where(function ($query) use ($testNumber) {
                $query->where('mmwp_test_number', $testNumber);
                if ($testNumber === 1) {
                    $query->orWhereNull('mmwp_test_number');
                }
            })
            ->orderBy('id')
            ->first();

        if ($cases->isEmpty()) {
            if ($worksheet && $worksheet->status === Worksheet::STATUS_PUBLISHED) {
                $worksheet->update(['status' => Worksheet::STATUS_DRAFT]);
            }

            return null;
        }

        if (! $chapter->syllabusVersion?->grade_level_id) {
            return $worksheet;
        }

        $partCount = $cases->sum(fn (MmwpCase $case) => $case->parts->count());
        if ($partCount === 0) {
            return $worksheet;
        }

        $partIds = $cases->flatMap->parts->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $title = 'MMWP word problems · Test '.$testNumber.' ('.$partCount.' blanks)';

        $latestCaseTouch = $cases->max(fn (MmwpCase $case) => optional($case->updated_at)?->timestamp ?? 0);
        $latestPartTouch = $cases->flatMap->parts->max(fn (MmwpPart $part) => optional($part->updated_at)?->timestamp ?? 0);
        if (
            $worksheet
            && $worksheet->status === Worksheet::STATUS_PUBLISHED
            && $worksheet->questions()->pluck('questions.mmwp_part_id')->map(fn ($id) => (int) $id)->sort()->values()->all() === $partIds
            && (optional($worksheet->updated_at)?->timestamp ?? 0) >= max($latestCaseTouch, $latestPartTouch)
            && $this->worksheetMatchesParts($worksheet, $cases)
        ) {
            return $worksheet;
        }

        $topic = $this->topicForChapter($chapter);
        $userId = $userId ?: $cases->first()?->created_by;

        $worksheet = DB::transaction(function () use ($chapter, $cases, $worksheet, $topic, $userId, $title, $testNumber) {
            if (! $worksheet) {
                $setNumber = app(PracticeSetService::class)->nextChapterSetNumber((int) $chapter->id);
                $setCode = app(PracticeSetCodeService::class)->generateChapterTest($chapter);
                $worksheet = Worksheet::query()->create([
                    'title' => $title,
                    'mmwp_test_number' => $testNumber,
                    'set_number' => $setNumber,
                    'set_code' => $setCode,
                    'tier' => PracticeSetTier::CHAPTER_TEST,
                    'scope' => PracticeSetScope::CHAPTER,
                    'syllabus_chapter_id' => $chapter->id,
                    'syllabus_topic_id' => null,
                    'purpose' => WorksheetPurpose::STANDARD,
                    'delivery_mode' => WorksheetDeliveryMode::ONLINE,
                    'notes' => self::WORKSHEET_NOTES,
                    'status' => Worksheet::STATUS_PUBLISHED,
                    'created_by' => $userId,
                ]);
            } else {
                $worksheet->update([
                    'title' => $title,
                    'mmwp_test_number' => $testNumber,
                    'status' => Worksheet::STATUS_PUBLISHED,
                ]);
            }

            $hasAttempts = SetAssignment::query()
                ->where('worksheet_id', $worksheet->id)
                ->whereHas('attempts')
                ->exists();

            $keptQuestionIds = [];
            $sort = 0;

            foreach ($cases as $case) {
                $caseTopic = $this->topicForCase($chapter, $case, $topic);
                foreach ($case->parts as $part) {
                    $sort++;
                    $question = Question::query()->where('mmwp_part_id', $part->id)->first();
                    $payload = [
                        'syllabus_topic_id' => $caseTopic->id,
                        'mmwp_part_id' => $part->id,
                        'type' => Question::TYPE_FILL_IN_BLANK,
                        'question_text' => $this->questionTextForPart($case, $part),
                        'explanation' => QuestionMethodHint::sanitizeExplanation($part->explanation),
                        'method_hint' => filled($part->method_hint) ? trim((string) $part->method_hint) : null,
                        'difficulty' => $case->difficulty,
                        'source' => Question::SOURCE_AI,
                        'bank_purpose' => QuestionBankPurpose::CHAPTER_TEST,
                        'created_by' => $userId,
                    ];

                    if ($question) {
                        $question->update($payload);
                    } else {
                        $question = Question::query()->create($payload);
                    }

                    $question->blankAnswer()->updateOrCreate(
                        ['question_id' => $question->id],
                        [
                            'answer_format' => $part->answer_format,
                            'correct_answer' => $part->correct_answer,
                            'decimal_places' => $part->decimal_places,
                        ],
                    );

                    $this->syncQuestionDiagram($question, $case);

                    $keptQuestionIds[] = $question->id;
                    $worksheet->questions()->syncWithoutDetaching([
                        $question->id => ['sort_order' => $sort],
                    ]);
                    $worksheet->questions()->updateExistingPivot($question->id, ['sort_order' => $sort]);
                }
            }

            $staleIds = $worksheet->questions()
                ->whereNotIn('questions.id', $keptQuestionIds ?: [0])
                ->pluck('questions.id')
                ->all();

            if ($staleIds !== []) {
                $worksheet->questions()->detach($staleIds);
                if (! $hasAttempts) {
                    Question::query()
                        ->whereIn('id', $staleIds)
                        ->whereNotNull('mmwp_part_id')
                        ->whereNotIn('mmwp_part_id', MmwpPart::query()
                            ->whereIn('mmwp_case_id', MmwpCase::query()
                                ->where('status', MmwpCase::STATUS_PUBLISHED)
                                ->where('syllabus_chapter_id', $chapter->id)
                                ->select('id'))
                            ->select('id'))
                        ->delete();
                }
            }

            return $worksheet->fresh();
        });

        $this->assignChapterTest($worksheet);

        return $worksheet;
    }

    private function assignChapterTest(?Worksheet $worksheet): void
    {
        if (! $worksheet || $worksheet->status !== Worksheet::STATUS_PUBLISHED) {
            return;
        }

        app(ClassCoverageService::class)->assignNewWorksheetDueToday($worksheet);
    }

    private function topicForChapter(SyllabusChapter $chapter): SyllabusTopic
    {
        $topic = $chapter->topics->sortBy('sort_order')->first()
            ?? $chapter->topics()->orderBy('sort_order')->orderBy('id')->first();

        if ($topic) {
            return $topic;
        }

        $topic = SyllabusTopic::query()->create([
            'syllabus_chapter_id' => $chapter->id,
            'name' => $chapter->name ?: 'Word problems',
            'sort_order' => 1,
        ]);
        $chapter->setRelation('topics', collect([$topic]));

        return $topic;
    }

    private function topicForCase(SyllabusChapter $chapter, MmwpCase $case, SyllabusTopic $fallback): SyllabusTopic
    {
        $name = trim((string) $case->topic);
        if ($name === '') {
            return $fallback;
        }

        $match = $chapter->topics->first(
            fn (SyllabusTopic $topic) => strcasecmp((string) $topic->name, $name) === 0
        );

        return $match ?: $fallback;
    }

    /**
     * @param  Collection<int, MmwpCase>  $cases
     */
    private function worksheetMatchesParts(Worksheet $worksheet, Collection $cases): bool
    {
        $questions = $worksheet->questions()->with('blankAnswer')->get()->keyBy(fn (Question $question) => (int) $question->mmwp_part_id);
        $partCount = 0;

        foreach ($cases as $case) {
            foreach ($case->parts as $part) {
                $partCount++;
                $question = $questions->get((int) $part->id);
                if (! $question) {
                    return false;
                }
                if ((string) $question->question_text !== $this->questionTextForPart($case, $part)) {
                    return false;
                }
                if ((string) ($question->blankAnswer?->correct_answer ?? '') !== (string) $part->correct_answer) {
                    return false;
                }
                if ((string) ($question->blankAnswer?->answer_format ?? '') !== (string) $part->answer_format) {
                    return false;
                }
                if ($this->diagramStamp($case->diagram_path) !== $this->diagramStamp($question->diagram_path)) {
                    return false;
                }
            }
        }

        return $questions->count() === $partCount;
    }

    private function questionTextForPart(MmwpCase $case, MmwpPart $part): string
    {
        $label = trim((string) $part->part_label);
        $question = trim((string) $part->question_text);

        return trim($case->title."\n".$case->stem."\n\nBased on the above information:\n".($label !== '' ? $label.' ' : '').$question);
    }

    public function chapterLabel(SyllabusChapter $chapter): string
    {
        $number = trim((string) $chapter->chapter_number);
        $alreadyNumbered = preg_match('/(?:^|[\s\-])ch(?:apter)?\.?\s*-?\s*\d+/i', $number) === 1
            || preg_match('/^ch\d/i', $number) === 1;
        $prefix = $alreadyNumbered ? $number : 'Ch '.$number;

        return mb_substr(trim($prefix.' · '.$chapter->name), 0, 255);
    }

    /**
     * @return Collection<int, MmwpCase>
     */
    public function catalogFor(?User $user, ?int $chapterId = null, ?int $gradeLevelId = null): Collection
    {
        $query = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->withCount('parts')
            ->when($chapterId, fn ($inner) => $inner->where('syllabus_chapter_id', $chapterId))
            ->orderBy('sort_order')
            ->orderBy('id');

        $gradeId = $user?->isStudent() ? $this->studentGradeId($user) : $gradeLevelId;
        if ($user?->isStudent() || $gradeId) {
            $gradeName = $gradeId
                ? (string) GradeLevel::query()->whereKey($gradeId)->value('name')
                : '';
            $query->where(function ($inner) use ($gradeId, $gradeName) {
                if ($gradeId) {
                    $inner->where('grade_level_id', $gradeId);
                }
                if ($gradeName !== '') {
                    $inner->orWhere(function ($fallback) use ($gradeName) {
                        $fallback->whereNull('grade_level_id')
                            ->where('class_label', $gradeName);
                    });
                }
                if (! $gradeId && $gradeName === '') {
                    $inner->whereRaw('1 = 0');
                }
            });
        }

        return $query->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogSetsFor(?User $user, ?int $chapterId = null, ?int $gradeLevelId = null): array
    {
        $cases = $this->catalogFor($user, $chapterId, $gradeLevelId)
            ->filter(fn (MmwpCase $case) => $case->syllabus_chapter_id !== null)
            ->groupBy(fn (MmwpCase $case) => (int) $case->syllabus_chapter_id);

        $chapterIds = $cases->keys()->map(fn ($id) => (int) $id)->all();
        $this->ensureChapterTests($chapterIds);

        $chapters = SyllabusChapter::query()
            ->with(['syllabusVersion.gradeLevel', 'syllabusVersion.board'])
            ->whereIn('id', $chapterIds ?: [0])
            ->get()
            ->keyBy('id');

        $sets = [];
        foreach ($cases as $syllabusChapterId => $chapterCases) {
            $chapter = $chapters->get((int) $syllabusChapterId);
            if (! $chapter) {
                continue;
            }

            $first = $chapterCases->first();
            foreach ($this->testSummaries($chapter) as $test) {
                $sets[] = [
                    'chapter_id' => (int) $chapter->id,
                    'test_number' => $test['number'],
                    'class_label' => $chapter->syllabusVersion?->gradeLevel?->name ?: $first?->class_label,
                    'board_label' => $chapter->syllabusVersion?->board?->code,
                    'chapter_label' => $this->chapterLabel($chapter),
                    'case_count' => $test['cases_count'],
                    'blank_count' => $test['blank_count'],
                    'set_code' => $test['set_code'],
                    'open_url' => route('student.mmwp.chapter', ['syllabusChapter' => $chapter, 'test' => $test['number']]),
                ];
            }
        }

        usort($sets, function (array $left, array $right) {
            return [$left['class_label'], $left['chapter_label'], $left['test_number']]
                <=> [$right['class_label'], $right['chapter_label'], $right['test_number']];
        });

        return $sets;
    }

    public function openChapterSet(User $user, SyllabusChapter $chapter, ?int $testNumber = null): string
    {
        $chapter->loadMissing('syllabusVersion');
        $tests = $this->syncChapterTests($chapter, $user->id);
        $worksheet = $testNumber ? ($tests[$testNumber] ?? null) : (reset($tests) ?: null);
        abort_unless($worksheet, 404);

        if ($user->isAdmin()) {
            return route('admin.practice-sets.show', $worksheet);
        }

        if (! $user->isStudent()) {
            return route('admin.mmwp.index', ['syllabus_chapter_id' => $chapter->id]);
        }

        abort_unless($this->studentGradeId($user) === (int) $chapter->syllabusVersion?->grade_level_id, 404);

        $enrollment = $user->student?->currentEnrollment();
        abort_unless($enrollment, 404);

        $assignment = SetAssignment::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('worksheet_id', $worksheet->id)
            ->where('revision_number', 0)
            ->whereNot('status', SetAssignment::STATUS_CANCELLED)
            ->orderByDesc('id')
            ->first();

        if (! $assignment) {
            $assignment = app(SetAssignmentService::class)->assign(
                $worksheet,
                $enrollment,
                $user,
                null,
                'Opened from chapter word problems',
            );
        }

        return route('student.assignments.show', $assignment);
    }

    /**
     * @param  list<int>  $chapterIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function casesForSyllabusChapters(array $chapterIds, ?User $user = null): array
    {
        $chapterIds = array_values(array_unique(array_filter(array_map('intval', $chapterIds))));
        if ($chapterIds === [] || ! Schema::hasTable('mmwp_cases')) {
            return [];
        }

        $student = $user?->isStudent() === true;
        $rows = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->whereIn('syllabus_chapter_id', $chapterIds)
            ->withCount('parts')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $case) {
            $chapterId = (int) $case->syllabus_chapter_id;
            $grouped[$chapterId][] = [
                'id' => $case->id,
                'title' => mb_convert_encoding((string) $case->title, 'UTF-8', 'UTF-8'),
                'topic' => $case->topic !== null ? mb_convert_encoding((string) $case->topic, 'UTF-8', 'UTF-8') : null,
                'difficulty' => $case->difficulty,
                'parts_count' => $case->parts_count,
                'open_url' => $student
                    ? route('student.mmwp.show', $case)
                    : route('admin.mmwp.play', $case),
                'catalog_url' => $student
                    ? route('student.mmwp.catalog', ['chapter' => $chapterId])
                    : route('admin.mmwp.index', ['syllabus_chapter_id' => $chapterId]),
            ];
        }

        return $grouped;
    }

    /**
     * @return array{boards: list<array{id: int, code: string, name: string}>, grades: list<array{id: int, name: string, sort_order: int}>}
     */
    public function filterChoices(): array
    {
        return [
            'boards' => Board::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn (Board $board) => [
                    'id' => $board->id,
                    'code' => $board->code,
                    'name' => $board->name,
                ])
                ->values()
                ->all(),
            'grades' => GradeLevel::query()
                ->where('is_active', true)
                ->whereIn('sort_order', AdminGradeContext::CLASS_SORT_ORDERS)
                ->orderBy('sort_order')
                ->get(['id', 'name', 'sort_order'])
                ->map(fn (GradeLevel $grade) => [
                    'id' => $grade->id,
                    'name' => $grade->name,
                    'sort_order' => $grade->sort_order,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function chapterChoices(?int $boardId, ?int $gradeId): array
    {
        return $this->syllabusChapters($boardId, $gradeId)
            ->map(fn (SyllabusChapter $chapter) => [
                'id' => $chapter->id,
                'board_id' => $chapter->syllabusVersion?->board_id,
                'grade_level_id' => $chapter->syllabusVersion?->grade_level_id,
                'label' => trim(($chapter->syllabusVersion?->board?->code ?? '').' '
                    .($chapter->syllabusVersion?->gradeLevel?->name ?? '')
                    .' — '.$this->chapterLabel($chapter)),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     chapters: list<array<string, mixed>>,
     *     class_rows: list<array<string, mixed>>,
     *     done_count: int,
     *     pending_count: int,
     *     unlinked_count: int
     * }
     */
    public function coverageDashboard(?int $boardId, ?int $gradeId): array
    {
        $counts = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->whereNotNull('syllabus_chapter_id')
            ->selectRaw('syllabus_chapter_id, count(*) as cases_count')
            ->groupBy('syllabus_chapter_id')
            ->pluck('cases_count', 'syllabus_chapter_id');

        $unlinked = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->whereNull('syllabus_chapter_id')
            ->count();

        $chapters = $this->syllabusChapters($boardId, $gradeId)
            ->map(function (SyllabusChapter $chapter) use ($counts) {
                $casesCount = (int) ($counts[$chapter->id] ?? 0);

                return [
                    'id' => $chapter->id,
                    'board_id' => $chapter->syllabusVersion?->board_id,
                    'board_code' => $chapter->syllabusVersion?->board?->code,
                    'grade_level_id' => $chapter->syllabusVersion?->grade_level_id,
                    'class_label' => $chapter->syllabusVersion?->gradeLevel?->name,
                    'chapter_number' => $chapter->chapter_number,
                    'name' => $chapter->name,
                    'chapter_label' => $this->chapterLabel($chapter),
                    'cases_count' => $casesCount,
                    'status' => $casesCount > 0 ? 'done' : 'pending',
                ];
            })
            ->values();

        $classRows = [];
        if (! $gradeId) {
            $grouped = $chapters->groupBy(fn (array $row) => ($row['board_id'] ?? 0).'|'.($row['grade_level_id'] ?? 0));
            foreach ($grouped as $rows) {
                $first = $rows->first();
                $done = $rows->where('status', 'done')->count();
                $classRows[] = [
                    'board_id' => $first['board_id'],
                    'board_code' => $first['board_code'],
                    'grade_level_id' => $first['grade_level_id'],
                    'class_label' => $first['class_label'],
                    'chapters_count' => $rows->count(),
                    'done_count' => $done,
                    'pending_count' => $rows->count() - $done,
                    'cases_count' => $rows->sum('cases_count'),
                ];
            }
        }

        return [
            'chapters' => $gradeId ? $chapters->all() : [],
            'class_rows' => $classRows,
            'done_count' => $chapters->where('status', 'done')->count(),
            'pending_count' => $chapters->where('status', 'pending')->count(),
            'unlinked_count' => $unlinked,
        ];
    }

    /**
     * @return Collection<int, SyllabusChapter>
     */
    private function syllabusChapters(?int $boardId, ?int $gradeId): Collection
    {
        $year = AcademicYear::active();
        $mathsId = Subject::query()->where('code', 'MATHS')->value('id');

        $versionIds = SyllabusVersion::query()
            ->when($year, fn ($query) => $query->where('academic_year_id', $year->id))
            ->when($mathsId, fn ($query) => $query->where('subject_id', $mathsId))
            ->when($boardId, fn ($query) => $query->where('board_id', $boardId))
            ->when($gradeId, fn ($query) => $query->where('grade_level_id', $gradeId))
            ->pluck('id');

        if ($versionIds->isEmpty()) {
            return collect();
        }

        return SyllabusChapter::query()
            ->with(['syllabusVersion.board', 'syllabusVersion.gradeLevel'])
            ->whereIn('syllabus_version_id', $versionIds)
            ->get()
            ->sortBy(fn (SyllabusChapter $chapter) => sprintf(
                '%02d-%s-%s',
                (int) ($chapter->syllabusVersion?->gradeLevel?->sort_order ?? 99),
                $chapter->syllabusVersion?->board?->code ?? '',
                SyllabusChapter::orderKey((string) $chapter->chapter_number),
            ))
            ->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function coverageSummary(): array
    {
        $rows = MmwpCase::query()
            ->where('status', MmwpCase::STATUS_PUBLISHED)
            ->orderBy('class_label')
            ->orderBy('chapter_label')
            ->get(['id', 'class_label', 'chapter_label', 'grade_level_id', 'syllabus_chapter_id', 'title']);

        $groups = [];
        foreach ($rows as $case) {
            $class = trim((string) ($case->class_label ?: 'Unlinked class'));
            $chapter = trim((string) ($case->chapter_label ?: 'Unlinked chapter'));
            $key = $class.'|'.$chapter.'|'.((int) $case->syllabus_chapter_id);
            $groups[$key] ??= [
                'class_label' => $class,
                'chapter_label' => $chapter,
                'grade_level_id' => $case->grade_level_id,
                'syllabus_chapter_id' => $case->syllabus_chapter_id,
                'cases_count' => 0,
                'linked' => (bool) $case->syllabus_chapter_id,
            ];
            $groups[$key]['cases_count']++;
        }

        $summary = array_values($groups);
        usort($summary, function (array $left, array $right) {
            $byClass = strnatcasecmp((string) $left['class_label'], (string) $right['class_label']);
            if ($byClass !== 0) {
                return $byClass;
            }

            return strnatcasecmp((string) $left['chapter_label'], (string) $right['chapter_label']);
        });

        return $summary;
    }

    public function studentCanOpen(User $user, MmwpCase $case): bool
    {
        if (! $case->isPublished()) {
            return false;
        }
        if (! $user->isStudent()) {
            return true;
        }
        $gradeId = $this->studentGradeId($user);
        if ($case->grade_level_id !== null) {
            return $gradeId === (int) $case->grade_level_id;
        }

        $gradeName = $gradeId
            ? (string) GradeLevel::query()->whereKey($gradeId)->value('name')
            : '';

        return $gradeName !== '' && strcasecmp($gradeName, (string) $case->class_label) === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function playPayload(MmwpCase $case, ?User $user = null): array
    {
        $case->loadMissing('parts');
        $progress = $user
            ? StudentMmwpProgress::query()
                ->where('user_id', $user->id)
                ->where('mmwp_case_id', $case->id)
                ->first()
            : null;

        return [
            'case' => [
                'id' => $case->id,
                'slug' => $case->slug,
                'title' => $case->title,
                'topic' => $case->topic,
                'stem' => $case->stem,
                'diagram_url' => $case->diagram_url,
                'difficulty' => $case->difficulty,
                'class_label' => $case->class_label,
                'chapter_label' => $case->chapter_label,
                'parts' => $case->parts->map(fn (MmwpPart $part) => [
                    'id' => $part->id,
                    'label' => $part->part_label,
                    'question' => $part->question_text,
                    'answer_format' => $part->answer_format,
                    'marks' => $part->marks,
                    'method_hint' => $part->method_hint,
                ])->values()->all(),
            ],
            'progress' => [
                'answers' => $progress?->answers ?? [],
                'part_results' => $progress?->part_results ?? [],
                'status' => $progress?->status ?? 'not_started',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array{ok: bool, all_ok: bool, part_results: array<string, bool>, messages: array<string, string>, explanations: array<string, string>}
     */
    public function checkCase(MmwpCase $case, array $answers, ?User $user = null, bool $reveal = false): array
    {
        $case->loadMissing('parts');
        $partResults = [];
        $messages = [];
        $explanations = [];
        $allOk = $case->parts->isNotEmpty();

        foreach ($case->parts as $part) {
            $key = (string) $part->id;
            $got = trim((string) ($answers[$key] ?? $answers[$part->part_label] ?? ''));
            $ok = $got !== '' && $this->partMatches($part, $got);
            $partResults[$key] = $ok;
            $messages[$key] = $ok ? 'Right.' : 'Try this part again.';
            if ($reveal || $ok) {
                $explanations[$key] = (string) ($part->explanation ?: '');
            }
            if (! $ok) {
                $allOk = false;
            }
        }

        if ($user && $user->isStudent()) {
            StudentMmwpProgress::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'mmwp_case_id' => $case->id,
                ],
                [
                    'answers' => $answers,
                    'part_results' => $partResults,
                    'status' => $allOk ? 'completed' : 'in_progress',
                    'completed_at' => $allOk ? now() : null,
                ],
            );
        }

        return [
            'ok' => $allOk,
            'all_ok' => $allOk,
            'part_results' => $partResults,
            'messages' => $messages,
            'explanations' => $explanations,
        ];
    }

    public function partMatches(MmwpPart $part, string $studentAnswer): bool
    {
        if ($this->answers->matchesFormattedAnswer(
            $part->answer_format,
            $part->correct_answer,
            $part->decimal_places,
            $studentAnswer,
        )) {
            return true;
        }

        return $this->normalizeLoose($part->correct_answer) === $this->normalizeLoose($studentAnswer);
    }

    private function normalizeBlank(string $question): string
    {
        $question = preg_replace('/_{2,}/', '____', $question) ?? $question;
        $question = preg_replace('/\[\s*blank\s*\]|\(\s*blank\s*\)|□+|▢+|＿+/iu', '____', $question) ?? $question;

        return $question;
    }

    private function normalizeAnswerFormat(string $format): string
    {
        $format = strtolower(trim($format));

        return match ($format) {
            'number', 'numeric', 'whole', 'whole number', 'int', 'integer' => 'integer',
            'float', 'real' => 'decimal',
            'string', 'word', 'words', 'expression', 'algebraic', 'algebra', 'expr', 'polynomial', 'text' => 'text',
            default => $format,
        };
    }

    private function normalizeLoose(string $value): string
    {
        $text = strtolower(trim($value));
        $text = str_replace([' ', '×', '⋅'], ['', '*', '*'], $text);

        return $text;
    }

    private function attachCaseDiagram(MmwpCase $case, string $sourcePath): void
    {
        if ($case->diagram_path) {
            Storage::disk('public')->delete($case->diagram_path);
        }

        $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'png');
        $destination = 'mmwp-diagrams/'.$case->id.'/'.Str::uuid()->toString().'.'.$extension;
        $contents = file_get_contents($sourcePath);
        if ($contents === false) {
            throw new InvalidArgumentException('Could not read figure file for '.$case->title.'.');
        }

        Storage::disk('public')->put($destination, $contents);
        $case->update(['diagram_path' => $destination]);
    }

    private function syncQuestionDiagram(Question $question, MmwpCase $case): void
    {
        if (! filled($case->diagram_path)) {
            if ($question->diagram_path) {
                $this->diagrams->deleteForQuestion($question);
            }

            return;
        }

        $source = Storage::disk('public')->path($case->diagram_path);
        if (is_file($source)) {
            $this->diagrams->attachFromPath($question, $source);
        }
    }

    private function diagramStamp(?string $path): string
    {
        if (! filled($path) || ! Storage::disk('public')->exists($path)) {
            return '';
        }

        $full = Storage::disk('public')->path($path);
        $hash = is_file($full) ? md5_file($full) : false;

        return is_string($hash) ? $hash : '';
    }

    private function findCasesJson(string $directory): ?string
    {
        $preferred = [
            $directory.DIRECTORY_SEPARATOR.'cases.json',
            $directory.DIRECTORY_SEPARATOR.'mmwp.json',
        ];
        foreach ($preferred as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        $jsonFiles = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'json') {
                $jsonFiles[] = $file->getPathname();
            }
        }
        if ($jsonFiles === []) {
            return null;
        }

        usort($jsonFiles, fn (string $a, string $b) => strlen($a) <=> strlen($b));

        return $jsonFiles[0];
    }

    /**
     * @return array<string, string>
     */
    private function collectZipImages(string $directory): array
    {
        $images = [];
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            if (! in_array(strtolower($file->getExtension()), $allowed, true)) {
                continue;
            }
            $images[strtolower($file->getBasename())] = $file->getPathname();
        }

        return $images;
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, string>  $images
     */
    private function resolveCaseDiagram(array $case, int $index, array $images): ?string
    {
        $candidates = [];
        $diagramFile = trim((string) ($case['diagram_file'] ?? ''));
        if ($diagramFile !== '') {
            $candidates[] = basename($diagramFile);
        }
        $n = $index + 1;
        $candidates[] = 'case'.$n.'.png';
        $candidates[] = 'case'.$n.'.jpg';
        $candidates[] = 'case'.$n.'.jpeg';
        $candidates[] = 'case'.$n.'.webp';
        $candidates[] = 'q'.$n.'.png';
        $candidates[] = 'q'.$n.'.jpg';

        foreach ($candidates as $candidate) {
            $key = strtolower($candidate);
            if (isset($images[$key])) {
                return $images[$key];
            }
        }

        return null;
    }

    private function uniqueSlug(string $title): string
    {
        $base = mb_substr(Str::slug($title) ?: 'mmwp-case', 0, 160);
        $slug = $base;
        $n = 2;
        while (MmwpCase::query()->where('slug', $slug)->exists()) {
            $suffix = '-'.$n;
            $slug = mb_substr($base, 0, 180 - mb_strlen($suffix)).$suffix;
            $n++;
        }

        return $slug;
    }

    private function studentGradeId(User $user): ?int
    {
        $year = AcademicYear::active();
        if (! $year || ! $user->student) {
            return null;
        }

        $enrollment = $user->student->enrollments()
            ->where('academic_year_id', $year->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->first();

        return $enrollment?->grade_level_id ? (int) $enrollment->grade_level_id : null;
    }

    public function class4GradeId(): ?int
    {
        $grade = GradeLevel::query()
            ->get(['id', 'name'])
            ->first(fn ($row) => preg_match('/\b(?:class|grade)\s*4\b/i', (string) $row->name) === 1
                || trim((string) $row->name) === '4');

        return $grade?->id ? (int) $grade->id : null;
    }
}
