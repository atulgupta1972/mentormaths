<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HolidayAssignmentRecipient extends Model
{
    protected $fillable = [
        'holiday_assignment_id',
        'student_enrollment_id',
        'due_date',
        'announced_at',
        'last_reminder_at',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'announced_at' => 'datetime',
            'last_reminder_at' => 'datetime',
        ];
    }

    public function holidayAssignment(): BelongsTo
    {
        return $this->belongsTo(HolidayAssignment::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(HolidayAssignmentLink::class);
    }

    public function isFullyComplete(): bool
    {
        return $this->links()->whereNull('completed_at')->doesntExist();
    }

    public function hasPendingWork(): bool
    {
        return $this->links()->whereNull('completed_at')->exists();
    }
}