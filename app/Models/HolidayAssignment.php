<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HolidayAssignment extends Model
{
    protected $fillable = [
        'code',
        'title',
        'academic_year_id',
        'grade_level_id',
        'board_id',
        'syllabus_chapter_id',
        'notes',
        'created_by',
        'announced_at',
    ];

    protected function casts(): array
    {
        return [
            'announced_at' => 'datetime',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function gradeLevel(): BelongsTo
    {
        return $this->belongsTo(GradeLevel::class);
    }

    public function board(): BelongsTo
    {
        return $this->belongsTo(Board::class);
    }

    public function syllabusChapter(): BelongsTo
    {
        return $this->belongsTo(SyllabusChapter::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function worksheets(): BelongsToMany
    {
        return $this->belongsToMany(Worksheet::class, 'holiday_assignment_worksheets')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(HolidayAssignmentRecipient::class);
    }
}