<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Add Intake & Course — "Export all". Same columns as the table on the page
 * (without Actions). Dates are yyyy-mm-dd.
 */
class StudentIntakeExport implements FromQuery, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    public function __construct(private Builder $query)
    {
    }

    public function query()
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [
            ['Category note: ' . \App\Support\CategoryNote::text('enrolment')],
            [
                'ID', 'Student Name', 'Name Verified', 'Category', 'Admission No', 'NIC', 'NIC Verified',
                'Intake', 'Course', 'Change Course', 'Mobile 1', 'Mobile 2', 'Mobile 1 Verified',
                'Mobile 2 Verified', 'Branch', 'Address', 'Address Verified', 'Enroll Date', 'Status',
                'Note', 'Created By', 'Updated By', 'Created At', 'Updated At',
            ],
        ];
    }

    public function map($row): array
    {
        $s = $row->student;
        $yes = fn ($key) => $s && $s->isVerified($key) ? 'YES' : 'NO';

        return [
            $row->id,
            $s->student_name ?? '-',
            $yes('Full Name Verified'),
            $row->studentCategory->category_name ?? $s?->studentCategory?->category_name ?? '-',
            $s->admission_number ?? '',
            $s->national_id_number ?? '',
            $yes('NIC Verified'),
            $row->intake->name ?? '-',
            $row->course->name ?? '-',
            $row->change_course->name ?? '-',
            $s->phone_number ?? '',
            $s->phone_number_2 ?? '-',
            $yes('phone_number'),
            $yes('Mobile Number 2 Verified'),
            $row->branch->name ?? '-',
            $s->permanent_address ?? '-',
            $yes('permanent_address'),
            $row->created_at?->format('Y-m-d') ?? '-',
            ucfirst((string) $row->status),
            $row->notes,
            $row->user->name ?? '-',
            $row->updatedBy->name ?? '-',
            $row->created_at?->format('Y-m-d') ?? '-',
            $row->updated_at?->format('Y-m-d') ?? '-',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['italic' => true]],
            2 => ['font' => ['bold' => true]],
        ];
    }
}
