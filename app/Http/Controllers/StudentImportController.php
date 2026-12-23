<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DownloadsImportRejects;
use App\Models\StudentImport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Not imported" workbook of a student import, behind a signed,
 * short-lived link (8.7) - it holds children's details, so it is never on a
 * public path.
 */
class StudentImportController extends Controller
{
    use DownloadsImportRejects;

    public function rejects(StudentImport $import): Response
    {
        return $this->rejectsResponse($import, 'students');
    }
}
