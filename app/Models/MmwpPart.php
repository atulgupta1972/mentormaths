<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MmwpPart extends Model
{
    protected $fillable = [
        'mmwp_case_id',
        'part_label',
        'question_text',
        'answer_format',
        'correct_answer',
        'decimal_places',
        'method_hint',
        'explanation',
        'marks',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'decimal_places' => 'integer',
            'marks' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function mmwpCase(): BelongsTo
    {
        return $this->belongsTo(MmwpCase::class);
    }
}
