<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DownloadsImportRejects;
use App\Models\StaffImport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Not imported" workbook of a staff import, behind a signed, short-lived
 * link (8.7) - it holds salaries and personal details, so it is never on a
 * public path.
 */
class StaffImportController extends Controller
{
    use DownloadsImportRejects;

    public function rejects(StaffImport $import): Response
    {
        return $this->rejectsResponse($import, 'staff');
    }
}
