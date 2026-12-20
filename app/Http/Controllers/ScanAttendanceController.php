<?php

namespace App\Http\Controllers;

use App\Models\AssignSubjects;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Subject;
use App\Models\SubjectAttendanceSession;
use App\Models\TrainingVehicle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ScanAttendanceController extends Controller
{
    /**
     * "berfor checking and after checking is want only course id 38 only" —
     * the automatic Before Checking / After Checking rows (and their wait
     * gates) only apply to these courses (38 = Forklift Operator). Every
     * other course skips them entirely. Add more ids here if needed later.
     */
    private const CHECKPOINT_COURSE_IDS = [38];

    /**
     * "auto out karana eka 11.59 p.m time eka dala gahanna" — every
     * attendance session left without a time-out (Daily course attendance,
     * Theory and Practical; not Before/After Checking) is closed with
     * 11:59 PM of that session's own date as its time-out, so it's plainly a
     * system time, not a scan. (Was 6:30 PM — that cut evening-batch
     * students who came in after 6 PM down to 0 minutes.)
     *
     * When time is COUNTED, an AUTO OUT row only counts up to the student's
     * last real scan that day (SubjectAttendanceSession::$counted_time_out),
     * so a forgotten out scan doesn't add hours nobody did.
     */
    public const AUTO_OUT_TIME = '23:59:00';

    /**
     * Runs every night at midnight (routes/console.php) and closes every
     * PREVIOUS day's open sessions — a session is never closed on its own
     * day, so students still on the ground in the evening aren't cut off.
     * The Scan Attendance and Attendance Card pages also run it when opened,
     * so it still happens if the server cron isn't set up.
     */
    public const AUTO_OUT_RUN_TIME = '00:00';

    /**
     * Theory / Practical sessions are auto-closed only from this date on.
     * Older open ones (hundreds, back to August in the data) are left as
     * they are: closing them all at once (old evidence, no real out time) would credit hours of
     * practice time nobody did and could make students "complete". Set to
     * null to close the old ones too. Daily (course) attendance is closed
     * for every previous day, as before.
     */
    public const AUTO_OUT_THEORY_PRACTICAL_FROM = '2026-11-23';

    /**
     * Marker written in the note of every auto-closed row. Also how those
     * rows are recognised (SubjectAttendanceSession::$is_auto_out) — keep
     * this text.
     */
    public const AUTO_OUT_NOTE = 'Auto time-out (no out scan)';

    /**
     * "note eka danna athulen gahuwe maga aruna ekak kiyala" — the full
     * note written on those rows, so anyone reading it knows the time-out
     * was missed and filled in by the system, not scanned.
     */
    public const AUTO_OUT_NOTE_FULL = 'Auto time-out (no out scan) — out scan was missed; time-out 11:59 PM entered by the system';

    /**
     * "can be attendace mark after genarate certificate" — attendance
     * (Daily, Theory, Practical) can still be marked after a certificate
     * has been generated (enrolment status 'complete' is fine too). Set to
     * true to block attendance again once a certificate exists.
     */
    private const BLOCK_ATTENDANCE_AFTER_CERTIFICATE = false;

    public function index()
    {
        // Close any attendance left open on previous days before the page
        // loads — also run every night at midnight by the scheduler, see
        // routes/console.php.
        self::autoCloseMissingDailyOut();


        $userCourseIds = $this->currentUserCourseIds();

        if (!empty($userCourseIds)) {
            $courses = Course::whereIn('id', $userCourseIds)->get();

            $subjectIds = $this->subjectIdsForCourses($userCourseIds);
            $subjects = Subject::where('type', 'T')
                ->whereIn('id', $subjectIds)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type']);
        } else {
            $courses = Course::all();
            $subjects = Subject::where('type', 'T')->orderBy('name')->get(['id', 'name', 'code', 'type']);
        }

        $lastAutoOut = self::lastAutoOutRun();

        return view('pages.student.attendance.index', compact('courses', 'subjects', 'lastAutoOut'));
    }

    // =====================================================================
    // Section 1 — Course attendance
    // =====================================================================

    public function scanCourse(Request $request)
    {
        $request->validate([
            'identifier' => 'required|string',
            'course_id' => 'required|exists:courses,id',
            'vehicle_id' => 'nullable|exists:training_vehicles,id',
            'note' => 'nullable|string|max:1000',
        ]);

        $student = $this->findStudent($request->input('identifier'));

        if (!$student) {
            return $this->notFoundResponse($request->input('identifier'));
        }

        $courseId = $request->input('course_id');

        $studentCourse = StudentCourse::with(['intake:id,name', 'course:id,name'])
            ->where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->whereIn('status', ['start', 'complete'])
            ->latest()
            ->first();

        if (!$studentCourse) {
            return response()->json([
                'status' => 'not_enrolled',
                'message' => "{$student->student_name} has not started this course.",
                'student' => $this->studentPayload($student),
            ], 422);
        }

        // "dont get after genarete attenadens that course related" — once a
        // certificate has been generated for this student's enrolment in
        // this course, the course is done: no more attendance (Daily,
        // Theory, or Practical) should be recorded against it. Checked
        // before the open/close branch below since this blocks the course
        // outright, regardless of whether a session happens to be open.
        if ($this->attendanceLockedByCertificate($student->id, $courseId)) {
            return response()->json([
                'status' => 'certificate_locked',
                'message' => "{$student->student_name} already has a certificate for this course — attendance can no longer be recorded.",
                'student' => $this->studentPayload($student),
            ], 422);
        }

        // If this scan is about to CLOSE an open course session, enforce the
        // "after checking" gate first.
        $openCourse = $this->openCourseSession($student, $courseId);

        if ($openCourse) {
            $gateError = $this->afterCheckingGateError($student, $courseId);

            if ($gateError) {
                return response()->json($gateError, 422);
            }
        } elseif (!$this->hasCoursePayment($student, $courseId)) {

            // "if return payment not any course payment for Daily Attendance
            // course dont attend" — was there ever a payment for this course
            // that has since been fully returned, or was there simply never
            // one? Different message either way, same net effect: blocked.
            if ($this->courseEverPaid($student, $courseId)) {
                return response()->json([
                    'status' => 'payment_returned',
                    'message' => "{$student->student_name}'s payment for this course has been returned — attendance can't be started until a new payment is made.",
                    'student' => $this->studentPayload($student),
                ], 422);
            }

            return response()->json([
                'status' => 'no_payment',
                'message' => "{$student->student_name} has no payment recorded for this course yet — attendance can't be started until a payment is made.",
                'student' => $this->studentPayload($student),
            ], 422);
        }

        $result = DB::transaction(fn() => $this->markSession(
            $student,
            $studentCourse->intake_id,
            $courseId,
            null,
            $request->input('vehicle_id'),
            $request->input('note')
        ));
        $result['course_id'] = $courseId;

        $response = [
            'status' => 'ok',
            'student' => $this->studentPayload($student),
            'intake_name' => $studentCourse->intake->name ?? null,
            'results' => [$result],
            'subject_progress' => [
                $courseId => $this->subjectCompletion((int) $student->id, $studentCourse->intake_id ? (int) $studentCourse->intake_id : null, (int) $courseId),
            ],
        ];

        // Opening a course session auto-creates its own "before checking"
        // attendance row (max one per student/course/day) — surfaced here
        // too, so it shows up in Today's Scans immediately, not just after
        // the next page load. Only for the courses in CHECKPOINT_COURSE_IDS.
        if ($result['action'] === 'in' && $this->usesCheckpoints($courseId)) {
            $checkpoint = $this->stampBeforeChecking(
                $student->id,
                $studentCourse->intake_id,
                $courseId,
                now(),
                Auth::id()
            );

            $response['before_checking'] = [
                'starts_at' => $checkpoint->time_in->format('h:i A'),
                'ends_at' => $checkpoint->time_out->format('h:i A'),
                'by' => optional(Auth::user())->name,
                'course' => $studentCourse->course->name ?? null,
                'course_id' => (int) $courseId,
            ];
        }

        // Fee balance check — advisory only, never blocks the scan.
        // fee_invoice.student_id -> paid_courses.invoice_id -> course_id.
        $balanceAlert = $this->courseBalanceAlert($student, $courseId);

        if ($balanceAlert) {
            $response['balance_alert'] = $balanceAlert;
        }

        return response()->json($response);
    }

    // =====================================================================
    // Section 2 — Subject attendance (one or more subjects, any student)
    // =====================================================================

    public function allSubjects()
    {

        $userCourseIds = $this->currentUserCourseIds();

        $query = Subject::where('type', 'T');

        if (!empty($userCourseIds)) {
            $query->whereIn('id', $this->subjectIdsForCourses($userCourseIds));
        }

        return response()->json([
            'subjects' => $query->orderBy('name')->get(['id', 'name', 'code', 'type']),
        ]);
    }

    public function scanSubject(Request $request)
    {
        $request->validate([
            'identifier' => 'required|string',
            'subject_ids' => 'required|array|min:1',
            'subject_ids.*' => 'exists:subjects,id',
            'vehicle_id' => 'nullable|exists:training_vehicles,id',
            'note' => 'nullable|string|max:1000',
        ]);

        $student = $this->findStudent($request->input('identifier'));

        if (!$student) {
            return $this->notFoundResponse($request->input('identifier'));
        }

        $enrolments = $this->activeEnrolments($student);

        if ($enrolments->isEmpty()) {
            return $this->noEnrolmentResponse($student);
        }

        $vehicleId = $request->input('vehicle_id');
        $note = $request->input('note');
        $results = [];

        DB::transaction(function () use ($request, $student, $enrolments, $vehicleId, $note, &$results) {
            foreach ($request->input('subject_ids') as $subjectId) {
                $matches = $this->enrolmentsAssignedSubject($enrolments, $subjectId);

                if ($matches->isEmpty()) {
                    $results[] = [
                        'action' => 'not_assigned',
                        'subject_id' => $subjectId,
                    ];
                    continue;
                }

                // Same subject can be assigned under more than one of the
                // student's active courses (e.g. two courses started
                // together) — mark attendance under all of them.
                foreach ($matches as $enrolment) {
                    // "dont get after genarete attenadens that course
                    // related" — skip any course this subject is assigned
                    // under that already has a certificate generated; report
                    // it back per-course like not_assigned, rather than
                    // silently dropping it.
                    if ($this->attendanceLockedByCertificate($student->id, $enrolment->course_id)) {
                        $results[] = [
                            'action' => 'certificate_locked',
                            'subject_id' => $subjectId,
                            'course_id' => $enrolment->course_id,
                        ];
                        continue;
                    }

                    // "StudentCourse has that select course related but not
                    // any invoice payment ... or refunt that course invoice
                    // that time that course dont consider in that course
                    // (course or subject attenadance)" — same net-of-returns
                    // payment gate Daily Attendance (scanCourse) already
                    // enforces before it'll open a course, applied here too:
                    // no invoice ever raised for this course at all, or one
                    // was raised and has since been fully returned — either
                    // way this enrolment is skipped for Subject/Theory
                    // attendance, same per-course reporting style as
                    // not_assigned/certificate_locked above rather than
                    // failing the whole scan.
                    if (!$this->hasCoursePayment($student, $enrolment->course_id)) {
                        $results[] = [
                            'action' => $this->courseEverPaid($student, $enrolment->course_id)
                                ? 'payment_returned'
                                : 'no_payment',
                            'subject_id' => $subjectId,
                            'course_id' => $enrolment->course_id,
                        ];
                        continue;
                    }

                    // "theory attendace ... dont do limt for one" — a theory
                    // subject can be attended any number of times by the same
                    // student (each scan opens or closes a session), so
                    // allowRepeat is on, same as practical.
                    $result = $this->markSession(
                        $student,
                        $enrolment->intake_id,
                        $enrolment->course_id,
                        $subjectId,
                        $vehicleId,
                        $note,
                        true
                    );
                    $result['subject_id'] = $subjectId;
                    $result['course_id'] = $enrolment->course_id;
                    $results[] = $result;
                }
            }
        });

        return response()->json([
            'status' => 'ok',
            'student' => $this->studentPayload($student),
            'results' => $results,
            'subject_progress' => $this->subjectProgressForResults($student, $enrolments, $results),
            'balance_alerts' => $this->courseBalanceAlerts($student, $results),
        ]);
    }

    // =====================================================================
    // Section 3 — Student-first, practical subjects only
    // =====================================================================


    public function resolvePracticalSubjects(Request $request)
    {
        $request->validate([
            'identifier' => 'required|string',
        ]);

        $student = $this->findStudent($request->input('identifier'));

        if (!$student) {
            return $this->notFoundResponse($request->input('identifier'));
        }

        $enrolments = $this->activeEnrolments($student);

        if ($enrolments->isEmpty()) {
            return $this->noEnrolmentResponse($student);
        }

        $subjects = collect();
        $branchIds = [];
        $hadAssignedPractical = false;
        $hadCertificateLockedCourse = false;
        $enrolmentCategoryIds = [];

        foreach ($enrolments as $enrolment) {
            $subjectIds = AssignSubjects::where('intake_id', $enrolment->intake_id)
                ->where('course_id', $enrolment->course_id)
                ->pluck('subject_id');

            if ($subjectIds->isEmpty()) {
                continue;
            }

            $practicalSubjects = Subject::whereIn('id', $subjectIds)
                ->where('type', 'P')
                ->get(['id', 'name']);

            if ($practicalSubjects->isEmpty()) {
                continue;
            }

            $hadAssignedPractical = true;

            // "dont get after genarete attenadens that course related" — a
            // course that already has a certificate is done; don't even
            // offer its practical subjects for picking.
            if ($this->attendanceLockedByCertificate($student->id, $enrolment->course_id)) {
                $hadCertificateLockedCourse = true;
                continue;
            }

            if (!$this->openCourseSession($student, $enrolment->course_id)) {
                continue;
            }

            // Category of this enrolment (Student Intake & Courses) — shown
            // next to the student's name in the subject picker.
            if ($enrolment->student_category_id) {
                $enrolmentCategoryIds[] = (int) $enrolment->student_category_id;
            }

            foreach ($practicalSubjects as $s) {
                $doneCount = SubjectAttendanceSession::where('student_id', $student->id)
                    ->where('course_id', $enrolment->course_id)
                    ->where('subject_id', $s->id)
                    ->notCheckpoint()
                    ->whereNotNull('time_in')
                    ->count();

                // TODAY-only count — drives the "Done Nx today" badge.
                $doneToday = SubjectAttendanceSession::where('student_id', $student->id)
                    ->where('course_id', $enrolment->course_id)
                    ->where('subject_id', $s->id)
                    ->whereDate('attendance_date', now()->toDateString())
                    ->notCheckpoint()
                    ->whereNotNull('time_in')
                    ->count();


                $openSession = SubjectAttendanceSession::where('student_id', $student->id)
                    ->where('course_id', $enrolment->course_id)
                    ->where('subject_id', $s->id)
                    ->whereDate('attendance_date', now()->toDateString())
                    ->notCheckpoint()
                    ->open()
                    ->first(['id', 'vehicle_id']);
                $isOpen = (bool) $openSession;

                // "e subject eka issarahin kiparak karada (before 1x, 2x)
                // wenuwata — complete da nadda time eken, complete naththan
                // thawa kochchara time ekak oneda" — practice time done vs
                // required for this subject (same rule as the Practical Card).
                $progress = $this->practiceProgress($student->id, $enrolment->intake_id, $enrolment->course_id, $s->id);

                $existing = $subjects->get($s->id);
                $subjects->put($s->id, [
                    'name' => $s->name,
                    'done_count' => max($existing['done_count'] ?? 0, $doneCount),
                    'done_today' => max($existing['done_today'] ?? 0, $doneToday),
                    'is_open' => ($existing['is_open'] ?? false) || $isOpen,
                    'open_vehicle_id' => $existing['open_vehicle_id'] ?? optional($openSession)->vehicle_id,
                    'progress' => $existing['progress'] ?? $progress,
                ]);
            }

            if (!is_null($enrolment->branch_id)) {
                $branchIds[] = $enrolment->branch_id;
            }
        }

        if ($subjects->isEmpty()) {
            if ($hadCertificateLockedCourse) {
                return response()->json([
                    'status' => 'certificate_locked',
                    'message' => "{$student->student_name} already has a certificate for this course — practical attendance can no longer be recorded.",
                    'student' => $this->studentPayload($student),
                ], 422);
            }

            if ($hadAssignedPractical) {
                return response()->json([
                    'status' => 'practical_not_started',
                    'message' => "{$student->student_name}'s course attendance hasn't been started (or has already ended) today — start course attendance before practical attendance.",
                    'student' => $this->studentPayload($student),
                ], 422);
            }

            return response()->json([
                'status' => 'no_practical_subjects',
                'message' => "{$student->student_name} has no practical subjects assigned under their active courses.",
                'student' => $this->studentPayload($student),
            ], 422);
        }


        $vehicles = TrainingVehicle::active()
            ->forBranches($this->resolveVehicleBranchIds(array_values(array_unique($branchIds))))
            ->orderBy('name')
            ->get(['id', 'name', 'vehicle_number']);

        return response()->json([
            'status' => 'select_subject',
            'student' => $this->studentPayload($student),
            'category' => \App\Models\StudentCategory::whereIn('id', array_unique($enrolmentCategoryIds))
                ->pluck('category_name')->implode(', ') ?: null,
            'subjects' => $subjects->map(fn($data, $id) => [
                'id' => $id,
                'name' => $data['name'],
                'done_count' => $data['done_count'],
                'done_today' => $data['done_today'],
                'is_open' => $data['is_open'],
                'open_vehicle_id' => $data['open_vehicle_id'] ?? null,
                'progress' => $data['progress'] ?? null,
            ])->values(),
            'vehicles' => $vehicles,
        ]);
    }

    public function scanPractical(Request $request)
    {
        $request->validate([
            'identifier' => 'required|string',
            'subject_id' => 'required|exists:subjects,id',
            // Vehicle is mandatory to START a practical session. When ENDING
            // one that already has a vehicle, the vehicle it started with is
            // used (no need to pick it again) — see practicalVehicleError().
            'vehicle_id' => 'nullable|exists:training_vehicles,id',
            'note' => 'nullable|string|max:1000',
        ]);

        $student = $this->findStudent($request->input('identifier'));

        if (!$student) {
            return $this->notFoundResponse($request->input('identifier'));
        }

        $enrolments = $this->activeEnrolments($student);

        if ($enrolments->isEmpty()) {
            return $this->noEnrolmentResponse($student);
        }

        $subjectId = $request->input('subject_id');
        $vehicleId = $request->input('vehicle_id');
        $note = $request->input('note');
        $matches = $this->enrolmentsAssignedSubject($enrolments, $subjectId);

        if ($matches->isEmpty()) {
            return response()->json([
                'status' => 'not_assigned',
                'message' => 'This subject is not assigned under any of this student\'s active courses.',
                'student' => $this->studentPayload($student),
            ], 422);
        }

        // "dont get after genarete attenadens that course related" — drop any
        // matched enrolment whose course already has a certificate before
        // even checking whether its course attendance is open.
        $matches = $matches->reject(function ($enrolment) use ($student) {
            return $this->attendanceLockedByCertificate($student->id, $enrolment->course_id);
        })->values();

        if ($matches->isEmpty()) {
            return response()->json([
                'status' => 'certificate_locked',
                'message' => "{$student->student_name} already has a certificate for this course — practical attendance can no longer be recorded.",
                'student' => $this->studentPayload($student),
            ], 422);
        }

        // Narrow down to enrolments whose course attendance is currently
        // open — practical attendance can't be started/continued otherwise.
        $eligible = [];

        foreach ($matches as $enrolment) {
            $courseSession = $this->openCourseSession($student, $enrolment->course_id);

            if ($courseSession) {
                $eligible[] = ['enrolment' => $enrolment, 'course_session' => $courseSession];
            }
        }

        if (empty($eligible)) {
            return response()->json([
                'status' => 'course_not_open',
                'message' => "Course attendance for this subject's course hasn't been started (or has already ended) today.",
                'student' => $this->studentPayload($student),
            ], 422);
        }

        foreach ($eligible as $item) {
            $gateError = $this->practicalGateError($student, $item['enrolment']->course_id);

            if ($gateError) {
                return response()->json(array_merge($gateError, [
                    'student' => $this->studentPayload($student),
                ]), 422);
            }

            $concurrencyError = $this->practicalConcurrencyError($student, $item['enrolment']->course_id, $subjectId);

            if ($concurrencyError) {
                return response()->json(array_merge($concurrencyError, [
                    'student' => $this->studentPayload($student),
                ]), 422);
            }

            $vehicleError = $this->practicalVehicleError($student, $item['enrolment']->course_id, $subjectId, $vehicleId);

            if ($vehicleError) {
                return response()->json(array_merge($vehicleError, [
                    'student' => $this->studentPayload($student),
                ]), 422);
            }
        }

        $results = [];
        $afterCheckingEvents = [];

        DB::transaction(function () use ($eligible, $student, $subjectId, $vehicleId, $note, &$results, &$afterCheckingEvents) {
            foreach ($eligible as $item) {
                $enrolment = $item['enrolment'];

                $result = $this->markSession(
                    $student,
                    $enrolment->intake_id,
                    $enrolment->course_id,
                    $subjectId,
                    $vehicleId,
                    $note,
                    true // allowRepeat — practical can be done multiple times a day
                );
                $result['subject_id'] = $subjectId;
                $result['course_id'] = $enrolment->course_id;
                $result['progress'] = $this->practiceProgress(
                    (int) $student->id,
                    $enrolment->intake_id ? (int) $enrolment->intake_id : null,
                    (int) $enrolment->course_id,
                    (int) $subjectId
                );
                $results[] = $result;

                // Closing a practical session (re)stamps the "after
                // checking" attendance row for this course — a real,
                // visible entry (marked by whoever just closed this
                // practical session), always reflecting only the LATEST
                // practical close for this course (max one row per
                // student/course/day, updated in place each time).
                if ($result['action'] === 'out' && $this->usesCheckpoints($enrolment->course_id)) {
                    $checkpoint = $this->stampAfterChecking(
                        $student->id,
                        $enrolment->intake_id,
                        $enrolment->course_id,
                        now(),
                        Auth::id()
                    );

                    $afterCheckingEvents[] = [
                        'starts_at' => $checkpoint->time_in->format('h:i A'),
                        'ends_at' => $checkpoint->time_out->format('h:i A'),
                        'by' => optional(Auth::user())->name,
                        'course' => $enrolment->course->name ?? null,
                        'course_id' => (int) $enrolment->course_id,
                    ];
                }
            }
        });

        return response()->json([
            'status' => 'ok',
            'student' => $this->studentPayload($student),
            'results' => $results,
            'after_checking' => $afterCheckingEvents,
            'subject_progress' => $this->subjectProgressForResults($student, $enrolments, $results),
            'balance_alerts' => $this->courseBalanceAlerts($student, $results),
        ]);
    }

    private function practicalVehicleError(Student $student, int $courseId, int $subjectId, ?int $vehicleId): ?array
    {
        $open = SubjectAttendanceSession::with('vehicle')
            ->where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->where('subject_id', $subjectId)
            ->whereDate('attendance_date', now()->toDateString())
            ->notCheckpoint()
            ->open()
            ->first();

        if (!$open) {
            if (is_null($vehicleId)) {
                return [
                    'status' => 'vehicle_required',
                    'message' => 'Select a vehicle before starting practical attendance.',
                ];
            }

            // "if in some vehicall without out cant be still in onther
            // student in that vehical. but vehical name 'Common' is dont
            // consider" — a vehicle that's already checked out (an open
            // practical session, time_in set, no time_out yet) under a
            // DIFFERENT student can't be picked to start a new session,
            // since that would mean two students "using" the same physical
            // vehicle at once. Only checked here, on the START branch —
            // closing an existing session (the branch below) never claims a
            // new vehicle, so it's not subject to this. The "Common"
            // vehicle is a shared/pool vehicle, explicitly exempt.
            return $this->vehicleInUseError($vehicleId, $student->id);
        }

        // Ending a session: the vehicle it was started with is already known,
        // so no vehicle needs to be picked again.
        if (is_null($vehicleId)) {
            return is_null($open->vehicle_id) ? [
                'status' => 'vehicle_required',
                'message' => 'Select a vehicle before ending practical attendance.',
            ] : null;
        }

        // A session started before the vehicle became mandatory may have no
        // vehicle — any vehicle is accepted to close it.
        if (!is_null($open->vehicle_id) && (int) $vehicleId !== (int) $open->vehicle_id) {
            $startedWith = $open->vehicle->name ?? null;
            return [
                'status' => 'vehicle_mismatch',
                'message' => $startedWith
                    ? "Selected vehicle doesn't match the vehicle this session was started with ({$startedWith}) — select that vehicle."
                    : "Selected vehicle doesn't match the vehicle this session was started with — select the original vehicle.",
            ];
        }

        return null;
    }

    /**
     * "if in some vehicall without out cant be still in onther student in
     * that vehical. but vehical name 'Common' is dont consider" — a vehicle
     * currently checked out under a still-open practical session (time_in
     * set, time_out still null) belonging to a DIFFERENT student can't be
     * picked to start a new practical session, since the same physical
     * vehicle can't really be with two students at once. The vehicle named
     * "Common" (a shared/pool vehicle, by exact name — matched
     * case-insensitively in case of stray capitalization) is deliberately
     * exempt from this rule, matching "is dont consider" — it can be picked
     * freely regardless of how many other open sessions are using it.
     *
     * Deliberately NOT scoped to the same course/subject the way
     * practicalConcurrencyError() is above — a vehicle is one physical
     * object shared across the whole branch, so this checks for ANY other
     * student's open session today, any course/subject, using this vehicle.
     */
    private function vehicleInUseError(?int $vehicleId, int $excludeStudentId): ?array
    {
        if (is_null($vehicleId)) {
            return null;
        }

        $vehicle = TrainingVehicle::find($vehicleId);

        if (!$vehicle || strcasecmp(trim((string) $vehicle->name), 'Common') === 0) {
            return null;
        }

        $openSession = SubjectAttendanceSession::with('student:id,student_name')
            ->where('vehicle_id', $vehicleId)
            ->where('student_id', '!=', $excludeStudentId)
            ->whereDate('attendance_date', now()->toDateString())
            ->notCheckpoint()
            ->open()
            ->first();

        if (!$openSession) {
            return null;
        }

        $otherStudentName = $openSession->student->student_name ?? 'another student';

        return [
            'status' => 'vehicle_in_use',
            'message' => "This vehicle ({$vehicle->name}) is already checked out to {$otherStudentName} and hasn't been checked back in — select a different vehicle, or wait until it's checked back in.",
        ];
    }


    // =====================================================================
    // Today's scans (server-persisted, shared across all authenticated users)
    // =====================================================================
    public function todayLog()
    {
        $userId = Auth::id();


        $sessions = SubjectAttendanceSession::with([
            'student:id,student_name,admission_number',
            'subject:id,name,type',
            'course:id,name',
            'markedInBy:id,name',
            'markedOutBy:id,name',
            'vehicle:id,name,vehicle_number',
        ])
            ->whereDate('attendance_date', now()->toDateString())
            ->where(function ($q) use ($userId) {
                $q->where('marked_in_by', $userId)
                    ->orWhere('marked_out_by', $userId);
            })
            ->orderBy('id')
            ->get();

        $rows = [];
        $progressCache = [];
        $subjectsCache = [];

        foreach ($sessions as $session) {
            // Theory / Practical subjects completed so far for this
            // student + course (same count as Certificate Management).
            $subjectsKey = $session->student_id . '|' . $session->intake_id . '|' . $session->course_id;
            if (!array_key_exists($subjectsKey, $subjectsCache)) {
                $subjectsCache[$subjectsKey] = $this->subjectCompletion(
                    (int) $session->student_id,
                    $session->intake_id ? (int) $session->intake_id : null,
                    (int) $session->course_id
                );
            }
            $subjects = $subjectsCache[$subjectsKey];

            if ($session->isCheckpoint()) {
                $rows[] = $this->checkpointLogRow($session) + ['subjects' => $subjects];
                continue;
            }

            $studentName = $session->student->student_name ?? '-';
            $regNo = $session->student->admission_number ?? '-';
            $courseName = $session->course->name ?? '-';
            $subjectLabel = $session->subject->name ?? 'Daily Attendance';

            // Read-only "practice time not completed yet" for practical
            // subjects — planned practical time minus everything done so far.
            $progress = null;
            if ($session->subject_id && optional($session->subject)->type === 'P') {
                $key = $session->student_id . '|' . $session->intake_id . '|' . $session->course_id . '|' . $session->subject_id;
                if (!array_key_exists($key, $progressCache)) {
                    $progressCache[$key] = $this->practiceProgress(
                        (int) $session->student_id,
                        $session->intake_id ? (int) $session->intake_id : null,
                        (int) $session->course_id,
                        (int) $session->subject_id
                    );
                }
                $progress = $progressCache[$key];
            }

            if ($session->time_in) {
                $rows[] = [
                    'session_id' => $session->id,
                    'sort' => $session->time_in->timestamp,
                    'time' => $session->time_in->format('h:i A'),
                    'student' => $studentName,
                    'reg_no' => $regNo,
                    'course' => $courseName,
                    'subject' => $subjectLabel,
                    'action' => 'Time In',
                    'status' => 'OK',
                    'cls' => 'action-in',
                    'pill' => 'pill-in',
                    'undoable' => is_null($session->time_out),
                    'progress' => $progress,
                    'subjects' => $subjects,
                    'vehicle' => $this->vehicleLabel($session->vehicle),
                ];
            }

            if ($session->time_out) {
                $isAutoOut = $session->is_auto_out;
                $rows[] = [
                    'session_id' => $session->id,
                    'sort' => $session->time_out->timestamp,
                    'time' => $session->time_out->format('h:i A'),
                    'student' => $studentName,
                    'reg_no' => $regNo,
                    'course' => $courseName,
                    'subject' => $subjectLabel,
                    'action' => $isAutoOut ? 'Time Out (AUTO)' : 'Time Out',
                    'status' => $isAutoOut ? 'Auto out' : 'OK',
                    'cls' => $isAutoOut ? 'action-already' : 'action-out',
                    'pill' => $isAutoOut ? 'pill-error' : 'pill-out',
                    'undoable' => !$isAutoOut,
                    'progress' => $progress,
                    'subjects' => $subjects,
                    'vehicle' => $this->vehicleLabel($session->vehicle),
                ];
            }
        }

        usort($rows, fn($a, $b) => $a['sort'] <=> $b['sort']);

        return response()->json(['rows' => $rows]);
    }

    /**
     * How many Theory and Practical subjects this student has COMPLETED in
     * this course, out of how many are assigned to the intake + course.
     * Same rule as Certificate Management's "Theory Subjects" / "Practical
     * Subjects" columns (CertificateController::countSubjectCompletion()):
     *  - theory: completed once it has any attended time
     *  - practical: completed once attended time >= planned practical_time
     * Returns ['theory' => ['completed', 'total'], 'practical' => [...]].
     * Public so Student Attendance Cards can show the same numbers.
     */
    public function subjectCompletion(int $studentId, ?int $intakeId, int $courseId): array
    {
        $assignments = AssignSubjects::where('course_id', $courseId)
            ->when($intakeId, fn($q) => $q->where('intake_id', $intakeId))
            ->get(['subject_id', 'practical_time'])
            ->keyBy('subject_id');

        $subjects = Subject::whereIn('id', $assignments->keys())
            ->whereIn('type', ['T', 'P'])
            ->get(['id', 'type']);

        $result = [
            'theory' => ['completed' => 0, 'total' => 0],
            'practical' => ['completed' => 0, 'total' => 0],
        ];

        if ($subjects->isEmpty()) {
            return $result;
        }

        $minutesBySubject = SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->whereNull('checkpoint_type')
            ->get(['subject_id', 'time_in', 'time_out', 'student_id', 'attendance_date', 'marked_out_by', 'note'])
            ->groupBy('subject_id')
            ->map(fn($sessions) => $sessions->sum(function ($s) {
                if (!$s->time_in || !$s->time_out) {
                    return 0;
                }
                // AUTO OUT rows count only up to the last real scan that day.
                $start = \Illuminate\Support\Carbon::parse($s->time_in->format('H:i:s'));
                $end = \Illuminate\Support\Carbon::parse($s->counted_time_out->format('H:i:s'));
                if ($end->lessThan($start)) {
                    $end->addDay();
                }
                return (int) $start->diffInMinutes($end);
            }));

        foreach ($subjects as $subject) {
            $actual = $minutesBySubject->get($subject->id, 0);

            if ($subject->type === 'T') {
                $result['theory']['total']++;
                if ($actual > 0) {
                    $result['theory']['completed']++;
                }
            } else {
                $result['practical']['total']++;
                $planned = $this->plannedMinutes($assignments->get($subject->id)->practical_time ?? null);
                if ($planned > 0 && $actual >= $planned) {
                    $result['practical']['completed']++;
                }
            }
        }

        return $result;
    }

    /** subjectCompletion() for every course touched by a scan, keyed by course_id. */
    private function subjectProgressForResults(Student $student, Collection $enrolments, array $results): array
    {
        $map = [];

        foreach (array_unique(array_filter(array_column($results, 'course_id'))) as $courseId) {
            $enrolment = $enrolments->firstWhere('course_id', (int) $courseId);
            $map[$courseId] = $this->subjectCompletion(
                (int) $student->id,
                $enrolment && $enrolment->intake_id ? (int) $enrolment->intake_id : null,
                (int) $courseId
            );
        }

        return $map;
    }

    /**
     * Practice time for one practical subject: planned practical_time (from
     * assign_subjects, same source as the Practical Card) vs everything the
     * student has done so far (closed, non-checkpoint sessions). Returns null
     * when no practical time is planned for the subject. Read-only.
     */
    private function practiceProgress(int $studentId, ?int $intakeId, int $courseId, int $subjectId): ?array
    {
        $assignment = AssignSubjects::where('course_id', $courseId)
            ->where('subject_id', $subjectId)
            ->when($intakeId, fn($q) => $q->where('intake_id', $intakeId))
            ->orderByDesc('id')
            ->first(['practical_time']);

        $required = $this->plannedMinutes($assignment->practical_time ?? null);
        if ($required <= 0) {
            return null;
        }

        $done = SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->where('subject_id', $subjectId)
            ->notCheckpoint()
            ->whereNotNull('time_in')
            ->whereNotNull('time_out')
            ->get(['time_in', 'time_out', 'student_id', 'attendance_date', 'marked_out_by', 'note'])
            ->sum(function ($s) {
                // AUTO OUT rows count only up to the last real scan that day.
                $start = \Illuminate\Support\Carbon::parse($s->time_in->format('H:i:s'));
                $end = \Illuminate\Support\Carbon::parse($s->counted_time_out->format('H:i:s'));
                if ($end->lessThan($start)) {
                    $end->addDay();
                }
                return (int) $start->diffInMinutes($end);
            });

        $remaining = max(0, $required - $done);

        return [
            'required' => $this->hhmm($required),
            'done' => $this->hhmm($done),
            'remaining' => $this->hhmm($remaining),
            'completed' => $remaining === 0,
        ];
    }

    private function plannedMinutes($value): int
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

    private function hhmm(int $minutes): string
    {
        $minutes = max(0, $minutes);
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** One summary row for a "before checking" / "after checking" attendance row. */
    private function checkpointLogRow(SubjectAttendanceSession $session): array
    {
        $label = $session->checkpoint_type === 'before_checking' ? 'Before Checking' : 'After Checking';
        $timeRange = $session->time_in->format('h:i A') . ($session->time_out ? ' – ' . $session->time_out->format('h:i A') : '');
        $isActive = $session->time_out && now()->lt($session->time_out);

        return [
            'session_id' => $session->id,
            'sort' => $session->time_in->timestamp,
            'time' => $timeRange,
            'student' => $session->student->student_name ?? '-',
            'reg_no' => $session->student->admission_number ?? '-',
            'course' => $session->course->name ?? '-',
            'subject' => $label,
            'action' => 'By ' . ($session->markedInBy->name ?? '-'),
            'status' => $isActive ? 'Active' : 'Expired',
            'cls' => 'action-already',
            'pill' => 'pill-already',
            'undoable' => false,
        ];
    }

    // =====================================================================
    // Undo — same-day, same-user, and (for course/practical) in strict LIFO
    // order relative to each other.
    // =====================================================================

    public function undoScan(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:subject_attendance_sessions,id',
        ]);

        $session = SubjectAttendanceSession::with('subject')->findOrFail($request->session_id);

        if ($session->attendance_date->toDateString() !== now()->toDateString()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only today\'s scans can be undone.',
            ], 422);
        }

        $kind = $this->sessionKind($session);

        if ($kind === 'checkpoint') {
            return response()->json([
                'status' => 'error',
                'message' => 'This is an automatic checkpoint attendance — undo the related course/practical scan instead.',
            ], 422);
        }

        if ($kind !== 'subject') {
            $siblings = SubjectAttendanceSession::with('subject')
                ->where('student_id', $session->student_id)
                ->whereDate('attendance_date', $session->attendance_date->toDateString())
                ->notCheckpoint()
                ->where(function ($q) {
                    $q->whereNull('subject_id')
                        ->orWhereHas('subject', fn($sq) => $sq->where('type', 'P'));
                })
                ->get();

            $targetTime = $this->lastActionAt($session)->getTimestamp();
            $latestTime = $siblings->max(fn($s) => $this->lastActionAt($s)->getTimestamp());

            if ($targetTime < $latestTime) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A more recent course/practical scan exists for this student today — undo that one first.',
                ], 422);
            }
        }

        $userId = Auth::id();
        $courseId = $session->course_id;
        $date = $session->attendance_date->toDateString();

        if ($session->time_out) {
            if ((int) $session->marked_out_by !== (int) $userId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only the staff member who marked this time-out can undo it.',
                ], 403);
            }

            // Undoing the time-out only reopens the session. The vehicle
            // was chosen at time-in, so it stays — ending the session again
            // doesn't need the vehicle to be picked again.
            $session->update([
                'time_out' => null,
                'note' => null,
                'marked_out_by' => null,
            ]);


            if ($kind === 'practical') {
                $this->recomputeAfterChecking($session->student_id, $courseId, $date, $session->id);
            }

            return response()->json(['status' => 'ok', 'message' => 'Time out undone.']);
        }

        if ((int) $session->marked_in_by !== (int) $userId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the staff member who marked this time-in can undo it.',
            ], 403);
        }

        $studentId = $session->student_id;
        $session->delete();

        // Undoing a course's opening means that day's course attendance
        // never happened anymore — its "before checking" row goes with it.
        if ($kind === 'course') {
            $this->deleteBeforeChecking($studentId, $courseId, $date);
        }

        return response()->json(['status' => 'ok', 'message' => 'Time in undone.']);
    }

    /**
     * AJAX: edit vehicle/note on a session after the fact (optional convenience).
     */
    public function confirmOut(Request $request)
    {
        $request->validate([
            'session_ids' => 'required|array',
            'session_ids.*' => 'exists:subject_attendance_sessions,id',
            'vehicle_id' => 'nullable|exists:training_vehicles,id',
            'note' => 'nullable|string|max:1000',
        ]);

        SubjectAttendanceSession::whereIn('id', $request->session_ids)
            ->update([
                'vehicle_id' => $request->vehicle_id,
                'note' => $request->note,
                'marked_out_by' => Auth::id(),
            ]);

        return response()->json(['status' => 'ok']);
    }

    // =====================================================================
    // Auto time-out for Daily Attendance left open
    // =====================================================================

    /**
     * Closes EVERY attendance session (Daily course attendance, Theory,
     * Practical — not Before/After Checking) that still has no time-out on
     * a PREVIOUS day. Time-out written = 11:59 PM on the session's own date
     * (AUTO_OUT_TIME), or its own time-in if that is somehow later.
     *
     * Rows are left with marked_out_by empty and note AUTO_OUT_NOTE_FULL, so
     * they are shown as "AUTO OUT" everywhere. Each run is logged and its time
     * remembered (lastAutoOutRun()). Returns the number of sessions closed.
     *
     * (Kept its old name — the console command and the pages call it.)
     */
    public static function autoCloseMissingDailyOut(): int
    {
        $now = now();
        $today = $now->toDateString();

        $openSessions = SubjectAttendanceSession::query()
            ->whereNull('checkpoint_type')
            ->whereNull('time_out')
            ->whereNotNull('time_in')
            ->whereDate('attendance_date', '<', $today)
            ->when(self::AUTO_OUT_THEORY_PRACTICAL_FROM, function ($q) {
                $q->where(function ($w) {
                    $w->whereNull('subject_id')
                        ->orWhereDate('attendance_date', '>=', self::AUTO_OUT_THEORY_PRACTICAL_FROM);
                });
            })
            ->get();

        $closed = 0;
        $byType = ['daily' => 0, 'theory_practical' => 0];

        foreach ($openSessions as $session) {
            try {
                $date = $session->attendance_date->toDateString();
                $timeOut = \Illuminate\Support\Carbon::parse($date . ' ' . self::AUTO_OUT_TIME);

                // Time-in later than 11:59 PM can't really happen — guard anyway.
                if ($session->time_in && $session->time_in->gt($timeOut)) {
                    $timeOut = $session->time_in->copy();
                }

                $session->time_out = $timeOut;
                $session->marked_out_by = null;
                $session->note = trim(($session->note ? $session->note . ' | ' : '') . self::AUTO_OUT_NOTE_FULL);
                $session->save();

                $closed++;
                $byType[$session->subject_id ? 'theory_practical' : 'daily']++;
            } catch (\Throwable $e) {
                // One bad row must not stop the rest from being closed.
                \Illuminate\Support\Facades\Log::warning("attendance:auto-out could not close session #{$session->id}: " . $e->getMessage());
            }
        }

        try {
            \Illuminate\Support\Facades\Cache::forever('attendance_auto_out_last_run', [
                'at' => $now->format('Y-m-d h:i A'),
                'closed' => $closed,
            ]);
        } catch (\Throwable $e) {
            // cache unavailable — not important
        }

        if ($closed > 0) {
            \Illuminate\Support\Facades\Log::info("attendance:auto-out closed {$closed} session(s): {$byType['daily']} daily, {$byType['theory_practical']} theory/practical");
        }

        return $closed;
    }

    /** When auto time-out last ran, for the note on the Scan Attendance page. */
    public static function lastAutoOutRun(): ?array
    {
        try {
            return \Illuminate\Support\Facades\Cache::get('attendance_auto_out_last_run');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Whether Before/After Checking applies to this course (see CHECKPOINT_COURSE_IDS). */
    private function usesCheckpoints($courseId): bool
    {
        return in_array((int) $courseId, self::CHECKPOINT_COURSE_IDS, true);
    }

    // =====================================================================
    // Shared helpers
    // =====================================================================

    private function findStudent(string $identifier): ?Student
    {
        return Student::with('branch')
            ->where('admission_number', trim($identifier))
            ->first();
    }

    private function studentPayload(Student $student): array
    {
        return [
            'id' => $student->id,
            'name' => $student->student_name,
            'admission_number' => $student->admission_number,
        ];
    }

    private function notFoundResponse(string $identifier)
    {
        return response()->json([
            'status' => 'not_found',
            'message' => "No student found for \"{$identifier}\".",
        ], 404);
    }

    private function noEnrolmentResponse(Student $student)
    {
        return response()->json([
            'status' => 'no_enrolment',
            'message' => 'This student has no active (status: start) intake/course enrolment on record.',
            'student' => $this->studentPayload($student),
        ], 422);
    }

    /** This student's active ("start") intake/course enrolments. */
    private function activeEnrolments(Student $student): Collection
    {
        return StudentCourse::with(['intake:id,name', 'course:id,name'])
            ->where('student_id', $student->id)
            ->whereIn('status', ['start', 'complete'])
            ->get();
    }

    /** Of the given enrolments, which have this subject assigned (via assign_subjects)? */
    private function enrolmentsAssignedSubject(Collection $enrolments, int $subjectId): Collection
    {
        // One match per COURSE: a student with the same course started twice
        // (old duplicate rows) would otherwise be marked twice in one scan,
        // which opens the session and closes it again at the same second.
        return $enrolments->filter(function ($enrolment) use ($subjectId) {
            return AssignSubjects::where('intake_id', $enrolment->intake_id)
                ->where('course_id', $enrolment->course_id)
                ->where('subject_id', $subjectId)
                ->exists();
        })->sortByDesc('id')->unique('course_id')->values();
    }

    private function currentUserCourseIds(): array
    {
        $user = Auth::user();

        if (!$user) {
            return [];
        }

        return $user->courses->pluck('id')->all();
    }


    private function subjectIdsForCourses(array $courseIds): array
    {
        return AssignSubjects::whereIn('course_id', $courseIds)
            ->pluck('subject_id')
            ->unique()
            ->values()
            ->all();
    }

    private function openCourseSession(Student $student, int $courseId): ?SubjectAttendanceSession
    {
        return SubjectAttendanceSession::where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->whereNull('subject_id')
            ->whereDate('attendance_date', now()->toDateString())
            ->notCheckpoint()
            ->open()
            ->first();
    }

    private function hasAnyPracticalToday(Student $student, int $courseId): bool
    {
        return SubjectAttendanceSession::where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', now()->toDateString())
            ->whereHas('subject', fn($q) => $q->where('type', 'P'))
            ->exists();
    }

    private function practicalGateError(Student $student, int $courseId): ?array
    {
        if ($this->hasAnyPracticalToday($student, $courseId)) {
            return null;
        }

        $checkpoint = $this->beforeCheckingCheckpoint($student->id, $courseId, now()->toDateString());

        if (!$checkpoint || !$checkpoint->time_out) {
            return null; // no before-checking row on record — fail open rather than block indefinitely
        }

        if (now()->lt($checkpoint->time_out)) {
            $secondsLeft = $checkpoint->time_out->getTimestamp() - now()->getTimestamp();

            return [
                'status' => 'before_checking_wait',
                'message' => "Please wait {$secondsLeft} more second(s) after course attendance started before practical attendance can begin.",
                'seconds_left' => $secondsLeft,
            ];
        }

        return null;
    }
    private function afterCheckingGateError(Student $student, int $courseId): ?array
    {
        $openPractical = SubjectAttendanceSession::where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', now()->toDateString())
            ->whereHas('subject', fn($q) => $q->where('type', 'P'))
            ->open()
            ->exists();

        if ($openPractical) {
            return [
                'status' => 'after_checking_open',
                'message' => 'A practical session for this student is still open — end it before ending course attendance.',
                'student' => $this->studentPayload($student),
            ];
        }

        $checkpoint = $this->afterCheckingCheckpoint($student->id, $courseId, now()->toDateString());

        if (!$checkpoint || !$checkpoint->time_out) {
            return null; // no practical session has closed for this course today — nothing to wait on
        }

        if (now()->lt($checkpoint->time_out)) {
            $secondsLeft = $checkpoint->time_out->getTimestamp() - now()->getTimestamp();

            return [
                'status' => 'after_checking_wait',
                'message' => "Please wait {$secondsLeft} more second(s) after the last practical session ended before ending course attendance.",
                'seconds_left' => $secondsLeft,
                'student' => $this->studentPayload($student),
            ];
        }

        return null;
    }

    private function sessionKind(SubjectAttendanceSession $session): string
    {
        if ($session->checkpoint_type) {
            return 'checkpoint';
        }

        if (is_null($session->subject_id)) {
            return 'course';
        }

        return optional($session->subject)->type === 'P' ? 'practical' : 'subject';
    }

    private function beforeCheckingCheckpoint(int $studentId, int $courseId, string $date): ?SubjectAttendanceSession
    {
        return SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', $date)
            ->beforeChecking()
            ->first();
    }

    /** Today's "after checking" row for this student+course, if any (max one). */
    private function afterCheckingCheckpoint(int $studentId, int $courseId, string $date): ?SubjectAttendanceSession
    {
        return SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', $date)
            ->afterChecking()
            ->first();
    }

    private function stampBeforeChecking(int $studentId, int $intakeId, int $courseId, \Illuminate\Support\Carbon $startedAt, int $markedBy): SubjectAttendanceSession
    {
        return SubjectAttendanceSession::updateOrCreate(
            [
                'student_id' => $studentId,
                'course_id' => $courseId,
                'attendance_date' => $startedAt->toDateString(),
                'checkpoint_type' => 'before_checking',
            ],
            [
                'intake_id' => $intakeId,
                'subject_id' => null,
                'time_in' => $startedAt,
                'time_out' => $startedAt->copy()->addMinutes(20),
                'marked_in_by' => $markedBy,
                'marked_out_by' => $markedBy,
            ]
        );
    }


    private function stampAfterChecking(int $studentId, int $intakeId, int $courseId, \Illuminate\Support\Carbon $endedAt, int $markedBy): SubjectAttendanceSession
    {
        return SubjectAttendanceSession::updateOrCreate(
            [
                'student_id' => $studentId,
                'course_id' => $courseId,
                'attendance_date' => $endedAt->toDateString(),
                'checkpoint_type' => 'after_checking',
            ],
            [
                'intake_id' => $intakeId,
                'subject_id' => null,
                'time_in' => $endedAt,
                'time_out' => $endedAt->copy()->addMinutes(10),
                'marked_in_by' => $markedBy,
                'marked_out_by' => $markedBy,
            ]
        );
    }

    private function deleteBeforeChecking(int $studentId, int $courseId, string $date): void
    {
        SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', $date)
            ->beforeChecking()
            ->delete();
    }

    private function recomputeAfterChecking(int $studentId, int $courseId, string $date, int $excludeSessionId): void
    {
        if (!$this->usesCheckpoints($courseId)) {
            return; // no After Checking rows for this course
        }

        $nextLatest = SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', $date)
            ->notCheckpoint()
            ->whereHas('subject', fn($q) => $q->where('type', 'P'))
            ->whereNotNull('time_out')
            ->where('id', '!=', $excludeSessionId)
            ->orderByDesc('time_out')
            ->first();

        if ($nextLatest) {
            $this->stampAfterChecking(
                $studentId,
                $nextLatest->intake_id,
                $courseId,
                $nextLatest->time_out,
                $nextLatest->marked_out_by ?? $nextLatest->marked_in_by
            );

            return;
        }

        SubjectAttendanceSession::where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->whereDate('attendance_date', $date)
            ->afterChecking()
            ->delete();
    }

    private function lastActionAt(SubjectAttendanceSession $session): \Illuminate\Support\Carbon
    {
        return $session->time_out ?? $session->time_in;
    }

    private function markSession(
        Student $student,
        int $intakeId,
        int $courseId,
        ?int $subjectId,
        ?int $vehicleId,
        ?string $note,
        bool $allowRepeat = false
    ): array {
        $today = now()->toDateString();

        $open = SubjectAttendanceSession::where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->where('subject_id', $subjectId)
            ->whereDate('attendance_date', $today)
            ->notCheckpoint()
            ->open()
            ->first();

        if ($open) {
            $update = [
                'time_out' => now(),
                'note' => $note,
                'marked_out_by' => Auth::id(),
            ];

            // Keep the vehicle the session was started with; only fill it in
            // when the session somehow has none.
            if (is_null($open->vehicle_id) && $vehicleId) {
                $update['vehicle_id'] = $vehicleId;
            }

            $open->update($update);

            return [
                'session_id' => $open->id,
                'action' => 'out',
                'time' => $open->time_out->format('h:i A'),
                'vehicle' => $this->vehicleLabel($open->vehicle),
            ];
        }

        if (!$allowRepeat) {
            $alreadyDone = SubjectAttendanceSession::where('student_id', $student->id)
                ->where('course_id', $courseId)
                ->where('subject_id', $subjectId)
                ->whereDate('attendance_date', $today)
                ->notCheckpoint()
                ->whereNotNull('time_out')
                ->exists();

            if ($alreadyDone) {
                return ['action' => 'already_completed'];
            }
        }

        $session = SubjectAttendanceSession::create([
            'student_id' => $student->id,
            'intake_id' => $intakeId,
            'course_id' => $courseId,
            'subject_id' => $subjectId,
            'attendance_date' => $today,
            'time_in' => now(),
            'marked_in_by' => Auth::id(),
            'vehicle_id' => $vehicleId,
        ]);

        return [
            'session_id' => $session->id,
            'action' => 'in',
            'time' => $session->time_in->format('h:i A'),
            'vehicle' => $this->vehicleLabel($session->vehicle),
        ];
    }

    /** "Name (number)" for the Today's Scans Vehicle column, null if none. */
    private function vehicleLabel(?TrainingVehicle $vehicle): ?string
    {
        if (!$vehicle) {
            return null;
        }

        $name = trim((string) $vehicle->name);

        return $vehicle->vehicle_number ? "{$name} ({$vehicle->vehicle_number})" : $name;
    }

    private function courseBalanceAlert(Student $student, int $courseId): ?array
    {
        $totals = DB::table('fee_invoices')
            ->join('paid_courses', 'paid_courses.invoice_id', '=', 'fee_invoices.id')
            ->where('fee_invoices.payment_status', '!=', 'returned')
            ->where('fee_invoices.student_id', $student->id)
            ->where('fee_invoices.invoice_type', 'course')
            ->where('paid_courses.course_id', $courseId)
            ->selectRaw('SUM(fee_invoices.total_amount) as total_price, SUM(fee_invoices.paid_amount) as total_paid')
            ->first();

        if (!$totals || is_null($totals->total_price)) {
            return null; // no payment record for this course
        }

        $balance = round((float) $totals->total_price - (float) $totals->total_paid, 2);

        if ($balance <= 0) {
            return null;
        }

        return [
            'course_price' => (float) $totals->total_price,
            'paid_amount' => (float) $totals->total_paid,
            'balance' => $balance,
        ];
    }

    private function courseBalanceAlerts(Student $student, array $results): array
    {
        $alerts = [];

        foreach (array_unique(array_filter(array_column($results, 'course_id'))) as $courseId) {
            $alert = $this->courseBalanceAlert($student, (int) $courseId);

            if ($alert) {
                $alerts[$courseId] = $alert;
            }
        }

        return $alerts;
    }

    private function hasCoursePayment(Student $student, int $courseId): bool
    {
        return $this->courseNetPaidAmount($student, $courseId) > 0;
    }

    /**
     * "if return payment not any course payment for Daily Attendance course
     * dont attend" — paid_courses.paid_amount only ever grows (it's set
     * when an invoice payment is made) and is never adjusted when that
     * payment is later returned — a return is logged separately, in
     * return_fees, against the invoice. So checking paid_courses.paid_amount
     * alone would still show a course as "paid" even after its entire
     * payment has since been returned, incorrectly letting Daily Attendance
     * start. This nets out anything returned against the same invoice(s)
     * before deciding whether there's really a payment on record.
     */
    private function courseNetPaidAmount(Student $student, int $courseId): float
    {
        $invoiceIds = DB::table('paid_courses')
            ->join('fee_invoices', 'fee_invoices.id', '=', 'paid_courses.invoice_id')
            ->where('fee_invoices.student_id', $student->id)
            ->where('paid_courses.course_id', $courseId)
            ->pluck('fee_invoices.id')
            ->unique();

        if ($invoiceIds->isEmpty()) {
            return 0.0;
        }

        $totalPaid = (float) DB::table('paid_courses')
            ->whereIn('invoice_id', $invoiceIds)
            ->where('course_id', $courseId)
            ->sum('paid_amount');

        $totalReturned = (float) DB::table('return_fees')
            ->whereIn('invoice_id', $invoiceIds)
            ->sum('return_amount');

        return round($totalPaid - $totalReturned, 2);
    }

    /** Was there ever a payment recorded at all (regardless of any later return)? Used only
     *  to pick the right error message in scanCourse() — "no payment yet" vs "payment returned". */
    private function courseEverPaid(Student $student, int $courseId): bool
    {
        return DB::table('paid_courses')
            ->join('fee_invoices', 'fee_invoices.id', '=', 'paid_courses.invoice_id')
            ->where('fee_invoices.student_id', $student->id)
            ->where('paid_courses.course_id', $courseId)
            ->sum('paid_courses.paid_amount') > 0;
    }

    /**
     * "dont get after genarete attenadens that course related" — once a
     * Certificate has been generated for this student's enrolment in this
     * course, no more attendance should be recorded against it, by any
     * method (Daily/Course, Theory/Subject, or Practical). Same
     * certificate-chain check as
     * StudentController::courseHasCertificateForStudent() and
     * InvoiceController::invoiceHasCertificateLock() — Certificate belongs
     * to StudentAssessment, which belongs to StudentCourse via
     * student_course_id. Deliberately duplicated here rather than shared,
     * matching this codebase's existing convention (no shared
     * trait/service for this check).
     */
    /** True only when certificates should block attendance (see BLOCK_ATTENDANCE_AFTER_CERTIFICATE). */
    private function attendanceLockedByCertificate(int $studentId, int $courseId): bool
    {
        return self::BLOCK_ATTENDANCE_AFTER_CERTIFICATE
            && $this->courseHasCertificateForStudent($studentId, $courseId);
    }

    private function courseHasCertificateForStudent(int $studentId, int $courseId): bool
    {
        return Certificate::whereHas('studentAssessment', function ($q) use ($studentId, $courseId) {
            $q->where('student_id', $studentId)
                ->whereHas('studentCourse', function ($q2) use ($courseId) {
                    $q2->where('course_id', $courseId);
                });
        })->exists();
    }

    private function practicalConcurrencyError(Student $student, int $courseId, int $subjectId): ?array
    {
        $openOther = SubjectAttendanceSession::with('subject')
            ->where('student_id', $student->id)
            ->where('course_id', $courseId)
            ->where('subject_id', '!=', $subjectId)
            ->whereDate('attendance_date', now()->toDateString())
            ->notCheckpoint()
            ->whereHas('subject', fn($q) => $q->where('type', 'P'))
            ->open()
            ->first();

        if (!$openOther) {
            return null;
        }

        return [
            'status' => 'practical_already_open',
            'message' => 'Only one practical subject can be open at a time for this course — close "' . ($openOther->subject->name ?? 'the current subject') . '" before starting another.',
        ];
    }

     private function resolveVehicleBranchIds(array $fallbackBranchIds): array
    {
        $user = Auth::user();

        if (!$user) {
            return $fallbackBranchIds;
        }

        $userBranchIds = DB::table('user_branches')
            ->where('user_id', $user->id)
            ->pluck('branch_id');

        if ($userBranchIds->count() === 1) {
            return [$userBranchIds->first()];
        }

        return $fallbackBranchIds;
    }
}