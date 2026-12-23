<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'difficulty',
        'status',
        'sort_order',
        'test_number',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'test_number' => 'integer',
        ];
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
