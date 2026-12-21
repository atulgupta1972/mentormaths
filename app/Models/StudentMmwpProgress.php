<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentMmwpProgress extends Model
{
    protected $table = 'student_mmwp_progress';

    protected $fillable = [
        'user_id',
        'mmwp_case_id',
        'answers',
        'part_results',
        'status',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'part_results' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function mmwpCase(): BelongsTo
    {
        return $this->belongsTo(MmwpCase::class);
    }
}
