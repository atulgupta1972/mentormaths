<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HolidayAssignmentLink extends Model
{
    protected $fillable = [
        'holiday_assignment_recipient_id',
        'worksheet_id',
        'set_assignment_id',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(HolidayAssignmentRecipient::class, 'holiday_assignment_recipient_id');
    }

    public function worksheet(): BelongsTo
    {
        return $this->belongsTo(Worksheet::class);
    }

    public function setAssignment(): BelongsTo
    {
        return $this->belongsTo(SetAssignment::class);
    }
}