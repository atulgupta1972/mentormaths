<?php

namespace App\Http\Middleware;

use App\Services\ParentContactGate;
use App\Services\StudentLearningBlocker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureParentContactMapped
{
    public function __construct(
        private ParentContactGate $gate,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->isAdmin() || ! $user->isStudent()) {
            return $next($request);
        }

        if (! $this->gate->isRequired()) {
            return $next($request);
        }

        if ($this->isExemptRoute($request)) {
            return $next($request);
        }

        $student = $user->student;
        if (! $student || $this->gate->gatePassed($student)) {
            return $next($request);
        }

        return redirect()
            ->route('student.parent-contact.show')
            ->with('error', $this->gate->blockingMessage($student))
            ->with(StudentLearningBlocker::PROMPT_FLASH, true);
    }

    private function isExemptRoute(Request $request): bool
    {
        return $request->routeIs(
            'student.parent-contact.*',
            'profile.*',
            'logout',
            'verification.*',
        );
    }
}
