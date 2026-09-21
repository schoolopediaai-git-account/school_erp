<?php

namespace App\Http\Controllers;

use App\Models\ReportCardTemplate;
use App\Services\ReportCardTemplateService;
use App\Support\Printing\Letterhead;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The designer's preview (M12-06): one card in a design, as a page the
 * browser draws - quick enough to redraw on every change, and it shows on a
 * phone, where a PDF inside a frame does not - or as the real PDF.
 *
 * `draft=1` shows what the designer has on screen and has not saved; it is
 * per person, so nobody sees somebody else's half-made design. The route's
 * `can:results.manage` guards it; the school scope on the binding keeps
 * another school's design a 404.
 */
class ReportCardDesignController extends Controller
{
    public function preview(Request $request, ReportCardTemplate $template, ReportCardTemplateService $designs): Response
    {
        $design = $designs->previewDesign($request->user(), $template, $request->boolean('draft'));
        $card = $designs->previewCard();

        if ($request->query('as') === 'pdf') {
            return $designs->pdf([$card], $design)->stream(Str::slug($template->name).'-preview.pdf');
        }

        return response()->view('pdf.report-card', [
            'cards' => [$card],
            'design' => $design,
            'letterhead' => Letterhead::for($card['school'] ?? null),
            'screen' => true,
        ])->header('Cache-Control', 'no-store');
    }
}
