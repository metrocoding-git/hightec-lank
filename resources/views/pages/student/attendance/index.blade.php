@extends('layouts.app')
@section('title')
    Scan Attendance
@endsection

@section('mainContent')
    {{-- Styled inline (not via @push('css')) — this layout doesn't appear to
         output @stack('css') anywhere, so pushed styles were being silently
         dropped. A <style>
        /* Practical subject picker — practice time done / still needed */
        .subj-progress {
            display: inline-block;
            margin-left: 6px;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.4;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .subj-progress-done {
            background: #1e9e5a;
            color: #fff;
        }

        .subj-progress-left {
            background: #fff4e0;
            color: #8a4b00;
            border: 1px solid #f3c98a;
        }

        .subj-progress-none {
            background: #eef0f6;
            color: #4a5068;
        }

        /* Today's Scans — Theory / Practical subjects done/total. The theme
           makes .badge text white, so badge-light showed an empty white box;
           these set both colours explicitly. */
        .subj-count {
            display: inline-block;
            min-width: 38px;
            padding: 3px 8px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.3;
            text-align: center;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .subj-count.subj-count-open {
            background: #eef0f6 !important;
            color: #2f3446 !important;
            border: 1px solid #d5d9e6;
        }

        .subj-count.subj-count-done {
            background: #1e9e5a !important;
            color: #ffffff !important;
            border: 1px solid #1e9e5a;
        }
 tag works fine anywhere in the HTML, including
         here in the body, so this guarantees it actually renders. --}}
    <style>
        /* ---- Method selector: icon cards ---- */
        .method-cards {
            display: flex;
            gap: 16px;
            flex-wrap: wrap;
        }

        .method-card {
            flex: 1 1 220px;
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 16px 18px;
            border: 2px solid #e9ecf2;
            border-radius: 12px;
            cursor: pointer;
            background: #fff;
            transition: border-color .15s ease, background-color .15s ease, transform .1s ease;
        }

        .method-card:hover {
            border-color: #c9d0e0;
            transform: translateY(-1px);
        }

        .method-card.active {
            border-color: var(--tp-theme-primary, #5150e9);
            background: #f5f5ff;
        }

        .method-card .method-icon {
            flex: 0 0 auto;
            width: 46px;
            height: 46px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #eef0fb;
            color: var(--tp-theme-primary, #5150e9);
            font-size: 20px;
        }

        .method-card.active .method-icon {
            background: var(--tp-theme-primary, #5150e9);
            color: #fff;
        }

        .method-card .method-title {
            font-weight: 600;
            margin-bottom: 2px;
        }

        .method-card .method-desc {
            font-size: 12px;
            color: #8a8fa3;
            line-height: 1.3;
        }


        /* ---- Scan box ---- */
        .scan-input-wrap {
            position: relative;
        }

        .scan-input-wrap .ti-search {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: #aeb2c3;
            font-size: 18px;
            pointer-events: none;
        }

        .scanner-input {
            font-size: 1.15rem;
            letter-spacing: .3px;
            padding-left: 44px !important;
            height: 52px;
        }

        .scanner-input:focus {
            border-color: var(--tp-theme-primary, #5150e9);
            box-shadow: 0 0 0 3px rgba(81, 80, 233, .12);
        }

        #qr-reader {
            width: 100%;
            max-width: 420px;
            margin: 14px auto 0;
            border-radius: 10px;
            overflow: hidden;
        }

        #camera_toggle_btn {
            margin-top: 10px;
        }

        /* ---- Subject search + checklist ---- */
        .subject-search {
            margin-bottom: 8px;
        }

        .subject-check-list {
            max-height: 240px;
            overflow-y: auto;
            border: 1px solid #e9ecf2;
            border-radius: 10px;
            padding: 6px;
            background: #fafbfd;
        }

        .subject-check-list .form-check {
            position: relative;
            padding: 10px 14px;
            border-radius: 8px;
            margin: 2px 0;
            cursor: pointer;
        }

        .subject-check-list .form-check:hover {
            background: #fff;
        }

        /* Checkbox/radio box itself is hidden — the whole row highlight is
           the selection indicator (still fully functional: label clicks and
           our row click-handler both toggle the underlying input). */
        .subject-check-list .form-check-input {
            position: absolute;
            opacity: 0;
            width: 1px;
            height: 1px;
            margin: 0;
        }

        .subject-check-list .form-check-label {
            cursor: pointer;
            display: block;
            margin-bottom: 0;
        }

        .subject-check-list .form-check.row-checked {
            background: #eef0fb;
            box-shadow: inset 3px 0 0 var(--tp-theme-primary, #5150e9);
        }

        .subject-type-badge {
            font-size: 10px;
            margin-left: 6px;
            vertical-align: 1px;
        }

        /* ---- Fee balance alert: deliberately a stronger/different color
           (red) than the generic feedback alerts, so an outstanding balance
           stands out at a glance. ---- */
        .balance-alert-box {
            border-left: 4px solid #dc3545;
        }

        /* ---- Scan log ---- */
        #scan_log tbody tr {
            transition: background-color .3s ease;
        }

        #scan_log tbody tr.action-in td {
            background-color: #eafaf0;
        }

        #scan_log tbody tr.action-out td {
            background-color: #fff6e8;
        }

        #scan_log tbody tr.action-error td {
            background-color: #fdecec;
        }

        #scan_log tbody tr.action-already td {
            background-color: #f2f3f6;
        }

        #scan_log tbody tr.action-undone td {
            background-color: #f2f3f6;
            text-decoration: line-through;
            opacity: .55;
        }

        #scan_log tbody tr.row-flash td {
            background-color: #fff3b0 !important;
        }

        .status-pill {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
        }

        .status-pill.pill-in {
            background: #d3f5df;
            color: #1a7f45;
        }

        .status-pill.pill-out {
            background: #ffe6bf;
            color: #a25a00;
        }

        .status-pill.pill-already {
            background: #e4e6ec;
            color: #5a5f70;
        }

        .status-pill.pill-error {
            background: #fbd6d6;
            color: #a3272c;
        }

        /* ---- Repeat-scan badge (Today's Scans): front-end only marker for
           when the same subject/practical has already been marked earlier
           today for the same student + course, so staff can spot "this is
           a repeat" at a glance. ---- */
        .repeat-badge {
            font-size: 10px;
            margin-left: 6px;
            vertical-align: 1px;
        }

        #scan_log tbody tr.row-repeat td:first-child {
            box-shadow: inset 3px 0 0 #e0a800;
        }

        .subject-check-list .form-check.subject-already-done {
            /* background: #fff8e6; */
            box-shadow: inset 3px 0 0 #e0a800;
        }

        .subject-check-list .form-check.subject-done-before {
            outline: 1px dashed #8a8fa3;
            outline-offset: -1px;
        }

        /* BUG FIX (Section 29): showPracticalSubjectPicker() JS already adds a
           "subject-open" class + an "In Progress" badge to a practical subject
           that's currently open (picking it CLOSES the session rather than
           starting a new one) — but no CSS rule for that class existed, so an
           in-progress subject rendered as a plain, unmarked row apart from its
           badge text. Given "already done today" gets an amber inset stripe and
           "done on an earlier day" gets a dashed outline, an open/in-progress
           session — arguably the state most worth noticing, since clicking it
           has different consequences than any other row — had no matching visual
           cue at all. Added a blue inset stripe, consistent with the same
           left-edge-accent language used for the other two states. */
        .subject-check-list .form-check.subject-open {
            box-shadow: inset 3px 0 0 var(--tp-theme-primary, #5150e9);
        }

        #scan_log_empty {
            text-align: center;
            color: #9aa0b4;
            padding: 24px 0;
        }

        .btn-undo {
            border-radius: 20px;
        }

        /* ---- Buttons: loading state ---- */
        .btn-loading {
            position: relative;
            pointer-events: none;
            opacity: .75;
        }

        .btn-loading::after {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 14px;
            height: 14px;
            margin: -7px 0 0 -7px;
            border: 2px solid rgba(255, 255, 255, .5);
            border-top-color: #fff;
            border-radius: 50%;
            animation: btn-spin .6s linear infinite;
        }

        @keyframes btn-spin {
            to {
                transform: rotate(360deg);
            }
        }

        .intake-chip {
            display: inline-block;
            margin-top: 8px;
            padding: 4px 12px;
            border-radius: 20px;
            background: #eef0fb;
            color: var(--tp-theme-primary, #5150e9);
            font-size: 12px;
            font-weight: 600;
        }

        /* ---- Modern refresh: card shadow, breadcrumb, table header (Section 29) ----
             BUG FIX: this page already used the sms-breadcrumb/white-box markup
             (same as almost every other page in the app), but never defined the
             CSS for either -- the same missing-CSS pattern already found and
             fixed repeatedly across the Student Info and Fees batches. Adding it
             here into the SAME inline style tag (not a new push-css block) to
             match this file's own stated reasoning above about the layout's
             css stack not rendering on this page. ---- */
        .white-box {
            border-radius: 12px;
            box-shadow: 0 2px 14px rgba(20, 20, 43, 0.06);
            border: 1px solid var(--border_color);
        }

        .white-box .main-title h3 {
            font-weight: 700;
            position: relative;
            padding-bottom: 10px;
        }

        .white-box .main-title h3::after {
            content: '';
            position: absolute;
            left: 0;
            bottom: 0;
            width: 42px;
            height: 3px;
            border-radius: 3px;
            background: linear-gradient(90deg, var(--gradient_1), var(--gradient_2));
        }

        .primary_input_field, select.primary_select {
            border-radius: 8px !important;
            transition: border-color .15s ease, box-shadow .15s ease;
        }

        .text-muted {
            color: #9aa1ac !important;
        }

        #scan_log thead tr th {
            background: linear-gradient(90deg, var(--gradient_1) 0%, var(--gradient_2) 100%);
            color: #fff;
            font-weight: 600;
            white-space: nowrap;
            border: none;
        }

        #scan_log tbody td {
            vertical-align: middle;
        }

        .sms-breadcrumb {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 2px 14px rgba(20, 20, 43, 0.06);
            border: 1px solid var(--border_color);
            padding: 18px 24px;
            position: relative;
            overflow: hidden;
        }

        .sms-breadcrumb::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            bottom: 0;
            width: 4px;
            background: linear-gradient(180deg, var(--gradient_1), var(--gradient_2));
        }

        .sms-breadcrumb .row {
            align-items: center;
        }

        .sms-breadcrumb h1 {
            font-size: 20px;
            font-weight: 700;
            margin: 0;
        }

        .sms-breadcrumb .bc-pages {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
        }

        .sms-breadcrumb .bc-pages a {
            font-size: 13px;
            font-weight: 500;
            color: #8a90a2;
            text-decoration: none;
            transition: color .15s ease;
        }

        .sms-breadcrumb .bc-pages a:hover {
            color: var(--gradient_1);
        }

        .sms-breadcrumb .bc-pages a:not(:last-child)::after {
            content: '\203A';
            margin: 0 8px;
            color: #c7cbd6;
            font-weight: 400;
        }

        .sms-breadcrumb .bc-pages a:last-child {
            color: var(--gradient_1);
            font-weight: 700;
            pointer-events: none;
        }
    </style>

    @php
        // Permission keys from config_permissions.php ("Scan Attendance" window).
        // The window key itself ('scan-attendance') already gates whether this page
        // is reachable at all, via route middleware (Sections 18-19) — these gate
        // each of the three scan METHODS individually within the page, since a role
        // could plausibly be allowed to scan by Course but not by Subject, etc.
        $canScanCourse = Auth::user()->hasPermission('scan-attendance.course.scan');
        $canScanSubject = Auth::user()->hasPermission('scan-attendance.subject.scan');
        $canScanPractical = Auth::user()->hasPermission('scan-attendance.practical.scan');
        $canUndoScan = Auth::user()->hasPermission('scan-attendance.undo');
        $canScanAny = $canScanCourse || $canScanSubject || $canScanPractical;
    @endphp

    <section class="sms-breadcrumb mb-20 up_breadcrumb">
        <div class="container-fluid">
            <div class="row justify-content-between">
                <h1>Scan Attendance</h1>
                <div class="bc-pages">
                    <a href="{{ route('dashboard') }}">@lang('common.dashboard')</a>
                    <a href="#">Scan Attendance</a>
                </div>
            </div>
        </div>
    </section>

    <section class="admin-visitor-area up_st_admin_visitor">
        <div class="container-fluid p-0">

            @if ($canScanAny)
                {{-- Method selector --}}
                <div class="row">
                    <div class="col-lg-12">
                        <div class="white-box">
                            <div class="main-title mb-15">
                                <h3 class="mb-0">Attendance Method</h3>
                            </div>

                            <div class="method-cards mb-10">
                                @if ($canScanCourse)
                                    <div class="method-card active" data-section="course">
                                        <div class="method-icon"><span class="ti-book"></span></div>
                                        <div>
                                            <div class="method-title">Daily Attendance</div>
                                            <div class="method-desc">Pick a course, then scan any student.
                                            </div>
                                        </div>
                                    </div>
                                @endif
                                @if ($canScanSubject)
                                    <div class="method-card" data-section="subject">
                                        <div class="method-icon"><span class="ti-agenda"></span></div>
                                        <div>
                                            <div class="method-title">Theory Attendance</div>
                                            <div class="method-desc">Pick one or more theory subjects, then scan any student.</div>
                                        </div>
                                    </div>
                                @endif
                                @if ($canScanPractical)
                                    <div class="method-card" data-section="practical">
                                        <div class="method-icon"><span class="ti-user"></span></div>
                                        <div>
                                            <div class="method-title">Practical Attendance</div>
                                            <div class="method-desc">Scan the student first, then pick one practical subject.</div>
                                        </div>
                                    </div>
                                @endif
                            </div>

                            {{-- Section 1: course only --}}
                            @if ($canScanCourse)
                                <div id="section_course" class="section-panel row">
                                    <div class="col-lg-12">
                                        <div class="primary_input">

                                            <select class="primary_select form-control" id="course_id">
                                                <option value="">Select Course</option>
                                                @foreach ($courses as $course)
                                                    <option value="{{ $course->id }}">{{ $course->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>

                                </div>
                            @endif

                            {{-- Section 2: any number of theory subjects, no course/intake picked up front --}}
                            @if ($canScanSubject)
                                <div id="section_subject" class="section-panel row" style="display:none;">
                                    <div class="col-lg-12">
                                        <input type="text" id="subject_search"
                                            class="primary_input_field form-control subject-search"
                                            placeholder="Select Subjects (Select one or more)">
                                        <div class="subject-check-list" id="subject_all_list">
                                            @foreach ($subjects as $subject)
                                                <div class="form-check" data-subject-name="{{ strtolower($subject->name) }}">
                                                    <input class="form-check-input subject-all-check" type="checkbox"
                                                        value="{{ $subject->id }}" id="allsubj_{{ $subject->id }}">
                                                    <label class="form-check-label" for="allsubj_{{ $subject->id }}">
                                                        {{ $subject->name }}
                                                        @if ($subject->type)
                                                            <span
                                                                class="badge badge-secondary subject-type-badge">{{ $subject->type }}</span>
                                                        @endif
                                                    </label>
                                                </div>
                                            @endforeach
                                        </div>
                                      
                                    </div>
                                </div>
                            @endif

                            {{-- Section 3: scan the student first --}}
                            @if ($canScanPractical)
                                <div id="section_practical" class="section-panel " style="display:none;">
                                    {{-- <div class="alert alert-info mb-0 d-flex align-items-center">
                                        <span class="ti-info-alt pr-2"></span>
                                        Scan or enter the student's register number below. Only their active practical
                                        subjects will be offered — but only once that student's course attendance has been started
                                        today (and hasn't ended yet). Pick exactly one subject, then optionally a vehicle and note.
                                        Practical attendance can be repeated more than once a day.
                                    </div> --}}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Scan box (shared by all permitted methods) --}}
                <div class="row mt-20">
                    <div class="col-lg-12">
                        <div class="white-box">
                            <div class="main-title mb-15">
                                <h3>Student Reg Number</h3>
                            </div>
                            <div class="row align-items-center">
                                <div class="col-lg-9 mb-15">
                                    <div class="scan-input-wrap">
                                        <span class="ti-search"></span>
                                        <input type="text" id="scan_input"
                                            class="primary_input_field form-control scanner-input"
                                            placeholder="Scan barcode, or type register no. and press Enter" autocomplete="off"
                                            autofocus>
                                    </div>
                                </div>
                                <div class="col-lg-3 mb-15">
                                    <button type="button" id="scan_submit_btn"
                                        class="primary-btn fix-gr-bg w-100">Submit</button>
                                </div>
                            </div>

                            <button type="button" id="camera_toggle_btn" class="btn btn-outline-secondary btn-sm col-12">
                                <span class="ti-camera pr-1"></span> Scan with Camera
                            </button>
                            <div id="qr_camera_status" class="text-muted mb-10" style="font-size:12px;"></div>
                            <div id="qr-reader" style="display:none;"></div>
                            <div id="scan_feedback"></div>
                            <div id="balance_alert_box"></div>
                        </div>
                    </div>
                </div>

                {{-- Section 3 step 2: pick the one practical subject, optional vehicle + note --}}
                @if ($canScanPractical)
                    <div class="row mt-20" id="practical_confirm_box" style="display:none;">
                        <div class="col-lg-12">
                            <div class="white-box">
                                <div class="main-title mb-15">
                                    <h3>Pick Subject for <span id="practical_student_name"></span></h3>
                                </div>
                                <div class="row">
                                    <div class="col-lg-4 mb-15">
                                        <div id="practical_subject_list" class="subject-check-list"></div>
                                    </div>
                                    <div class="col-lg-4 mb-15">
                                        <div class="primary_input">
                                            <label class="primary_input_label" for="practical_vehicle_id">Vehicle
                                                <span class="text-danger">*</span></label>
                                            <select class="primary_select form-control" id="practical_vehicle_id" required>
                                                <option value="">Select vehicle</option>
                                            </select>
                                            <small class="text-muted" id="practical_vehicle_hint">Required. Only vehicles
                                                available at this student's branch are listed.</small>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 mb-15">
                                        <div class="primary_input">
                                            <label class="primary_input_label" for="practical_note">Note (optional)</label>
                                            <input type="text" id="practical_note" class="primary_input_field form-control"
                                                autocomplete="off">
                                        </div>
                                    </div>
                                    <div class="col-lg-12">
                                        <button type="button" id="practical_submit_btn" class="primary-btn fix-gr-bg">Mark
                                            Attendance</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
            @else
                {{-- PERMISSION GATE (Section 29): role has scan-attendance (View) but none
                     of the three scan-method keys — can watch Today's Scans below but has
                     nothing to submit a scan with. --}}
                <div class="row">
                    <div class="col-lg-12">
                        <div class="white-box">
                            <div class="text-center text-muted py-4">
                                You do not have permission to submit attendance scans by any method.
                                You can still view today's scan log below. Contact an administrator if
                                you believe this is incorrect.
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Live scan log — always visible; read-only for a role with no scan-method
                 permissions at all. --}}
            <div class="row mt-20">
                <div class="col-lg-12">
                    <div class="white-box">
                        <div class="main-title mb-15">
                            <h3>Today's Scans</h3>
                            {{-- Proof the automatic Daily Attendance time-out is running --}}
                            <small class="text-muted d-block">
                                Auto time-out runs every night at 12:00 midnight: any course, theory or practical attendance from that day still missing an out is set to 11:59 PM and marked AUTO OUT (time is counted only up to the student's last real scan that day).
                                @if (!empty($lastAutoOut))
                                    Last run: {{ $lastAutoOut['at'] }} — closed {{ $lastAutoOut['closed'] }}.
                                @endif
                            </small>
                        </div>
                        <div class="table-responsive mt-10">
                            <table class="table school-table-style" id="scan_log">
                                <thead>
                                    <tr>
                                        <th>Time</th>
                                        <th>Reg No.</th>
                                        <th>Student</th>
                                        <th>Course</th>
                                        <th>Subject</th>
                                        <th>Vehicle</th>
                                        <th title="Practice time still not completed for this practical subject (read only)">Practice Remaining</th>
                                        <th title="Theory subjects completed / assigned for this course (same as Certificate Management)">Theory Subjects</th>
                                        <th title="Practical subjects completed / assigned for this course (same as Certificate Management)">Practical Subjects</th>
                                        <th>Action</th>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div id="scan_log_empty">No scans yet today.</div>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

@push('scripts')
    {{-- Camera QR reading. Swap for any other QR lib you already use in the project. --}}
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>

    <script>
        $(function() {
            const courseScanUrl = "{{ route('scan-attendance.course.scan') }}";
            const subjectScanUrl = "{{ route('scan-attendance.subject.scan') }}";
            const practicalResolveUrl = "{{ route('scan-attendance.practical.resolve') }}";
            const practicalScanUrl = "{{ route('scan-attendance.practical.scan') }}";
            const undoUrl = "{{ route('scan-attendance.undo') }}";
            const todayLogUrl = "{{ route('scan-attendance.today-log') }}";
            const csrfToken = "{{ csrf_token() }}";
            const STORAGE_KEY = 'scan_attendance_active_section';

            // PERMISSION GATE (Section 29): mirrors the blade-side conditionals above. The
            // Undo button in the scan log is a per-row control with no blade markup
            // of its own to gate (it's built entirely in addLogRow() below), so it's
            // gated here instead. The undo ROUTE itself is already permission-gated
            // server-side (Section 19) — this only controls whether the button is
            // offered; a role without the permission would 403 on the request anyway.
            const canUndoScan = {{ $canUndoScan ? 'true' : 'false' }};

            let activeSection = null; // 'course' | 'subject' | 'practical' | null (no permitted method)
            let practicalIdentifier = null; // identifier awaiting subject pick (section 3)

            // Subject id -> name, used to label the scan log. Pre-seeded from the
            // section 2 checklist rendered server-side; section 3 adds to it as
            // practical subjects are resolved per student.
            const subjectNameById = {};
            @foreach ($subjects as $subject)
                subjectNameById[{{ $subject->id }}] = @json($subject->name);
            @endforeach

            // Course id -> name, used to label the scan log's Course column.
            const courseNameById = {};
            @foreach ($courses as $course)
                courseNameById[{{ $course->id }}] = @json($course->name);
            @endforeach

            function subjectLabel(subjectId) {
                if (!subjectId) return 'Course-wise';
                return subjectNameById[subjectId] || ('#' + subjectId);
            }

            function courseLabel(courseId) {
                if (!courseId) return '-';
                return courseNameById[courseId] || ('#' + courseId);
            }

            // ---- Section 2 checklist: full-row highlight when checked, whole
            // row clickable, native checkbox box hidden (see CSS). ----
            $('#subject_all_list').on('change', '.subject-all-check', function() {
                $(this).closest('.form-check').toggleClass('row-checked', $(this).is(':checked'));
            });
            $('#subject_all_list').on('click', '.form-check', function(e) {
                if ($(e.target).is('input, label')) return;
                $(this).find('.subject-all-check').prop('checked', function(i, checked) {
                    return !checked;
                }).trigger('change');
            });

            // ---- Section 3 practical subject picker: same full-row highlight
            // treatment as the Section 2 checklist, applied to the radio list. ----
            let practicalVehicles = [];
            let practicalSubjects = [];

            function refreshVehicleSelect() {
                if (typeof $.fn.niceSelect === 'function') {
                    if ($('#practical_vehicle_id').next('.nice-select').length) {
                        $('#practical_vehicle_id').niceSelect('destroy');
                    }
                    $('#practical_vehicle_id').niceSelect();
                }
            }

            function syncVehicleWithSubject() {
                const subjectId = $('input[name="practical_subject"]:checked').val();
                const subject = practicalSubjects.find(s => String(s.id) === String(subjectId));
                if (subject && subject.is_open && subject.open_vehicle_id &&
                    $('#practical_vehicle_id option[value="' + subject.open_vehicle_id + '"]').length) {
                    $('#practical_vehicle_id').val(String(subject.open_vehicle_id));
                }
                refreshVehicleSelect();
            }

            $('#practical_subject_list').on('change', 'input[type="radio"]', function() {
                $('#practical_subject_list .form-check').removeClass('row-checked');
                $(this).closest('.form-check').addClass('row-checked');
                syncVehicleWithSubject();
            });
            $('#practical_subject_list').on('click', '.form-check', function(e) {
                if ($(e.target).is('input, label')) return;
                $(this).find('input[type="radio"]').prop('checked', true).trigger('change');
            });

            // ---- Method selector: click + remember last-used section ----
            function activateSection(section) {
                activeSection = section;
                $('.method-card').removeClass('active');
                $('.method-card[data-section="' + section + '"]').addClass('active');

                $('.section-panel').hide();
                $('#section_' + section).show();
                $('#practical_confirm_box').hide();
                practicalIdentifier = null;

                $('#scan_input').attr(
                    'placeholder',
                    section === 'practical' ?
                    "Scan barcode / QR, or type register no. — subject is picked after" :
                    "Scan barcode / QR, or type register no. and press Enter"
                ).focus();

                try {
                    localStorage.setItem(STORAGE_KEY, section);
                } catch (e) {}
            }

            $('.method-card').on('click', function() {
                activateSection($(this).data('section'));
            });

            // PERMISSION GATE (Section 29): only method-cards the role actually has
            // permission for are rendered at all (see the blade conditionals above), so
            // restore-from-storage has to check against what's actually in the DOM
            // rather than assuming 'course' (or the saved value) is always valid —
            // otherwise a role without Course permission whose browser still had
            // "course" cached from before would land on a hidden/nonexistent panel.
            const availableSections = $('.method-card').map(function() {
                return $(this).data('section');
            }).get();

            if (availableSections.length) {
                let savedSection = null;
                try {
                    savedSection = localStorage.getItem(STORAGE_KEY);
                } catch (e) {}
                activateSection(availableSections.includes(savedSection) ? savedSection :
                    availableSections[0]);
            }

            // ---- Section 2: live subject search filter ----
            $('#subject_search').on('input', function() {
                const term = $(this).val().trim().toLowerCase();
                $('#subject_all_list .form-check').each(function() {
                    const matches = !term || $(this).data('subject-name').indexOf(term) !== -1;
                    $(this).toggle(matches);
                });
            });

            // ---- Scan submit (shared) ----
            $('#scan_submit_btn').on('click', submitScan);
            $('#scan_input').on('keypress', function(e) {
                if (e.which === 13) { // Enter — barcode scanners send this after the code
                    e.preventDefault();
                    submitScan();
                }
            });

            function setButtonLoading($btn, loading) {
                $btn.toggleClass('btn-loading', loading).prop('disabled', loading);
            }

            function submitScan() {
                if (!activeSection) return; // no permitted scan method
                const identifier = $('#scan_input').val().trim();
                if (!identifier) return;
                $('#scan_input').val('');
                clearBalanceAlert();

                const $btn = $('#scan_submit_btn');
                setButtonLoading($btn, true);
                const done = () => setButtonLoading($btn, false);

                if (activeSection === 'course') {
                    const courseId = $('#course_id').val();
                    if (!courseId) {
                        showFeedback('danger', 'Select a course before scanning.');
                        done();
                        return;
                    }
                    ajaxScan(courseScanUrl, {
                        identifier,
                        course_id: courseId
                    }, identifier, done);
                    return;
                }

                if (activeSection === 'subject') {
                    const subjectIds = $('.subject-all-check:checked').map(function() {
                        return $(this).val();
                    }).get();
                    if (!subjectIds.length) {
                        showFeedback('danger', 'Select at least one subject before scanning.');
                        done();
                        return;
                    }
                    ajaxScan(subjectScanUrl, {
                        identifier,
                        subject_ids: subjectIds
                    }, identifier, done);
                    return;
                }

                // practical: resolve first, don't mark yet.
                practicalIdentifier = identifier;
                $.ajax({
                    url: practicalResolveUrl,
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    data: {
                        identifier
                    },
                    success: showPracticalSubjectPicker,
                    error: function(xhr) {
                        handleErrorResponse(xhr.responseJSON || {}, identifier);
                    },
                    complete: done
                });
            }

            function ajaxScan(url, data, identifier, done) {
                $.ajax({
                    url,
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    data,
                    success: function(res) {
                        handleOkResponse(res);
                    },
                    error: function(xhr) {
                        handleErrorResponse(xhr.responseJSON || {}, identifier);
                    },
                    complete: done
                });
            }

            function handleErrorResponse(res, identifier) {
                const statusLabels = {
                    not_found: 'Not found',
                    no_enrolment: 'No active enrolment',
                    not_enrolled: "Hasn't started this course",
                    no_practical_subjects: 'No practical subjects assigned',
                    not_assigned: 'Subject not assigned',
                    course_not_open: 'Course attendance not open',
                    practical_not_started: 'Course attendance not started',
                    before_checking_wait: 'Please wait a moment',
                    after_checking_wait: 'Please wait a moment',
                    after_checking_open: 'Close practical session first',
                    no_payment: 'No payment for this course',
                    payment_returned: 'Course payment was returned',
                    certificate_locked: 'Certificate already generated',
                    practical_already_open: 'Another practical subject is open',
                    vehicle_required: 'Vehicle required to start',
                    vehicle_mismatch: 'Vehicle does not match',
                    vehicle_in_use: 'Vehicle in use',
                };
                const label = statusLabels[res.status] || 'Error';
                const name = res.student ? res.student.name : identifier;
                const regNo = res.student ? (res.student.admission_number || '-') : identifier;
                addLogRow(new Date(), name, regNo, '-', '-', '-', label, 'action-error', 'pill-error', null, false, null, null, null);
                showFeedback('danger', res.message || 'Something went wrong.');
            }

            function handleOkResponse(res) {
                (res.results || []).forEach(r => {
                    let cls = 'action-already',
                        pill = 'pill-already',
                        label = 'Already completed today';
                    if (r.action === 'in') {
                        cls = 'action-in';
                        pill = 'pill-in';
                        label = 'Time In';
                    } else if (r.action === 'out') {
                        cls = 'action-out';
                        pill = 'pill-out';
                        label = 'Time Out';
                    } else if (r.action === 'not_assigned') {
                        cls = 'action-error';
                        pill = 'pill-error';
                        label = 'Subject not assigned';
                    } else if (r.action === 'certificate_locked') {
                        cls = 'action-error';
                        pill = 'pill-error';
                        label = 'Certificate already generated';
                    } else if (r.action === 'no_payment') {
                        cls = 'action-error';
                        pill = 'pill-error';
                        label = 'No payment for this course';
                    } else if (r.action === 'payment_returned') {
                        cls = 'action-error';
                        pill = 'pill-error';
                        label = 'Course payment was returned';
                    }

                    const undoable = (r.action === 'in' || r.action === 'out') && !!r.session_id;
                    addLogRow(r.time || new Date(), res.student.name, res.student.admission_number,
                        courseLabel(r.course_id), subjectLabel(r.subject_id), label, 'OK', cls, pill,
                        r.session_id || null, undoable, r.progress || null, subjectProgressFor(res, r.course_id),
                        r.vehicle || null);
                });

                // "Before checking" (course just opened) / "after checking" (a
                // practical session just closed) — real attendance events, not
                // just silent timers. Rendered the same way todayLog() shows
                // them on page load.
                if (res.before_checking) {
                    addLogRow(res.before_checking.starts_at, res.student.name, res.student
                        .admission_number, res.before_checking.course || '-', 'Before Checking',
                        'By ' + (res.before_checking.by || '-'), 'Active', 'action-already',
                        'pill-already', null, false, null, subjectProgressFor(res, res.before_checking.course_id));
                }
                (res.after_checking || []).forEach(evt => {
                    addLogRow(evt.starts_at, res.student.name, res.student.admission_number, evt
                        .course || '-', 'After Checking', 'By ' + (evt.by || '-'), 'Active',
                        'action-already', 'pill-already', null, false, null, subjectProgressFor(res, evt.course_id));
                });

                const intakeNote = res.intake_name ? ` (Intake: ${res.intake_name})` : '';
                showFeedback('success', `${res.student.name}: processed.${intakeNote}`);

                // Fee balance alert — advisory only, never blocks the scan.
                showBalanceAlerts(res.balance_alert ? [res.balance_alert] : Object.values(res
                    .balance_alerts || {}));

                $('#scan_input').focus();
            }

            let balanceAlertTimer = null;

            function clearBalanceAlert() {
                clearTimeout(balanceAlertTimer);
                $('#balance_alert_box').empty();
            }

            function showBalanceAlerts(alerts) {
                if (!alerts.length) {
                    return;
                }

                const money = n => Number(n).toLocaleString(undefined, {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
                const lines = alerts.map(a =>
                    `Outstanding balance: ${money(a.balance)} (course price ${money(a.course_price)}, paid ${money(a.paid_amount)})`
                );

                clearTimeout(balanceAlertTimer);
                $('#balance_alert_box').html(
                    `<div class="alert alert-danger balance-alert-box mt-10 alert-dismissible fade show" role="alert">
                ${lines.join('<br>')}
                <button type="button" class="close" data-dismiss="alert" aria-label="Close" onclick="$(this).closest('.alert').remove();">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>`
                );
                balanceAlertTimer = setTimeout(() => $('#balance_alert_box').empty(), 60000);
            }

            // ---- Section 3 step 2: pick the practical subject ----
            function showPracticalSubjectPicker(res) {
                $('#practical_student_name').text(res.student.name + (res.category ? ' — ' + res.category : ''));

                let html = '';
                (res.subjects || []).forEach((s, i) => {
                    subjectNameById[s.id] = s.name;

                    const doneToday = s.done_today || 0;
                    const doneBefore = Math.max((s.done_count || 0) - doneToday, 0);
                    const isOpen = !!s.is_open;

                    let stateCls = '';
                    let badgeHtml = '';
                    if (isOpen) {
                        stateCls = ' subject-open';
                        badgeHtml =
                            ` <span class="badge badge-info repeat-badge" title="Started, not yet closed — picking this will CLOSE it, not start a new one">In Progress</span>`;
                    }

                    // Practice time instead of "Before Nx": completed, or how
                    // much time is still needed (done / required).
                    const p = s.progress;
                    if (p) {
                        if (p.completed) {
                            stateCls += ' subject-already-done';
                            badgeHtml +=
                                ` <span class="subj-progress subj-progress-done" title="Practice time done ${p.done} of ${p.required}">Completed (${p.done} / ${p.required})</span>`;
                        } else {
                            badgeHtml +=
                                ` <span class="subj-progress subj-progress-left" title="Practice time done ${p.done} of ${p.required}">${p.remaining} more needed (done ${p.done} / ${p.required})</span>`;
                        }
                    } else if (doneBefore + doneToday > 0) {
                        badgeHtml +=
                            ` <span class="subj-progress subj-progress-none" title="No practical time is set for this subject">No time set</span>`;
                    }

                    html += `<div class="form-check ${i === 0 ? 'row-checked' : ''}${stateCls}">
                <input class="form-check-input" type="radio" name="practical_subject" value="${s.id}" id="psubj_${s.id}" ${i === 0 ? 'checked' : ''}>
                <label class="form-check-label" for="psubj_${s.id}">${s.name}${badgeHtml}</label>
            </div>`;
                });
                $('#practical_subject_list').html(html);

                // Vehicle list is scoped server-side: prefers the logged-in
                // staff user's own branch, falling back to the student's
                // enrolment branch(es).
                practicalVehicles = res.vehicles || [];
                practicalSubjects = res.subjects || [];
                let vehicleOptions = '<option value="">Select vehicle</option>';
                practicalVehicles.forEach(v => {
                    const label = v.name + (v.vehicle_number ? (' - ' + v.vehicle_number) : '');
                    vehicleOptions += `<option value="${v.id}">${label}</option>`;
                });
                $('#practical_vehicle_id').html(vehicleOptions).val('');

                if (!practicalVehicles.length) {
                    $('#practical_vehicle_hint').html(
                        '<span class="text-danger">No vehicles are available for this branch — add a vehicle before marking practical attendance.</span>'
                    );
                } else {
                    $('#practical_vehicle_hint').text(
                        "Required. Only vehicles available at this student's branch are listed.");
                }

                // An In Progress subject must be ended with the same vehicle it
                // was started with — preselect it.
                syncVehicleWithSubject();

                $('#practical_note').val('');
                $('#practical_confirm_box').show();
            }

            $('#practical_submit_btn').on('click', function() {
                const subjectId = $('input[name="practical_subject"]:checked').val();
                if (!subjectId || !practicalIdentifier) return;

                const vehicleId = $('#practical_vehicle_id').val();
                // Ending an In Progress session that already has a vehicle
                // doesn't need one picked — the server uses the time-in vehicle.
                const pickedSubject = practicalSubjects.find(s => String(s.id) === String(subjectId));
                const endsWithKnownVehicle = !!(pickedSubject && pickedSubject.is_open && pickedSubject.open_vehicle_id);
                if (!vehicleId && !endsWithKnownVehicle) {
                    showFeedback('danger', 'Select a vehicle — a vehicle is required for practical attendance.');
                    $('#practical_vehicle_id').next('.nice-select').addClass('open');
                    return;
                }

                const $btn = $(this);
                setButtonLoading($btn, true);

                $.ajax({
                    url: practicalScanUrl,
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    data: {
                        identifier: practicalIdentifier,
                        subject_id: subjectId,
                        vehicle_id: vehicleId || null,
                        note: $('#practical_note').val() || null,
                    },
                    success: function(res) {
                        handleOkResponse(res);
                        $('#practical_confirm_box').hide();
                        practicalIdentifier = null;
                    },
                    error: function(xhr) {
                        handleErrorResponse(xhr.responseJSON || {}, practicalIdentifier);
                    },
                    complete: function() {
                        setButtonLoading($btn, false);
                    }
                });
            });

            // ---- Camera QR — only starts once the "Scan with Camera" button is
            // clicked (not automatically on page load). Auto-fill of the decoded
            // value into #scan_input and auto-submit still happen on every decode.
            let qrScanner = null;
            let qrScannerRunning = false;
            let qrScanCooldown = false; // brief pause after a decode so one QR code isn't submitted twice in a row

            function startCamera() {
                if (qrScannerRunning) return;

                qrScanCooldown = false;
                $('#qr-reader').show();
                qrScanner = new Html5Qrcode('qr-reader');
                qrScanner.start({
                        facingMode: 'environment'
                    }, {
                        fps: 10,
                        qrbox: 220
                    },
                    (decodedText) => {
                        if (qrScanCooldown) return;
                        qrScanCooldown = true;
                        $('#scan_input').val(decodedText);
                        submitScan();
                        // Auto-close the camera after every successful scan —
                        // scan one code, camera shuts off; click "Scan with
                        // Camera" again to scan another.
                        stopCamera('Scan captured — click "Scan with Camera" to scan again.');
                    },
                    () => {}
                ).then(() => {
                    qrScannerRunning = true;
                    $('#qr_camera_status').text('Camera QR is on — hold a code up to scan.');
                    $('#camera_toggle_btn').html('<span class="ti-close pr-1"></span> Stop Camera');
                }).catch(err => {
                    $('#qr_camera_status').text('Camera unavailable — manual entry still works.');
                });
            }

            function stopCamera(statusMessage) {
                if (!qrScannerRunning || !qrScanner) return;

                qrScanner.stop().then(() => {
                    qrScanner.clear();
                }).finally(() => {
                    qrScannerRunning = false;
                    $('#qr-reader').hide();
                    $('#qr_camera_status').text(statusMessage || '');
                    $('#camera_toggle_btn').html('<span class="ti-camera pr-1"></span> Scan with Camera');
                });
            }

            $('#camera_toggle_btn').on('click', function() {
                qrScannerRunning ? stopCamera() : startCamera();
            });

            // ---- Scan log + undo ----
            let rowSeq = 0;

            const subjectOccurrenceCounts = {};

            function trackSubjectOccurrence(regNo, course, subject, action) {
                if (action !== 'Time In') return null;
                if (!subject || subject === 'Course-wise' || subject === 'Before Checking' || subject ===
                    'After Checking') {
                    return null;
                }

                const key = (regNo || '-') + '||' + (course || '-') + '||' + subject;
                const count = (subjectOccurrenceCounts[key] || 0) + 1;
                subjectOccurrenceCounts[key] = count;
                return count > 1 ? count : null;
            }

            // Read-only "practice time not completed" cell for practical subjects.
            function progressCell(p) {
                if (!p) return '<span class="text-muted">-</span>';
                if (p.completed) {
                    return `<span class="badge badge-success">Completed</span><div class="small text-muted">${p.done} / ${p.required}</div>`;
                }
                return `<strong class="text-danger">${p.remaining}</strong> left<div class="small text-muted">Done ${p.done} of ${p.required}</div>`;
            }

            // Theory / Practical subjects completed for the row's course,
            // from the scan response (keyed by course id).
            function subjectProgressFor(res, courseId) {
                if (!res || !res.subject_progress || courseId === undefined || courseId === null) return null;
                return res.subject_progress[courseId] || null;
            }

            function subjectCountCell(c) {
                if (!c || !c.total) return '<span class="text-muted">-</span>';
                const done = c.completed >= c.total;
                return `<span class="subj-count ${done ? 'subj-count-done' : 'subj-count-open'}" title="${c.completed} of ${c.total} completed">${c.completed}/${c.total}</span>`;
            }

            function addLogRow(time, student, regNo, course, subject, action, status, cls, pill,
                sessionId, undoable, progress, subjects, vehicle) {
                $('#scan_log_empty').hide();

                const t = (time instanceof Date) ? time.toLocaleTimeString() : time;
                const rowId = 'scan_row_' + (++rowSeq);
                const undoCell = (canUndoScan && sessionId && undoable) ?
                    `<button type="button" class="btn btn-sm btn-outline-danger btn-undo" data-session-id="${sessionId}" data-row-id="${rowId}">Undo</button>` :
                    '';
                const statusHtml = `<span class="status-pill ${pill}">${status}</span>`;

                const repeatCount = trackSubjectOccurrence(regNo, course, subject, action);
                const ordinal = repeatCount === 2 ? '2nd' : (repeatCount ? repeatCount + 'th' : '');
                const subjectHtml = repeatCount ?
                    `${subject} <span class="badge badge-warning repeat-badge" title="Marked ${repeatCount} times today for this subject/course">${ordinal} time</span>` :
                    subject;
                const rowCls = (cls || '') + (repeatCount ? ' row-repeat' : '');

                const row =
                    `<tr id="${rowId}" class="${rowCls}"><td>${t}</td><td>${regNo || '-'}</td><td>${student}</td><td>${course || '-'}</td><td>${subjectHtml}</td><td>${vehicle ? $('<span>').text(vehicle).html() : '<span class="text-muted">-</span>'}</td><td>${progressCell(progress)}</td><td>${subjectCountCell(subjects && subjects.theory)}</td><td>${subjectCountCell(subjects && subjects.practical)}</td><td>${action}</td><td>${statusHtml}</td><td>${undoCell}</td></tr>`;
                $('#scan_log tbody').prepend(row);

                // Brief flash so the newest row is easy to spot.
                const $row = $('#' + rowId);
                $row.addClass('row-flash');
                setTimeout(() => $row.removeClass('row-flash'), 700);
            }

            // Undo is same-day, same-user only, and (for course/practical sessions)
            // strict LIFO relative to each other — all enforced server-side; this
            // button just calls the endpoint and reflects the result.
            $('#scan_log').on('click', '.btn-undo', function() {
                const $btn = $(this);
                const sessionId = $btn.data('session-id');
                const rowId = $btn.data('row-id');

                setButtonLoading($btn, true);

                $.ajax({
                    url: undoUrl,
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    },
                    data: {
                        session_id: sessionId
                    },
                    success: function(res) {
                        $('#' + rowId).removeClass(
                            'action-in action-out action-already action-error').addClass(
                            'action-undone');
                        $btn.remove();
                        showFeedback('success', res.message || 'Undone.');
                    },
                    error: function(xhr) {
                        const res = xhr.responseJSON || {};
                        showFeedback('danger', res.message || 'Could not undo this scan.');
                        setButtonLoading($btn, false);
                    }
                });
            });

            function showFeedback(type, message) {
                $('#scan_feedback').html(`<div class="alert alert-${type} mt-15">${message}</div>`);
                setTimeout(() => $('#scan_feedback').empty(), 4000);
            }

            // ---- Today's Scans — loaded from the server on page load so it
            $.ajax({
                url: todayLogUrl,
                method: 'GET',
                success: function(res) {
                    (res.rows || []).forEach(row => {
                        let cls = row.cls,
                            pill = row.pill;
                        addLogRow(row.time, row.student, row.reg_no, row.course, row.subject, row
                            .action, row.status, cls, pill, row.session_id, row.undoable, row.progress || null,
                            row.subjects || null, row.vehicle || null);
                    });
                }
            });
        });
    </script>
@endpush