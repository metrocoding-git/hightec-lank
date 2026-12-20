{{--
    Which "category" a page shows — they can differ, so each page says so.
    "category samana wenne nathi wenna puluwan kiyala danna ... ethana
    karala thiyenne student list ekay intake list ekay current category
    eka kiyala danna"

    @include('components.partials.category-note', ['source' => 'invoice' | 'enrolment' | 'student'])
      invoice   — saved on the invoice when it was created (Fee Invoice List, Collection Report)
      enrolment — from Student Intake & Courses (Final Assessment, Certificates, Attendance Cards)
      student   — the student's current category from the Student List (most course reports)
--}}
@php
    $categoryNoteText = \App\Support\CategoryNote::text($source ?? 'invoice');
@endphp
<div class="alert alert-info py-2 px-3 mb-15" style="font-size: 13px;">
    <strong>Category note:</strong> {{ $categoryNoteText }}
</div>
