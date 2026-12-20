<?php

namespace App\Support;

/**
 * One wording for "which category is this?", used on the pages (via
 * components/partials/category-note) and at the top of their exports, so a
 * page and its export always say the same thing.
 *
 * The app keeps a student's category in three places, which can differ:
 *  - on each invoice, saved when the invoice was created;
 *  - on each enrolment (Student Intake & Courses row);
 *  - on the student (Student List) — the current category.
 */
class CategoryNote
{
    public static function text(string $source): string
    {
        return match ($source) {
            'enrolment' => 'The category shown here is the one on the student\'s enrolment in '
                . 'Student Intake & Courses for this course/intake. It can differ from the category on '
                . 'the invoice (Fee Invoice List) and from the student\'s current category in the Student List.',
            'student' => 'The category shown here is the student\'s current category from the Student List. '
                . 'It can differ from the category on the invoice (saved when the invoice was created) and '
                . 'from the category on the enrolment in Student Intake & Courses.',
            default => 'The category shown here is the one saved on the invoice when it was created — not '
                . 'a category the student was moved to later. It can differ from the category on the enrolment '
                . 'in Student Intake & Courses and from the student\'s current category in the Student List. '
                . 'Invoices that didn\'t save a category show the student\'s current category, marked "(current)".',
        };
    }
}
