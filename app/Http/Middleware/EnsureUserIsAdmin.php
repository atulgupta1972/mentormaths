<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isAdmin()) {
            return $next($request);
        }

        if ($user?->isMentor() && $request->routeIs([
            'admin.school-study-plan.*',
            'admin.students.study-plan-whatsapp',
            'admin.students.concept-path.*',
            'admin.grade-context.update',
            'admin.questions.coverage',
            // Assign / reassign practice sets to their mentees (any class chapter).
            'admin.practice-sets.assign',
            'admin.practice-sets.assign-students',
            'admin.set-assignments.show',
            'admin.set-assignments.destroy',
            'admin.set-assignments.reassign',
            'admin.set-assignments.effective-chapter',
        ])) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Admin access required.');
        }

        return redirect()
            ->route('dashboard')
            ->with('warning', 'That page is for administrators only.');
    }
}
