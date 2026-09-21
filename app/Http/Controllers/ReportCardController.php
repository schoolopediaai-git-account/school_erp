<?php

namespace App\Http\Controllers;

use App\Models\ReportFile;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Services\ReportCardTemplateService;
use App\Services\ResultService;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Report cards as PDF (M12-04): one student's, or a class's in one file for
 * printing. Read from the stored result, so a card printed next year is the
 * card printed today.
 *
 * The route's `can:exams.results` guards both; the school scope on the model
 * bindings keeps another school's results a 404.
 */
class ReportCardController extends Controller
{
    public function show(Result $result, ResultService $results): Response
    {
        $card = $results->reportCard($result);

        return $this->pdf([$card], Str::slug($card['setup']->name.' '.$card['student']->fullName()).'.pdf');
    }

    public function bulk(Request $request, ResultSetup $setup, ResultService $results): Response
    {
        $classId = $request->integer('class');
        abort_unless($classId > 0, 404);

        $cards = $results->reportCards($setup, $classId, $request->integer('section') ?: null);
        abort_if($cards === [], 404);

        $label = $cards[0]['class']->name.($request->integer('section') && $cards[0]['section'] ? ' '.$cards[0]['section']->name : '');

        return $this->pdf($cards, Str::slug($setup->name.' '.$label).'.pdf');
    }

    /**
     * The office's tabulation sheet for one class (M12-05): landscape, a
     * student a row, a subject a column.
     */
    public function tabulation(Request $request, ResultSetup $setup, ResultService $results): Response
    {
        $classId = $request->integer('class');
        abort_unless($classId > 0, 404);

        $sheet = $results->tabulation($setup, $classId, $request->integer('section') ?: null);
        abort_if($sheet['rows'] === [], 404);

        return $this->sheet('pdf.tabulation', $sheet, $setup->name.' tabulation '.$this->label($sheet));
    }

    /**
     * Every result of the session side by side (M12-05) - the year on one
     * line a student.
     */
    public function consolidated(Request $request, ResultService $results): Response
    {
        $classId = $request->integer('class');
        abort_unless($classId > 0, 404);

        $sheet = $results->consolidated($classId, $request->integer('section') ?: null);
        abort_if($sheet['setups'] === [], 404);

        return $this->sheet('pdf.consolidated', $sheet, 'consolidated '.$this->label($sheet));
    }

    /**
     * A file the queue built (M12-07). The link is signed and short-lived, so
     * a marksheet is not a URL somebody keeps.
     */
    public function file(ReportFile $file): Response
    {
        abort_unless($file->isReady(), 404);

        $disk = Storage::disk($file->disk);

        abort_unless($disk->exists($file->path), 404);

        return response($disk->get($file->path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.Str::slug($file->label).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * An office sheet: landscape, because a class does not fit across A4
     * portrait once it has eight subjects.
     *
     * @param  array<string, mixed>  $sheet
     */
    private function sheet(string $view, array $sheet, string $name): Response
    {
        return Pdf::loadView($view, [
            'sheet' => $sheet,
            'letterhead' => Letterhead::for($sheet['school'] ?? null),
        ])->setPaper('a4', 'landscape')->stream(Str::slug($name).'.pdf');
    }

    /** @param array<string, mixed> $sheet */
    private function label(array $sheet): string
    {
        return $sheet['class']?->name.($sheet['section'] ? ' '.$sheet['section']->name : '');
    }

    /** @param list<array<string, mixed>> $cards */
    private function pdf(array $cards, string $filename): Response
    {
        // In the result's own design (M12-06).
        return app(ReportCardTemplateService::class)->pdf($cards)->stream($filename);
    }
}
