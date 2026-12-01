<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubjectAttendanceSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'intake_id',
        'course_id',
        'subject_id',
        'checkpoint_type',
        'attendance_date',
        'time_in',
        'time_out',
        'vehicle_id',
        'note',
        'marked_in_by',
        'marked_out_by',
    ];

    protected $casts = [
        'attendance_date' => 'date',
        'time_in' => 'datetime',
        'time_out' => 'datetime',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function intake()
    {
        return $this->belongsTo(Intake::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(TrainingVehicle::class, 'vehicle_id');
    }

    public function markedInBy()
    {
        return $this->belongsTo(\App\Models\User::class, 'marked_in_by');
    }

    public function getAttendanceBranchAttribute()
    {
        $branches = $this->markedInBy?->branches;

        if ($branches && $branches->count() === 1) {
            return $branches->first();
        }

        return $this->intake?->branch;
    }

    public function markedOutBy()
    {
        return $this->belongsTo(\App\Models\User::class, 'marked_out_by');
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('time_out');
    }

    public function scopeToday($query)
    {
        return $query->whereDate('attendance_date', now()->toDateString());
    }

    /** Ordinary course/subject/practical rows only — excludes before/after checking rows. */
    public function scopeNotCheckpoint($query)
    {
        return $query->whereNull('checkpoint_type');
    }

    public function scopeBeforeChecking($query)
    {
        return $query->where('checkpoint_type', 'before_checking');
    }

    public function scopeAfterChecking($query)
    {
        return $query->where('checkpoint_type', 'after_checking');
    }

    public function isCheckpoint(): bool
    {
        return !is_null($this->checkpoint_type);
    }

    /**
     * 'Daily Attendance' / 'Theory' / 'Practical' / 'Before Checking' /
     * 'After Checking' — lets the report and CSV export tell rows apart
     * even though checkpoint rows share subject_id = null with real
     * course-wide (daily attendance) rows.
     */
    public function getTypeLabelAttribute(): string
    {
        if ($this->checkpoint_type === 'before_checking') {
            return 'Before Checking';
        }

        if ($this->checkpoint_type === 'after_checking') {
            return 'After Checking';
        }

        if (is_null($this->subject_id)) {
            return 'Daily Attendance';
        }

        return match (optional($this->subject)->type) {
            'P' => 'Practical',
            'T' => 'Theory',
            default => '-',
        };
    }

    /**
     * True when the time-out was written by the automatic time-out
     * (ScanAttendanceController::autoCloseMissingDailyOut), not by a scan.
     */
    public function getIsAutoOutAttribute(): bool
    {
        return $this->time_out
            && is_null($this->marked_out_by)
            && str_contains((string) $this->note, \App\Http\Controllers\ScanAttendanceController::AUTO_OUT_NOTE);
    }

    /** "Out By" text: the staff member, or "AUTO OUT" for automatic time-outs. */
    public function getOutByLabelAttribute(): string
    {
        if ($this->is_auto_out) {
            return 'AUTO OUT';
        }

        return optional($this->markedOutBy)->name ?? '';
    }

    /**
     * The time-out used when COUNTING time (practice time, theory time,
     * observation minutes, subject completion, reports).
     *
     * A scanned time-out is used as it is. An AUTO OUT (written by the
     * system as 11:59 PM — the out scan was missed) only counts up to the
     * student's last real scan that day (any in-scan, or a scanned out),
     * never past the written time and never before its own time-in. So a
     * forgotten out scan doesn't add hours of time nobody did, and an evening
     * session isn't cut to 0 either.
     */
    public function getCountedTimeOutAttribute(): ?Carbon
    {
        if (!$this->time_out) {
            return null;
        }

        if (!$this->is_auto_out || !$this->time_in) {
            return $this->time_out;
        }

        $lastReal = static::lastRealScanAt((int) $this->student_id, $this->attendance_date);
        $end = $lastReal && $lastReal->lt($this->time_out) ? $lastReal : $this->time_out;

        return $end->lt($this->time_in) ? $this->time_in->copy() : $end->copy();
    }

    /** @var array<string, ?Carbon> per-request cache for lastRealScanAt() */
    protected static array $lastRealScanCache = [];

    /**
     * Latest real scan of the student on that date: the latest time-in of any
     * session, or time-out of any session that was NOT closed automatically.
     */
    public static function lastRealScanAt(int $studentId, $date): ?Carbon
    {
        $day = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
        $key = $studentId . '|' . $day;

        if (!array_key_exists($key, static::$lastRealScanCache)) {
            $marker = '%' . \App\Http\Controllers\ScanAttendanceController::AUTO_OUT_NOTE . '%';

            $row = static::query()
                ->where('student_id', $studentId)
                ->whereDate('attendance_date', $day)
                ->selectRaw(
                    'MAX(time_in) AS last_in, MAX(CASE WHEN marked_out_by IS NULL AND note LIKE ? THEN NULL ELSE time_out END) AS last_out',
                    [$marker]
                )
                ->first();

            $times = array_filter([$row->last_in ?? null, $row->last_out ?? null]);
            // Illuminate's Carbon — the same class the date casts return.
            static::$lastRealScanCache[$key] = $times ? \Illuminate\Support\Carbon::parse(max($times)) : null;
        }

        return static::$lastRealScanCache[$key];
    }

    /**
     * SQL version of counted_time_out for queries that add up minutes in
     * the database. $t = the alias of subject_attendance_sessions in the query.
     */
    public static function countedTimeOutSql(string $t = 'subject_attendance_sessions'): string
    {
        $marker = str_replace("'", "''", \App\Http\Controllers\ScanAttendanceController::AUTO_OUT_NOTE);
        $isAuto = "({$t}.marked_out_by IS NULL AND {$t}.note LIKE '%{$marker}%')";
        $lastReal = "GREATEST("
            . "COALESCE((SELECT MAX(o.time_in) FROM subject_attendance_sessions o WHERE o.student_id = {$t}.student_id AND o.attendance_date = {$t}.attendance_date), {$t}.time_in), "
            . "COALESCE((SELECT MAX(o2.time_out) FROM subject_attendance_sessions o2 WHERE o2.student_id = {$t}.student_id AND o2.attendance_date = {$t}.attendance_date AND NOT (o2.marked_out_by IS NULL AND o2.note LIKE '%{$marker}%')), {$t}.time_in))";

        return "(CASE WHEN {$t}.time_out IS NOT NULL AND {$isAuto} THEN GREATEST({$t}.time_in, LEAST({$t}.time_out, {$lastReal})) ELSE {$t}.time_out END)";
    }

    /** Duration in minutes, null while still open (no time_out yet). */
    public function getDurationMinutesAttribute(): ?int
    {
        if (!$this->time_in || !$this->time_out) {
            return null;
        }

        return Carbon::parse($this->time_in)->diffInMinutes(Carbon::parse($this->counted_time_out));
    }

    /** Human readable "Hh Mm" duration string. */
    public function getDurationLabelAttribute(): string
    {
        $minutes = $this->duration_minutes;

        if ($minutes === null) {
            return '—';
        }

        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return ($hours > 0 ? $hours . 'h ' : '') . $remaining . 'm';
    }
}