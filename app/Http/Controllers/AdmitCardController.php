<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AdmitCardService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admit cards: a class's, a section's or one student's, for one
 * exam. They open first as the printable view every report uses
 * (PrintablePdf::printView - paper, margins, Print, Download PDF); ?pdf=1
 * gives the PDF itself. Thin (ADR-002) - AdmitCardService decides who gets a card and what
 * it says. The route's `can:exams.admit-cards` guards it; a teacher gets
 * only the sections they teach (the service narrows by TeachingScope), and
 * the school scope on the models makes another school's exam or class a 404.
 */
class AdmitCardController extends Controller
{
    public function print(Request $request, AdmitCardService $cards): Response
    {
        // Only an exam of the session picked in the top bar; another
        // session's (a stale link) is a 404.
        $exam = Exam::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->findOrFail($request->integer('exam'));
        $class = SchoolClass::query()->findOrFail($request->integer('class'));
        $section = $request->integer('section') > 0 ? Section::query()->findOrFail($request->integer('section')) : null;
        // One student (?student=), the students ticked on the page
        // (?students=4,9,12), or everybody.
        $ticked = collect(explode(',', (string) $request->query('students', '')))
            ->map(fn ($id) => (int) trim($id))->filter(fn (int $id) => $id > 0)->unique()->values()->all();
        $students = $request->integer('student') > 0 ? $request->integer('student') : ($ticked !== [] ? $ticked : null);

        $type = in_array($request->query('type'), AdmitCardService::TYPES, true) ? $request->query('type') : 'all';
        $optional = $request->integer('optional') > 0 ? $request->integer('optional') : null;
        $stream = $request->integer('stream') > 0 ? $request->integer('stream') : null;
        $layout = in_array($request->query('layout'), AdmitCardService::LAYOUTS, true) ? $request->query('layout') : 'two';

        try {
            $printed = $cards->cards($exam, $class, $section?->id, $request->user(), $students, $type, $optional, $stream);
        } catch (DomainRefusal $e) {
            abort(404, $e->getMessage());
        }

        abort_if($printed === [], 404, __('There are no students to print admit cards for.'));

        $name = Str::slug('admit-cards '.$exam->name.' '.$class->name.' '.($section?->name ?? '')).'.pdf';

        return $cards->pdf($exam, $printed, $layout)->printView($name);
    }
}
