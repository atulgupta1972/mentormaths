<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'date_of_birth',
        'student_mobile',
        'parent1_name',
        'parent1_mobile',
        'parent1_email',
        'parent2_name',
        'parent2_mobile',
        'parent2_email',
        'school_name',
        'enrollment_source',
        'coaching_class_id',
        'coaching_class_teacher_id',
        'mentor_type',
        'mentor_user_id',
        'email',
        'notify_contact_email',
        'notify_login_email',
        'notify_student_mobile',
        'notify_parent1_mobile',
        'notify_parent1_email',
        'notify_parent2_mobile',
        'notify_parent2_email',
        'parent_whatsapp_intro_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'notify_contact_email' => 'boolean',
            'notify_login_email' => 'boolean',
            'notify_student_mobile' => 'boolean',
            'notify_parent1_mobile' => 'boolean',
            'notify_parent1_email' => 'boolean',
            'notify_parent2_mobile' => 'boolean',
            'notify_parent2_email' => 'boolean',
            'parent_whatsapp_intro_sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coachingClass(): BelongsTo
    {
        return $this->belongsTo(CoachingClass::class);
    }

    public function coachingClassTeacher(): BelongsTo
    {
        return $this->belongsTo(CoachingClassTeacher::class);
    }

    public function mentorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mentor_user_id');
    }

    public function mentorAssignments(): HasMany
    {
        return $this->hasMany(StudentMentorAssignment::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function registrationRequests(): HasMany
    {
        return $this->hasMany(RegistrationRequest::class);
    }

    public function currentEnrollment(): ?StudentEnrollment
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return null;
        }

        return $this->enrollments()
            ->where('academic_year_id', $activeYear->id)
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->first();
    }

    public function enrollmentForYear(int $academicYearId): ?StudentEnrollment
    {
        return $this->enrollments()
            ->where('academic_year_id', $academicYearId)
            ->first();
    }

    public function enrollmentHistory()
    {
        return $this->enrollments()
            ->with(['academicYear', 'board', 'gradeLevel'])
            ->join('academic_years', 'academic_years.id', '=', 'student_enrollments.academic_year_id')
            ->orderByDesc('academic_years.starts_on')
            ->select('student_enrollments.*')
            ->get();
    }
}
