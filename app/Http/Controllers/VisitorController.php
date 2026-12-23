<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The visitor book's two doors out of the page (front-desk-module.md §5;
 * M23-30, M23-31): a visitor's photo, and one day's register on A4.
 *
 * Both sit behind `can:frontdesk.visitors` on the route. A visit is looked up
 * through the school scope, so another school's id is a 404.
 */
class VisitorController extends Controller
{
    /** The photo, from the private disk - never a public path. */
    public function photo(int $visitor): StreamedResponse
    {
        $row = Visitor::query()->findOrFail($visitor);

        abort_unless($row->hasPhoto(), 404);

        $disk = Storage::disk((string) $row->photo_disk);
        abort_unless($disk->exists((string) $row->photo_path), 404);

        return $disk->response((string) $row->photo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * One day's register (today unless ?date=Y-m-d), A4 landscape: every
     * visit that day in the order they came in, with a column to sign.
     */
    public function register(Request $request, VisitorService $visitors, LookupCatalogue $lookups): \Symfony\Component\HttpFoundation\Response
    {
        $raw = (string) $request->query('date', '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1 && strtotime($raw) !== false ? $raw : $visitors->today();

        $rows = $visitors->browse(VisitorService::TAB_ALL, '', $date)
            ->reorder()->orderBy('in_at')->orderBy('id')
            ->with(['meetStaff:id,first_name,middle_name,last_name', 'student:id,first_name,middle_name,last_name', 'visitorType:id,name'])
            ->get();

        $school = School::query()->find(app(SchoolContext::class)->schoolId());
        $day = CarbonImmutable::createFromFormat('Y-m-d', $date, VisitorService::TZ) ?? CarbonImmutable::now(VisitorService::TZ);

        return Pdf::loadView('pdf.visitor-register', [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'day' => $day,
            'rows' => $rows,
            'purpose' => fn (Visitor $v) => (string) ($lookups->label($v->purpose_id) ?? ''),
            'people' => (int) $rows->sum('people_count'),
        ])
            ->setPaper('a4', 'landscape')
            ->printView('visitor-register-'.$date.'.pdf');
    }
}
