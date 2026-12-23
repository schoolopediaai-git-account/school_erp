<?php

namespace App\Http\Controllers;

use App\Support\Printing\PrintablePdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * The printable view of a report a Livewire screen built
 * (PrintablePdf::printLater): kept an hour, for the person who asked only.
 */
class PrintViewController extends Controller
{
    public function __invoke(string $token): Response
    {
        $pdf = PrintablePdf::kept($token);
        abort_if($pdf === null, 404);

        return $pdf->printView((string) $pdf->keptName);
    }
}
