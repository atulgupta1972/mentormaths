<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Study plan performance — {{ $summary['student_name'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
        h1 { font-size: 16px; margin: 0 0 4px; }
        .muted { color: #6b7280; font-size: 9px; margin: 0 0 10px; }
        .kpis { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 0 0 12px; }
        .kpis td {
            width: 25%;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 8px 10px;
            vertical-align: top;
        }
        .kpi-label { font-size: 8px; text-transform: uppercase; letter-spacing: 0.04em; color: #475569; font-weight: bold; }
        .kpi-value { font-size: 18px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-sub { font-size: 9px; color: #64748b; margin-top: 2px; }
        table.chapters { width: 100%; border-collapse: collapse; }
        table.chapters th, table.chapters td {
            border: 1px solid #d1d5db;
            padding: 4px 5px;
            text-align: left;
            vertical-align: top;
        }
        table.chapters th {
            background: #eef2ff;
            font-size: 8px;
            text-transform: uppercase;
            color: #312e81;
        }
        .note { margin: 0 0 10px; font-size: 9px; color: #4338ca; }
    </style>
</head>
<body>
    @php
        $perf = $summary['study_plan'] ?? [];
        $done = (int) ($perf['done'] ?? 0);
        $total = (int) ($perf['total'] ?? 0);
        $correct = (int) ($perf['correct'] ?? $perf['scored_count'] ?? 0);
        $revisionDone = (int) ($perf['revision_done'] ?? 0);
        $revisionTotal = (int) ($perf['revision_total'] ?? 0);
        $revisionCorrect = (int) ($perf['revision_correct'] ?? $perf['revision_scored_count'] ?? 0);
        $openWrongs = (int) ($perf['open_wrongs'] ?? 0);
        $chapterRows = $summary['chapter_rows'] ?? [];
    @endphp

    <h1>Study plan performance — {{ $summary['student_name'] }}</h1>
    <p class="muted">
        As on {{ $summary['as_of_label'] ?? '' }}
        @if ($summary['class_name'] ?? null)
            · {{ $summary['class_name'] }}
        @endif
    </p>

    <table class="kpis">
        <tr>
            <td>
                <div class="kpi-label">Completion %</div>
                <div class="kpi-value">{{ $perf['completion_pct'] !== null ? $perf['completion_pct'].'%' : '—' }}</div>
                <div class="kpi-sub">{{ $done }}/{{ $total }} sums attempted</div>
            </td>
            <td>
                <div class="kpi-label">Score %</div>
                <div class="kpi-value">{{ $perf['score_pct'] !== null ? $perf['score_pct'].'%' : '—' }}</div>
                <div class="kpi-sub">{{ $correct }}/{{ $done }} first-try correct</div>
            </td>
            <td>
                <div class="kpi-label">Revision completion</div>
                <div class="kpi-value">{{ ($perf['revision_completion_pct'] ?? null) !== null ? $perf['revision_completion_pct'].'%' : '—' }}</div>
                <div class="kpi-sub">{{ $revisionDone }}/{{ $revisionTotal }} revision sums attempted</div>
            </td>
            <td>
                <div class="kpi-label">Revision score</div>
                <div class="kpi-value">{{ ($perf['revision_score_pct'] ?? null) !== null ? $perf['revision_score_pct'].'%' : '—' }}</div>
                <div class="kpi-sub">
                    {{ $revisionCorrect }}/{{ $revisionDone }} first-try correct
                    @if ($openWrongs > 0)
                        · {{ $openWrongs }} wrong still to correct
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <p class="note">
        Based on {{ (int) ($perf['chapter_count'] ?? count($chapterRows)) }} chapter{{ ((int) ($perf['chapter_count'] ?? count($chapterRows))) === 1 ? '' : 's' }}
        marked studied / under study.
    </p>

    @if ($chapterRows !== [])
        <table class="chapters">
            <thead>
                <tr>
                    <th>Ch</th>
                    <th>Chapter</th>
                    <th>Completion %</th>
                    <th>Score %</th>
                    <th>Revision</th>
                    <th>Concept</th>
                    <th>Status</th>
                    <th>Term</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($chapterRows as $row)
                    <tr>
                        <td>{{ $row['chapter_number'] }}</td>
                        <td>
                            <strong>{{ $row['name'] }}</strong>
                            @if (!empty($row['topics']))
                                <div class="muted">{{ $row['topics'] }}</div>
                            @endif
                        </td>
                        <td>{{ $row['completion_label'] }}</td>
                        <td>{{ $row['score_label'] }}</td>
                        <td>{{ $row['revision_completion_label'] }} · {{ $row['revision_score_label'] }}</td>
                        <td>{{ $row['concept_label'] }}</td>
                        <td>{{ $row['studied_label'] }}</td>
                        <td>{{ $row['term_label'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="muted">No chapter rows available for this study plan yet.</p>
    @endif
</body>
</html>
