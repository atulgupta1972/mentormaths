<?php

namespace App\Http\Middleware;

use App\Models\StudentSeriesActivityDay;
use App\Services\FormulaDrillSessionService;
use App\Services\SeriesActivityService;
use App\Services\StudentLearningBlocker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class EnsureMensurationMatchComplete
{
    public function __construct(
        private SeriesActivityService $series,
        private FormulaDrillSessionService $formulaService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->isAdmin() || ! $user->isStudent()) {
            return $next($request);
        }

        if (! Schema::hasTable('mensuration_match_sessions')
            && ! Schema::hasTable('student_series_activity_days')) {
            return $next($request);
        }

        $student = $user->student;

        if (! $student) {
            return $next($request);
        }

        if ($this->isExemptRoute($request)) {
            return $next($request);
        }

        // Formula gate runs first; if formulas are still open, let that middleware redirect.
        if (! $this->formulaService->gatePassed($student)) {
            return $next($request);
        }

        if ($this->series->gatePassed($student)) {
            return $next($request);
        }

        $kind = $this->series->todaysKind($student);

        if ($kind === StudentSeriesActivityDay::KIND_ALGEBRA) {
            if ($request->routeIs('student.algebra-cards.*')) {
                return $next($request);
            }

            return redirect()
                ->route('student.algebra-cards.show')
                ->with(StudentLearningBlocker::PROMPT_FLASH, true);
        }

        if ($request->routeIs('student.mensuration-match.*')) {
            return $next($request);
        }

        return redirect()
            ->route('student.mensuration-match.show')
            ->with(StudentLearningBlocker::PROMPT_FLASH, true);
    }

    private function isExemptRoute(Request $request): bool
    {
        return $request->routeIs(
            'student.parent-contact.*',
            'student.formula-drill.*',
            'student.mensuration-match.*',
            'student.algebra-cards.*',
            'student.series-practice.*',
            'student.school-study-plan.*',
            'student.worksheets.self-assign',
            'student.worksheets.correction-practice',
            'logout',
            'verification.*',
        );
    }
}
