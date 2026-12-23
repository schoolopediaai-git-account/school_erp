<?php

/*
| Online admission (PROJECT_PLAN module 20, TASKS M27).
|
| The business rules - which documents, when - live in
| App\Support\Admissions\AdmissionDocumentRules and
| docs/rules/online-admission.md. This file holds only technical limits.
*/
return [
    // What an applicant may upload. PDFs are stored as they are, so their cap
    // is hard; images are shrunk to WebP on the way in, so they may start
    // larger - a phone photograph is 3-4 MB.
    'pdf_max_kb' => 1024,
    'image_max_kb' => 5120,

    // Scanned paper forms (staff only). A whole four-page form in one PDF is
    // bigger than any single applicant document.
    'scan_max_kb' => 10240,
    'scan_max_files' => 8,

    // Public form limits: Turnstile + these + a resume link.
    'limits' => [
        // New applications started from one IP address, per hour.
        'start_per_ip_per_hour' => 10,
        // New applications against one mobile number, per day.
        'start_per_mobile_per_day' => 3,
        // Look-ups by application number + date of birth, per IP, per 10 minutes.
        'resume_per_ip' => 5,
        // Uploads to one application, per hour.
        'uploads_per_hour' => 60,
    ],

    // Printed on every page of the paper form, so staff and the reader can
    // tell a page and its version apart. Change the version whenever the
    // paper layout moves a field.
    'paper_form_code' => 'ADM-F1',
    'paper_form_version' => '1',
];
