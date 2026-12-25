<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class MmwpCase extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    protected $fillable = [
        'slug',
        'grade_level_id',
        'syllabus_chapter_id',
        'class_label',
        'chapter_label',
        'topic',
        'title',
        'stem',
        'diagram_path',
        'difficulty',
        'status',
        'sort_order',
        'test_number',
        'created_by',
    ];

    protected $appends = [
        'diagram_url',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'test_number' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (MmwpCase $case) {
            if ($case->diagram_path) {
                Storage::disk('public')->delete($case->diagram_path);
            }
        });
    }

    protected function diagramUrl(): Attribute
    {
        return Attribute::get(fn () => $this->diagram_path
            ? Storage::disk('public')->url($this->diagram_path)
            : null);
    }

    public function parts(): HasMany
    {
        return $this->hasMany(MmwpPart::class)->orderBy('sort_order')->orderBy('id');
    }

    public function gradeLevel(): BelongsTo
    {
        return $this->belongsTo(GradeLevel::class);
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(SyllabusChapter::class, 'syllabus_chapter_id');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
