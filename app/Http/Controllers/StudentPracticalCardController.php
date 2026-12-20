<?php

namespace App\Http\Controllers;

use App\Models\AssignSubjects;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentAssessment;
use App\Models\StudentCourse;
use App\Models\Subject;
use App\Models\SubjectAttendanceSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Facades\Excel;

class StudentPracticalCardController extends Controller
{
    public function index(Request $request)
    {
        $hasFilter = $this->hasAnyFilter($request);

        $students = $hasFilter ? $this->filteredStudents($request) : collect();

        $branches = Branch::orderBy('name')->get(['id', 'name']);

        return view('pages.student.attendance.practical-card-index', [
            'students' => $students,
            'branches' => $branches,
            'hasFilter' => $hasFilter,
            'selectedBranchId' => $request->input('branch_id'),
            'selectedIntakeId' => $request->input('intake_id'),
            'selectedCourseId' => $request->input('course_id'),
            'q' => $request->input('q'),
            'selectedAssessmentStatus' => $request->input('assessment_status'),
            'selectedAssessmentResult' => $request->input('assessment_result'),
            'assessmentDateRange' => $request->input('assessment_date_range'),
            'selectedAssessmentGrade' => $request->input('assessment_grade'),
            'selectedEvaluatorId' => $request->input('assessment_evaluator'),
            'selectedCertificateStatus' => $request->input('certificate_status'),
            'gradeOptions' => ['A', 'B+', 'B', 'C', 'FAIL'],
            'evaluators' => \App\Models\User::whereIn('id', StudentAssessment::whereNotNull('evaluator_id')->distinct()->pluck('evaluator_id'))
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    /**
     * Whether any of the index page's filters are set.
     */
    private function hasAnyFilter(Request $request): bool
    {
        return $request->filled('branch_id')
            || $request->filled('intake_id')
            || $request->filled('course_id')
            || $request->filled('q')
            || $request->filled('assessment_status')
            || $request->filled('assessment_result')
            || $request->filled('assessment_date_range')
            || $request->filled('assessment_grade')
            || $request->filled('assessment_evaluator')
            || $request->filled('certificate_status');
    }

    /**
     * The actual filtered-students query + in-memory assessment filters.
     */
    private function filteredStudents(Request $request)
    {
        $query = Student::with('branch');

        if ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }

        if ($request->filled('intake_id') || $request->filled('course_id')) {
            $query->whereIn('id', function ($sub) use ($request) {
                $sub->select('student_id')->from('student_courses');

                if ($request->filled('intake_id')) {
                    $sub->where('intake_id', (int) $request->input('intake_id'));
                }

                if ($request->filled('course_id')) {
                    $sub->where('course_id', (int) $request->input('course_id'));
                }
            });
        }

        if ($request->filled('q')) {
            $term = trim($request->input('q'));
            $query->where(function ($q) use ($term) {
                $q->where('student_name', 'like', "%{$term}%")
                    ->orWhere('admission_number', 'like', "%{$term}%")
                    ->orWhere('national_id_number', 'like', "%{$term}%");
            });
        }

        $students = $query->orderBy('student_name')->get();

        $students = $this->attachAssessmentStatus($students, $request->input('course_id'));

        if ($request->filled('assessment_status')) {
            $wantDone = $request->input('assessment_status') === 'done';
            $students = $students->filter(fn($s) => (bool) $s->final_assessment_done === $wantDone)->values();
        }

        if ($request->filled('assessment_result')) {
            $wantPass = $request->input('assessment_result') === 'pass';
            $students = $students->filter(
                fn($s) => $s->final_assessment_done && (bool) $s->final_assessment_passed === $wantPass
            )->values();
        }

        if ($request->filled('assessment_date_range')) {
            $parts = array_map('trim', explode(' - ', $request->input('assessment_date_range')));

            if (count($parts) === 2) {
                try {
                    $rangeStart = Carbon::parse($parts[0])->startOfDay();
                    $rangeEnd = Carbon::parse($parts[1])->endOfDay();

                    $students = $students->filter(function ($s) use ($rangeStart, $rangeEnd) {
                        if (!$s->final_assessment_date_raw) {
                            return false;
                        }

                        return $s->final_assessment_date_raw->between($rangeStart, $rangeEnd);
                    })->values();
                } catch (\Exception $e) {
                    // ignore silently — malformed range shouldn't break the page
                }
            }
        }

        // More Final Assessment filters: grade, evaluator, certificate stage.
        if ($request->filled('assessment_grade')) {
            $wantGrade = strtoupper($request->input('assessment_grade'));
            $students = $students->filter(
                fn($s) => $s->final_assessment_done && strtoupper((string) $s->final_assessment_grade) === $wantGrade
            )->values();
        }

        if ($request->filled('assessment_evaluator')) {
            $wantEvaluator = (int) $request->input('assessment_evaluator');
            $students = $students->filter(
                fn($s) => $s->final_assessment_done && (int) $s->final_assessment_evaluator_id === $wantEvaluator
            )->values();
        }

        if ($request->filled('certificate_status')) {
            $wantCert = $request->input('certificate_status');
            $students = $students->filter(function ($s) use ($wantCert) {
                $status = $s->certificate_status; // null = no certificate yet

                return match ($wantCert) {
                    'not_generated' => $s->final_assessment_passed && $status === null,
                    'pending' => in_array($status, ['generated', 'conductor_signed'], true),
                    'approved' => $status === 'approved',
                    default => true,
                };
            })->values();
        }

        return $students;
    }

    private function attachAssessmentStatus($students, $filterCourseId = null)
    {
        if ($students->isEmpty()) {
            return $students;
        }

        $studentIds = $students->pluck('id');

        $courseQuery = StudentCourse::whereIn('student_id', $studentIds)->orderBy('id');

        if ($filterCourseId) {
            $courseQuery->where('course_id', (int) $filterCourseId);
        }

        // "bulk attendance card eke theory / practical count e adala intake
        // eke start or complete ekata hariyata adalama ganna" — pick the
        // enrolment exactly like the single Attendance Card does
        // (buildCardData): per course the active row wins (start/complete,
        // then pending, returned last; newest within the same status), and
        // the student's latest course is shown. Previously the newest row
        // was taken even when it was a returned/pending enrolment, so the
        // counts came from the wrong intake.
        $statusRank = ['start' => 0, 'complete' => 0, 'pending' => 1, 'return' => 2];

        $relevantCourseByStudent = $courseQuery
            ->get(['id', 'student_id', 'course_id', 'intake_id', 'status', 'student_category_id'])
            ->groupBy('student_id')
            ->map(function ($rows) use ($statusRank) {
                return $rows->groupBy('course_id')
                    ->map(fn($courseRows) => $courseRows->sortBy([
                        fn($a, $b) => ($statusRank[$a->status] ?? 3) <=> ($statusRank[$b->status] ?? 3),
                        fn($a, $b) => $b->id <=> $a->id,
                    ])->first())
                    ->sortBy('id')
                    ->last();
            });

        $studentCourseIds = $relevantCourseByStudent->pluck('id')->filter()->values();

        // Category of that enrolment (Student Intake & Courses), like the card.
        $categoryNames = \App\Models\StudentCategory::whereIn(
            'id',
            $relevantCourseByStudent->pluck('student_category_id')->filter()->unique()
        )->pluck('category_name', 'id');

        $assessmentsByStudentCourseId = StudentAssessment::with(['evaluator:id,name', 'certificate:id,student_assessment_id,status'])
            ->whereIn('student_course_id', $studentCourseIds)
            ->orderBy('created_at')
            ->get(['id', 'student_course_id', 'is_qualified', 'assessed_at', 'grade', 'total_marks', 'max_marks', 'evaluator_id'])
            ->groupBy('student_course_id')
            ->map(fn($rows) => $rows->last());

        // Theory / Practical subjects completed for the same course the
        // assessment columns use — same count as Scan Attendance and
        // Certificate Management.
        $scanAttendance = app(ScanAttendanceController::class);

        return $students->map(function ($student) use ($relevantCourseByStudent, $assessmentsByStudentCourseId, $scanAttendance, $categoryNames) {
            $relevantCourse = $relevantCourseByStudent->get($student->id);
            $student->enrolment_category = $relevantCourse && $relevantCourse->student_category_id
                ? $categoryNames->get($relevantCourse->student_category_id)
                : null;
            $student->subject_progress = $relevantCourse
                ? $scanAttendance->subjectCompletion(
                    (int) $student->id,
                    $relevantCourse->intake_id ? (int) $relevantCourse->intake_id : null,
                    (int) $relevantCourse->course_id
                )
                : null;
            $assessment = $relevantCourse ? $assessmentsByStudentCourseId->get($relevantCourse->id) : null;

            $student->final_assessment_done = (bool) $assessment;
            $student->final_assessment_passed = $assessment ? (bool) $assessment->is_qualified : null;
            $student->final_assessment_date_raw = $assessment ? $assessment->assessed_at : null;
            $student->final_assessment_date = ($assessment && $assessment->assessed_at)
                ? $assessment->assessed_at->format('Y-m-d')
                : null;
            $student->final_assessment_grade = $assessment->grade ?? null;
            $student->final_assessment_marks = ($assessment && $assessment->max_marks > 0)
                ? $assessment->total_marks . ' / ' . $assessment->max_marks
                : null;
            $student->final_assessment_evaluator_id = $assessment->evaluator_id ?? null;
            $student->final_assessment_evaluator = optional(optional($assessment)->evaluator)->name;
            $student->certificate_status = optional(optional($assessment)->certificate)->status;

            return $student;
        });
    }

    public function show($id, Request $request)
    {
        try {
            $data = $this->buildCardData($id, $request);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return view('pages.student.attendance.practical-card', $data);
    }

    /**
     * NEW — the "View Template" page: a course-scoped (NOT student-scoped)
     * preview of the Practical/Theory Subjects a course covers, with no
     * attendance data at all — just subject names + planned times, plus
     * print/export buttons. Reached from a new button at the top of the
     * Student Attendance Cards list page. The real per-student card
     * (show()/buildCardData() below) is untouched by this feature.
     */
    public function template(Request $request)
    {
        $courses = Course::orderBy('name')->get(['id', 'name']);

        $selectedCourseId = null;

        if ($request->filled('course_id') && $courses->contains('id', (int) $request->input('course_id'))) {
            $selectedCourseId = (int) $request->input('course_id');
        } elseif ($courses->isNotEmpty()) {
            $selectedCourseId = $courses->first()->id;
        }

        // "view templete want select intake and coure both ... card is change
        // intake wise and course wise" — subjects are assigned per intake +
        // course (assign_subjects), so the template is picked by both. Only
        // intakes that actually have subjects assigned for this course are
        // offered, newest first; the newest one is the default.
        $intakes = $selectedCourseId ? $this->templateIntakesForCourse($selectedCourseId) : collect();

        $selectedIntakeId = null;

        if ($request->filled('intake_id') && $intakes->contains('id', (int) $request->input('intake_id'))) {
            $selectedIntakeId = (int) $request->input('intake_id');
        } elseif ($intakes->isNotEmpty()) {
            $selectedIntakeId = $intakes->first()->id;
        }

        $practicalSubjects = $selectedCourseId ? $this->templateSubjectRows($selectedCourseId, $selectedIntakeId, 'P') : [];
        $theorySubjects = $selectedCourseId ? $this->templateSubjectRows($selectedCourseId, $selectedIntakeId, 'T') : [];

        return view('pages.student.attendance.practical-card-template', [
            'courses' => $courses,
            'intakes' => $intakes,
            'selectedCourseId' => $selectedCourseId,
            'selectedIntakeId' => $selectedIntakeId,
            'practicalSubjects' => $practicalSubjects,
            'theorySubjects' => $theorySubjects,
            'practicalTotals' => $this->templateTotals($practicalSubjects),
        ]);
    }

    /**
     * NEW — Excel export of the Practical template (Subject / Demonstrator
     * Time / Practical Time) for a selected intake + course, with a totals row.
     */
    public function exportTemplatePractical(Request $request)
    {
        $course = $this->requireTemplateCourse($request);
        $intakeId = $request->filled('intake_id') ? (int) $request->input('intake_id') : null;
        $rows = $this->templateSubjectRows($course->id, $intakeId, 'P');

        return Excel::download(
            $this->templateExport($rows, true, $this->templateTotals($rows)),
            'practical-template-' . Str::slug($course->name) . '-' . now()->format('Y-m-d_His') . '.xlsx'
        );
    }

    /**
     * NEW — Excel export of the Theory template (Subject only) for a
     * selected intake + course.
     */
    public function exportTemplateTheory(Request $request)
    {
        $course = $this->requireTemplateCourse($request);
        $intakeId = $request->filled('intake_id') ? (int) $request->input('intake_id') : null;

        return Excel::download(
            $this->templateExport($this->templateSubjectRows($course->id, $intakeId, 'T'), false),
            'theory-template-' . Str::slug($course->name) . '-' . now()->format('Y-m-d_His') . '.xlsx'
        );
    }

    private function requireTemplateCourse(Request $request): Course
    {
        $courseId = (int) $request->input('course_id');
        $course = $courseId ? Course::find($courseId) : null;

        abort_if(!$course, 404, 'Please select a course.');

        return $course;
    }

    /** Intakes that have subjects assigned for this course, newest first. */
    private function templateIntakesForCourse(int $courseId)
    {
        $intakeIds = AssignSubjects::where('course_id', $courseId)
            ->whereNotNull('intake_id')
            ->distinct()
            ->pluck('intake_id');

        return \App\Models\Intake::whereIn('id', $intakeIds)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get(['id', 'name', 'start_date']);
    }

    /**
     * Subject list for the template page/export — the subjects assigned to
     * this intake + course (name + planned demonstrator/practical time, from
     * assign_subjects), with NO student and NO attendance data at all.
     * Without an intake it falls back to every intake's assignments for the
     * course (the old behaviour). Deliberately separate from
     * buildSubjectRows() below (per-student) rather than reusing it.
     */
    private function templateSubjectRows(int $courseId, ?int $intakeId, string $subjectType): array
    {
        $assignments = AssignSubjects::where('course_id', $courseId)
            ->when($intakeId, fn($q) => $q->where('intake_id', $intakeId))
            ->orderBy('id')
            ->get(['subject_id', 'demonstrator_time', 'practical_time'])
            ->keyBy('subject_id');

        if ($assignments->isEmpty()) {
            return [];
        }

        $subjects = Subject::whereIn('id', $assignments->keys())
            ->where('type', $subjectType)
            ->get(['id', 'name']);

        $assignOrder = array_flip($assignments->keys()->all());
        $subjects = $subjects->sortBy(fn($s) => $assignOrder[$s->id] ?? PHP_INT_MAX)->values();

        $rows = [];

        foreach ($subjects as $subject) {
            $assignment = $assignments->get($subject->id);

            $rows[] = [
                'subject' => $subject->name,
                'demonstrator_time' => $this->formatPlannedTime($assignment->demonstrator_time ?? null),
                'practical_time' => $this->formatPlannedTime($assignment->practical_time ?? null),
                'demonstrator_minutes' => $this->parsePlannedMinutes($assignment->demonstrator_time ?? null),
                'practical_minutes' => $this->parsePlannedMinutes($assignment->practical_time ?? null),
            ];
        }

        return $rows;
    }

    /**
     * "want added total amaounts" (attendance time totals, template only) —
     * total planned Demonstrator time, Practical time and both together.
     */
    private function templateTotals(array $rows): array
    {
        $demo = array_sum(array_column($rows, 'demonstrator_minutes'));
        $practical = array_sum(array_column($rows, 'practical_minutes'));

        return [
            'subjects' => count($rows),
            'demonstrator' => $this->formatMinutes($demo),
            'practical' => $this->formatMinutes($practical),
            'overall' => $this->formatMinutes($demo + $practical),
        ];
    }

    /**
     * Single-sheet Excel export for the template page — an anonymous class
     * implementing the Laravel Excel concerns directly, so this stays in
     * the controller with no separate Export class file.
     */
    private function templateExport(array $rows, bool $includeTimes, ?array $totals = null)
    {
        return new class($rows, $includeTimes, $totals) implements FromArray, WithHeadings, ShouldAutoSize {
            protected array $rows;
            protected bool $includeTimes;
            protected ?array $totals;

            public function __construct(array $rows, bool $includeTimes, ?array $totals)
            {
                $this->rows = $rows;
                $this->includeTimes = $includeTimes;
                $this->totals = $totals;
            }

            public function headings(): array
            {
                return $this->includeTimes
                    ? ['No', 'Subject', 'Demonstrator Time', 'Practical Time']
                    : ['No', 'Subject'];
            }

            public function array(): array
            {
                $out = [];

                foreach ($this->rows as $index => $row) {
                    $out[] = $this->includeTimes
                        ? [$index + 1, $row['subject'], $row['demonstrator_time'], $row['practical_time']]
                        : [$index + 1, $row['subject']];
                }

                if ($this->includeTimes && $this->totals) {
                    $out[] = ['', 'Total (hh:mm)', $this->totals['demonstrator'], $this->totals['practical']];
                    $out[] = ['', 'Total Demonstrator + Practical (hh:mm)', $this->totals['overall'], ''];
                }

                return $out;
            }
        };
    }

    /**
     * All of show()'s original body, pulled into its own method. Behavior
     * is unchanged from the original: throws a RuntimeException when the
     * student has no assigned courses, which show() catches and turns into
     * the same back()->with('error', ...) response as before.
     */
    private function buildCardData($id, Request $request): array
    {
        $student = Student::with('branch')->findOrFail($id);

        // Close any Daily Attendance left without a time-out on earlier days,
        // so the card shows the automatic 5 PM (or last-activity) out time.
        ScanAttendanceController::autoCloseMissingDailyOut();

        // One enrolment per course. When a student has more than one row for
        // the same course (e.g. stu-40110: intake 77 "return", then intake 79
        // "start"), use the active one — start/complete first, then pending,
        // returned last; newest wins within the same status. Previously the
        // OLDEST row was used, so a returned enrolment (and its intake's
        // subject list) could be shown instead of the real one.
        $statusRank = ['start' => 0, 'complete' => 0, 'pending' => 1, 'return' => 2];

        $studentCourses = StudentCourse::with('course:id,name')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->filter(fn($sc) => $sc->course)
            ->groupBy('course_id')
            ->map(fn($rows) => $rows->sortBy([
                fn($a, $b) => ($statusRank[$a->status] ?? 3) <=> ($statusRank[$b->status] ?? 3),
                fn($a, $b) => $b->id <=> $a->id,
            ])->first())
            ->sortBy('id')
            ->values();

        if ($studentCourses->isEmpty()) {
            throw new \RuntimeException('This student has no assigned courses.');
        }

        $requestedCourseId = $request->input('course_id');
        $validCourseIds = $studentCourses->pluck('course_id');

        $selectedCourseId = $validCourseIds->contains((int) $requestedCourseId)
            ? (int) $requestedCourseId
            : $studentCourses->last()->course_id;

        $selectedEnrolment = $studentCourses->firstWhere('course_id', $selectedCourseId);
        $selectedCourse = $selectedEnrolment->course;

        $practical = $this->buildSubjectRows($student->id, $selectedCourseId, $selectedEnrolment->intake_id, 'P');
        $theory = $this->buildSubjectRows($student->id, $selectedCourseId, $selectedEnrolment->intake_id, 'T');

        $beforeChecking = $this->buildCheckpointGroup('පෙර පණගැවුම් පරික්ෂාව', $student->id, $selectedCourseId, 'before_checking');
        $afterChecking = $this->buildCheckpointGroup('පසු පණගැවුම් පරික්ෂාව', $student->id, $selectedCourseId, 'after_checking');
        $courseAttendance = $this->buildCheckpointGroup('නිරීක්ෂණ මිනිත්තුව', $student->id, $selectedCourseId, null);

        $courseAttendance = $this->applyNetDurationToCourseAttendance(
            $courseAttendance,
            $beforeChecking['intervalsByDate'],
            $afterChecking['intervalsByDate'],
            $theory['intervalsByDate'],
            $practical['intervalsByDate']
        );

        $doingTotalDemoMinutes = $courseAttendance['total_minutes'];
        $doingTotalDemoTime = $this->formatMinutes($doingTotalDemoMinutes);

        $courseAttendanceCompleted = $practical['totalDemonstratorMinutes'] > 0
            ? $doingTotalDemoMinutes >= $practical['totalDemonstratorMinutes']
            : null;

        return [
            'student' => $student,
            'courses' => $studentCourses,
            'selectedCourseId' => $selectedCourseId,
            'selectedCourse' => $selectedCourse,
            'selectedIntakeName' => optional(\App\Models\Intake::find($selectedEnrolment->intake_id))->name,
            // Category of THIS enrolment (Student Intake & Courses row), not the
            // student's current category or an invoice's.
            'selectedCategoryName' => $selectedEnrolment->student_category_id
                ? \App\Models\StudentCategory::whereKey($selectedEnrolment->student_category_id)->value('category_name')
                : null,
            'practicalSubjects' => $practical['rows'],
            'practicalTotalDemonstratorTime' => $practical['totalDemonstratorTime'],
            'practicalTotalPracticalTime' => $practical['totalPracticalTime'],
            'practicalTotalActualTime' => $this->formatMinutes($practical['totalActualMinutes']),
            'theorySubjects' => $theory['rows'],
            'theoryTotalActualTime' => $this->formatMinutes($theory['totalActualMinutes']),
            'beforeChecking' => $beforeChecking,
            'afterChecking' => $afterChecking,
            'courseAttendance' => $courseAttendance,
            'doingTotalDemoTime' => $doingTotalDemoTime,
            'courseAttendanceCompleted' => $courseAttendanceCompleted,
        ];
    }

    private function buildSubjectRows(int $studentId, int $courseId, ?int $intakeId, string $subjectType): array
    {
        $assignments = AssignSubjects::where('course_id', $courseId)
            ->when($intakeId, fn($q) => $q->where('intake_id', $intakeId))
            ->orderBy('id')
            ->get(['subject_id', 'demonstrator_time', 'practical_time'])
            ->keyBy('subject_id');

        $subjects = Subject::whereIn('id', $assignments->keys())
            ->where('type', $subjectType)
            ->get(['id', 'name']);

        $assignOrder = array_flip($assignments->keys()->all());
        $subjects = $subjects->sortBy(fn($s) => $assignOrder[$s->id] ?? PHP_INT_MAX)->values();

        $totalDemonstratorMinutes = 0;
        $totalPracticalMinutes = 0;

        foreach ($subjects as $subject) {
            $assignment = $assignments->get($subject->id);
            $totalDemonstratorMinutes += $this->parsePlannedMinutes($assignment->demonstrator_time ?? null);
            $totalPracticalMinutes += $this->parsePlannedMinutes($assignment->practical_time ?? null);
        }

        $totals = [
            'totalDemonstratorTime' => $this->formatMinutes($totalDemonstratorMinutes),
            'totalPracticalTime' => $this->formatMinutes($totalPracticalMinutes),
            'totalDemonstratorMinutes' => $totalDemonstratorMinutes,
            'totalPracticalMinutes' => $totalPracticalMinutes,
        ];

        if ($subjects->isEmpty()) {
            return array_merge(['rows' => [], 'totalActualMinutes' => 0, 'minutesByDate' => [], 'intervalsByDate' => []], $totals);
        }

        $sessions = SubjectAttendanceSession::with([
            'vehicle:id,name,vehicle_number',
            'markedInBy:id,name',
            'markedOutBy:id,name',
        ])
            ->where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->whereNull('checkpoint_type')
            ->orderBy('attendance_date')
            ->orderBy('time_in')
            ->get();

        $sessionsBySubject = $sessions->groupBy('subject_id');

        $rows = [];

        foreach ($subjects as $subject) {
            $assignment = $assignments->get($subject->id);
            $subjectSessions = $sessionsBySubject->get($subject->id, collect());
            $subjectActualMinutes = 0;

            // Every attendance mark still shows up here, under its own
            // subject — this per-subject list is untouched by the dedup
            // below.
            $instances = $subjectSessions->map(function ($s) use (&$subjectActualMinutes) {
                // AUTO OUT rows count only up to the last real scan that day.
                $minutes = $this->sessionDurationMinutes($s->time_in, $s->counted_time_out);
                $subjectActualMinutes += $minutes;

                return [
                    'date' => $s->attendance_date->format('Y-m-d (D)'),
                    'time_in' => $s->time_in,
                    'time_out' => $s->time_out,
                    'duration' => $this->formatMinutes($minutes),
                    'vehicle' => $s->vehicle->name ?? '-',
                    'marked_by' => $s->is_auto_out
                    ? 'AUTO OUT (' . (optional($s->markedInBy)->name ?? '-') . ')'
                    : (optional($s->markedOutBy)->name ?? optional($s->markedInBy)->name ?? '-'),
                ];
            })->values();

            $plannedPracticalMinutes = $this->parsePlannedMinutes($assignment->practical_time ?? null);
            $showTotal = $instances->count() >= 1;

            $rows[] = [
                'subject' => $subject->name,
                'demonstrator_time' => $this->formatPlannedTime($assignment->demonstrator_time ?? null),
                'practical_time' => $this->formatPlannedTime($assignment->practical_time ?? null),
                'attended_count' => $instances->count(),
                'instances' => $instances,
                'total_duration' => $showTotal ? $this->formatMinutes($subjectActualMinutes) : null,
                'completed' => ($showTotal && $plannedPracticalMinutes > 0)
                    ? ($subjectActualMinutes >= $plannedPracticalMinutes)
                    : null,
            ];
        }

        // Course-wide "Total Completed ... Time" and the per-date minutes
        // used to net Course Attendance: overlapping time is counted ONCE
        // (time ranges are merged per date). Before, only sessions with the
        // exact same in/out second were merged, so e.g. stu-40428's nine
        // theory subjects marked 08:09:30 and 08:09:31 – 05:45 PM counted
        // 09:35 twice (19:10). Each subject's own row above still lists
        // every mark with its own duration.
        $intervalsByDate = [];
        foreach ($sessions as $s) {
            if ($iv = $this->sessionInterval($s)) {
                $intervalsByDate[$s->attendance_date->format('Y-m-d')][] = $iv;
            }
        }

        $totalActualMinutes = 0;
        $minutesByDate = [];

        foreach ($intervalsByDate as $dateKey => $ivs) {
            $intervalsByDate[$dateKey] = $this->mergeIntervals($ivs);
            $minutesByDate[$dateKey] = intdiv($this->intervalSeconds($intervalsByDate[$dateKey]), 60);
            $totalActualMinutes += $minutesByDate[$dateKey];
        }

        return array_merge(['rows' => $rows, 'totalActualMinutes' => $totalActualMinutes, 'minutesByDate' => $minutesByDate, 'intervalsByDate' => $intervalsByDate], $totals);
    }


    private function buildCheckpointGroup(string $title, int $studentId, int $courseId, ?string $checkpointType): array
    {
        $query = SubjectAttendanceSession::with([
            'vehicle:id,name,vehicle_number',
            'markedInBy:id,name',
            'markedOutBy:id,name',
        ])
            ->where('student_id', $studentId)
            ->where('course_id', $courseId);

        if ($checkpointType === null) {
            $query->whereNull('subject_id')->whereNull('checkpoint_type');
        } else {
            $query->where('checkpoint_type', $checkpointType);
        }

        $sessions = $query->orderBy('attendance_date')->orderBy('time_in')->get();

        $totalMinutes = 0;
        $minutesByDate = [];

        $intervalsByDate = [];

        $instances = $sessions->map(function ($s) use (&$totalMinutes, &$minutesByDate, &$intervalsByDate) {
            $minutes = $this->sessionDurationMinutes($s->time_in, $s->counted_time_out);
            $totalMinutes += $minutes;

            $dateKey = $s->attendance_date->format('Y-m-d');
            $minutesByDate[$dateKey] = ($minutesByDate[$dateKey] ?? 0) + $minutes;

            if ($iv = $this->sessionInterval($s)) {
                $intervalsByDate[$dateKey][] = $iv;
            }

            return [
                'date' => $s->attendance_date->format('Y-m-d (D)'),
                'time_in' => $s->time_in,
                'time_out' => $s->time_out,
                'counted_time_out' => $s->counted_time_out,
                'duration' => $this->formatMinutes($minutes),
                'vehicle' => $s->vehicle->name ?? '-',
                'marked_by' => $s->is_auto_out
                    ? 'AUTO OUT (' . (optional($s->markedInBy)->name ?? '-') . ')'
                    : (optional($s->markedOutBy)->name ?? optional($s->markedInBy)->name ?? '-'),
            ];
        })->values();

        foreach ($intervalsByDate as $dateKey => $ivs) {
            $intervalsByDate[$dateKey] = $this->mergeIntervals($ivs);
        }

        return [
            'title' => $title,
            'intervalsByDate' => $intervalsByDate,
            'attended_count' => $instances->count(),
            'total_minutes' => $totalMinutes,
            'total_duration' => $this->formatMinutes($totalMinutes),
            'minutesByDate' => $minutesByDate,
            'instances' => $instances,
        ];
    }

    /**
     * Course attendance "නිරීක්ෂණ මිනිත්තුව" (observation minutes) = the
     * time inside the course attendance (in → out) that is NOT covered by
     * Before/After Checking, Theory or Practical on that date. Worked out on
     * merged time ranges, so overlapping sessions are only taken off once.
     * Before, the per-date SUMS were subtracted: overlapping theory marks
     * (or anything outside the course attendance time) could take off more
     * than the day had, and the row showed 00:00.
     */
    private function applyNetDurationToCourseAttendance(
        array $courseAttendance,
        array $beforeCheckingByDate,
        array $afterCheckingByDate,
        array $theoryByDate,
        array $practicalByDate
    ): array {
        $otherByDate = [];
        foreach ([$beforeCheckingByDate, $afterCheckingByDate, $theoryByDate, $practicalByDate] as $group) {
            foreach ($group as $dateKey => $ivs) {
                $otherByDate[$dateKey] = array_merge($otherByDate[$dateKey] ?? [], $ivs);
            }
        }
        foreach ($otherByDate as $dateKey => $ivs) {
            $otherByDate[$dateKey] = $this->mergeIntervals($ivs);
        }

        // Each course-attendance row: its own time minus the other activity.
        $instances = collect($courseAttendance['instances'])
            ->map(function ($instance) use ($otherByDate) {
                $dateKey = substr($instance['date'], 0, 10);
                $iv = $this->sessionInterval((object) ['time_in' => $instance['time_in'], 'time_out' => $instance['counted_time_out'] ?? $instance['time_out']]);

                if ($iv) {
                    $left = $this->subtractIntervals([$iv], $otherByDate[$dateKey] ?? []);
                    $instance['duration'] = $this->formatMinutes(intdiv($this->intervalSeconds($left), 60));
                }

                return $instance;
            })
            ->values()
            ->all();

        $courseAttendance['instances'] = $instances;

        // Total: per date, the merged course-attendance time minus the
        // other activity (so two overlapping course rows count once).
        $netTotal = 0;
        foreach ($courseAttendance['intervalsByDate'] ?? [] as $dateKey => $ivs) {
            $left = $this->subtractIntervals($ivs, $otherByDate[$dateKey] ?? []);
            $netTotal += intdiv($this->intervalSeconds($left), 60);
        }

        $courseAttendance['total_minutes'] = $netTotal;
        $courseAttendance['total_duration'] = $this->formatMinutes($netTotal);

        return $courseAttendance;
    }

    /**
     * [start, end] seconds of the day for a closed session (end past
     * midnight wraps). Uses the counted time-out (AUTO OUT rows only up to
     * the last real scan that day).
     */
    private function sessionInterval($s): ?array
    {
        $out = $s instanceof SubjectAttendanceSession ? $s->counted_time_out : $s->time_out;

        if (!$s->time_in || !$out) {
            return null;
        }

        $toSec = fn($t) => ((int) $t->format('H')) * 3600 + ((int) $t->format('i')) * 60 + (int) $t->format('s');
        $start = $toSec($s->time_in);
        $end = $toSec($out);

        if ($end < $start) {
            $end += 86400;
        }

        return [$start, $end];
    }

    /** Merge overlapping / touching [start, end] ranges. */
    private function mergeIntervals(array $intervals): array
    {
        usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($intervals as [$start, $end]) {
            if ($merged && $start <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    private function intervalSeconds(array $merged): int
    {
        return array_sum(array_map(fn($iv) => max(0, $iv[1] - $iv[0]), $merged));
    }

    /** $base minus $cut (both lists of [start, end]); result merged. */
    private function subtractIntervals(array $base, array $cut): array
    {
        $result = [];
        $cut = $this->mergeIntervals($cut);

        foreach ($this->mergeIntervals($base) as [$start, $end]) {
            $pieces = [[$start, $end]];
            foreach ($cut as [$cs, $ce]) {
                $next = [];
                foreach ($pieces as [$ps, $pe]) {
                    if ($ce <= $ps || $cs >= $pe) {
                        $next[] = [$ps, $pe];
                        continue;
                    }
                    if ($cs > $ps) {
                        $next[] = [$ps, $cs];
                    }
                    if ($ce < $pe) {
                        $next[] = [$ce, $pe];
                    }
                }
                $pieces = $next;
            }
            $result = array_merge($result, $pieces);
        }

        return $result;
    }

    private function formatPlannedTime($value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return is_numeric($value) ? $value . ' min' : (string) $value;
    }

    private function parsePlannedMinutes($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        if (preg_match('/^(\d{1,3}):(\d{2})$/', trim((string) $value), $m)) {
            return ((int) $m[1] * 60) + (int) $m[2];
        }

        return 0;
    }

    private function formatMinutes(int $minutes): string
    {
        $minutes = max(0, $minutes);

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function sessionDurationMinutes(?Carbon $start, ?Carbon $end): int
    {
        if (!$start || !$end) {
            return 0;
        }

        $start = Carbon::parse($start->format('H:i:s'));
        $end = Carbon::parse($end->format('H:i:s'));

        if ($end->lessThan($start)) {
            $end->addDay();
        }

        return (int) $start->diffInMinutes($end);
    }

    private function duration(?Carbon $start, ?Carbon $end): string
    {
        return $this->formatMinutes($this->sessionDurationMinutes($start, $end));
    }
}