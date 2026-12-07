<?php

namespace App\Services;

use App\Models\Student;
use App\Support\StudentIdentity;

/**
 * At least one parent mobile must be on file, and the student must click
 * Send WhatsApp once, before drills / concepts unlock.
 */
class ParentContactGate
{
    public function isRequired(): bool
    {
        return (bool) config('exam_gates.parent_contact_required', true);
    }

    public function gatePassed(?Student $student): bool
    {
        if (! $this->isRequired()) {
            return true;
        }

        if (! $student) {
            return true;
        }

        return $this->hasParentMobile($student) && $this->introSent($student);
    }

    public function hasParentMobile(?Student $student): bool
    {
        if (! $student) {
            return false;
        }

        return $this->primaryParent($student) !== null;
    }

    public function introSent(?Student $student): bool
    {
        return filled($student?->parent_whatsapp_intro_sent_at);
    }

    /**
     * Prefer Parent 1 when both exist.
     *
     * @return array{slot: string, name: ?string, mobile: string}|null
     */
    public function primaryParent(?Student $student): ?array
    {
        if (! $student) {
            return null;
        }

        if (StudentIdentity::normalizeMobile($student->parent1_mobile)) {
            return [
                'slot' => 'parent1',
                'name' => $student->parent1_name,
                'mobile' => (string) $student->parent1_mobile,
            ];
        }

        if (StudentIdentity::normalizeMobile($student->parent2_mobile)) {
            return [
                'slot' => 'parent2',
                'name' => $student->parent2_name,
                'mobile' => (string) $student->parent2_mobile,
            ];
        }

        return null;
    }

    public function blockingMessage(?Student $student = null): string
    {
        if ($student && $this->hasParentMobile($student) && ! $this->introSent($student)) {
            return 'Send a WhatsApp message to your parent first — then drills and practice unlock.';
        }

        return 'Add at least one parent mobile number and send them a WhatsApp message before starting drills.';
    }

    public function introMessage(Student $student): string
    {
        $name = trim((string) $student->name) ?: 'your child';

        return "Hello, this is Mentor Maths.\n\n"
            ."{$name} has added your number so you can receive progress updates when practice or tests are completed.\n\n"
            ."Thank you for supporting their learning.\n"
            .'Mentor Maths';
    }
}
