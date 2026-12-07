<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Services\ParentContactGate;
use App\Support\StudentIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ParentContactController extends Controller
{
    public function __construct(
        private ParentContactGate $gate,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            abort(404);
        }

        if ($this->gate->gatePassed($student)) {
            return redirect()->route('dashboard');
        }

        $primary = $this->gate->primaryParent($student);

        return Inertia::render('Student/ParentContact', [
            'studentName' => $student->name,
            'hasParentMobile' => $this->gate->hasParentMobile($student),
            'introSent' => $this->gate->introSent($student),
            'blockingMessage' => $this->gate->blockingMessage($student),
            'introMessage' => $this->gate->introMessage($student),
            'parent' => [
                'name' => $primary['name'] ?? $student->parent1_name,
                'mobile' => $primary['mobile'] ?? $student->parent1_mobile,
                'slot' => $primary['slot'] ?? 'parent1',
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            abort(404);
        }

        $validated = $request->validate([
            'parent_name' => ['required', 'string', 'max:255'],
            'parent_mobile' => ['required', 'string', 'max:15'],
        ]);

        if (! StudentIdentity::normalizeMobile($validated['parent_mobile'])) {
            return back()
                ->withErrors(['parent_mobile' => 'Enter a valid 10-digit parent mobile number.'])
                ->withInput();
        }

        // Prefer Parent 1; if Parent 1 already has a different number, use Parent 2.
        $existingParent1 = StudentIdentity::normalizeMobile($student->parent1_mobile);
        $incoming = StudentIdentity::normalizeMobile($validated['parent_mobile']);

        if ($existingParent1 === null || $existingParent1 === $incoming) {
            $student->forceFill([
                'parent1_name' => $validated['parent_name'],
                'parent1_mobile' => $validated['parent_mobile'],
                'notify_parent1_mobile' => true,
                'parent_whatsapp_intro_sent_at' => null,
            ])->save();
        } else {
            $student->forceFill([
                'parent2_name' => $validated['parent_name'],
                'parent2_mobile' => $validated['parent_mobile'],
                'notify_parent2_mobile' => true,
                'parent_whatsapp_intro_sent_at' => null,
            ])->save();
        }

        return redirect()
            ->route('student.parent-contact.show')
            ->with('success', 'Parent mobile saved. Now click Send WhatsApp message to unlock drills.');
    }

    public function confirmIntro(Request $request): RedirectResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            abort(404);
        }

        if (! $this->gate->hasParentMobile($student)) {
            return redirect()
                ->route('student.parent-contact.show')
                ->with('error', 'Save a parent mobile number first.');
        }

        $student->forceFill([
            'parent_whatsapp_intro_sent_at' => now(),
        ])->save();

        return redirect()
            ->route('dashboard')
            ->with('success', 'Thanks — drills are unlocked. Your parent will also get updates when practice is completed.');
    }
}
