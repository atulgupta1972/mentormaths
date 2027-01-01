<?php

namespace App\Models;

use App\Support\PracticeSetScope;
use App\Support\PracticeSetTier;
use App\Support\WorksheetDeliveryMode;
use App\Support\WorksheetPurpose;
use App\Support\WrittenSheetStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Worksheet extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    protected $fillable = [
        'title',
        'set_number',
        'set_code',
        'tier',
        'scope',
        'syllabus_topic_id',
        'syllabus_chapter_id',
        'status',
        'notes',
        'mmwp_test_number',
        'created_by',
        'purpose',
        'catch_up_parent_worksheet_id',
        'catch_up_for_enrollment_id',
        'catch_up_source_question_ids',
        'exam_plan_id',
        'delivery_mode',
        'written_status',
        'written_pdf_path',
        'written_verified_at',
        'written_verified_by',
    ];

    protected $appends = [
        'tier_label',
        'tier_tagline',
        'display_title',
    ];

    protected function casts(): array
    {
        return [
            'catch_up_source_question_ids' => 'array',
            'written_verified_at' => 'datetime',
        ];
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(SyllabusTopic::class, 'syllabus_topic_id');
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(SyllabusChapter::class, 'syllabus_chapter_id');
    }

    public function isChapterScope(): bool
    {
        return $this->scope === PracticeSetScope::CHAPTER;
    }

    public function isChapterTest(): bool
    {
        if ($this->isChapterScope() && $this->tier === PracticeSetTier::CHAPTER_TEST) {
            return true;
        }

        // Chapter tests keep T… set codes even when tier is Learner/Achiever/Expert.
        $code = strtoupper((string) $this->set_code);

        return $this->isChapterScope() && preg_match('/^T\d/', $code) === 1;
    }

    public function isChapterPractice(): bool
    {
        return $this->isChapterScope() && ! $this->isChapterTest();
    }

    public function isCatchUp(): bool
    {
        return ($this->purpose ?? WorksheetPurpose::STANDARD) === WorksheetPurpose::CATCH_UP;
    }

    public function isMmwp(): bool
    {
        if ((string) $this->notes === 'mmwp') {
            return true;
        }

        return filled($this->mmwp_test_number) && $this->isChapterScope();
    }

    public function isFormula(): bool
    {
        return ($this->purpose ?? WorksheetPurpose::STANDARD) === WorksheetPurpose::FORMULA;
    }

    public function isPerfection(): bool
    {
        if (($this->purpose ?? WorksheetPurpose::STANDARD) === WorksheetPurpose::PERFECTION) {
            return true;
        }

        return str_starts_with(strtoupper((string) $this->set_code), 'MMP');
    }

    public function hasFillBlankSetCode(): bool
    {
        return preg_match('/^[SBC]F\d/', strtoupper((string) $this->set_code)) === 1;
    }

    public function isFillBlankPracticeSet(): bool
    {
        if ($this->hasFillBlankSetCode() || $this->isPerfection()) {
            return true;
        }

        $questions = $this->relationLoaded('questions')
            ? $this->questions
            : $this->questions()->get(['id', 'type']);

        if ($questions->isEmpty()) {
            return false;
        }

        return $questions->every(fn (Question $question) => $question->isFillInBlank());
    }

    public function isExamPrep(): bool
    {
        return ($this->purpose ?? WorksheetPurpose::STANDARD) === WorksheetPurpose::EXAM_PREP;
    }

    public function isWritten(): bool
    {
        return ($this->delivery_mode ?? WorksheetDeliveryMode::ONLINE) === WorksheetDeliveryMode::WRITTEN;
    }

    public function isWrittenVerified(): bool
    {
        return $this->isWritten()
            && $this->written_status === WrittenSheetStatus::VERIFIED
            && $this->written_pdf_path;
    }

    public function writtenPdfUrl(): ?string
    {
        if (! $this->written_pdf_path) {
            return null;
        }

        $url = Storage::disk('public')->url($this->written_pdf_path);
        $version = $this->updated_at?->getTimestamp() ?? time();

        return $url.'?v='.$version;
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_verified_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function catchUpParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'catch_up_parent_worksheet_id');
    }

    public function catchUpEnrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'catch_up_for_enrollment_id');
    }

    public function examPlan(): BelongsTo
    {
        return $this->belongsTo(ExamPlan::class);
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'worksheet_question')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order')
            ->withTimestamps();
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SetAssignment::class, 'worksheet_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(QuestionSetAudit::class);
    }

    public function latestAudit(): HasOne
    {
        return $this->hasOne(QuestionSetAudit::class)->latestOfMany();
    }

    public function getTierLabelAttribute(): string
    {
        return PracticeSetTier::label($this->tier ?? PracticeSetTier::STARTER);
    }

    public function getTierTaglineAttribute(): string
    {
        return PracticeSetTier::tagline($this->tier ?? PracticeSetTier::STARTER);
    }

    public function getDisplayTitleAttribute(): string
    {
        $count = (int) ($this->getAttributes()['questions_count'] ?? 0);

        if ($this->isCatchUp()) {
            return ($this->set_code ? $this->set_code.' · ' : '')
                ."Catch-up · {$count} sums";
        }

        if ($this->isFormula()) {
            return ($this->set_code ? $this->set_code.' · ' : '')
                ."Formula set {$this->set_number} · {$count} cards";
        }

        $scopeLabel = $this->isChapterScope() ? 'Chapter test' : $this->tier_label;

        return ($this->set_code ? $this->set_code.' · ' : '')
            ."Set {$this->set_number} · {$scopeLabel} · {$count} sums";
    }

    public function scopeLabel(): string
    {
        return PracticeSetScope::label($this->scope ?? PracticeSetScope::TOPIC);
    }
}
