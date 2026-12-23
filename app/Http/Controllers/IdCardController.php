<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\IdCardSetting;
use App\Models\Staff;
use App\Models\Student;
use App\Services\IdCardService;
use App\Support\Access\TeachingScope;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identity cards as PDF (M14-05): one student's or a class's (or section's);
 * one staff member's or the staff's (or a department's). `format=card` is one
 * card a page for a card printer; anything else, nine to an A4 sheet.
 *
 * The routes' `can:` middleware guards them; the school scope on the models
 * keeps another school's people a 404. Anyone without a photograph is left
 * out - the screen names them before the print is asked for.
 */
class IdCardController extends Controller
{
    public function students(Request $request, IdCardService $cards): Response
    {
        try {
            if ($request->filled('student')) {
                $student = Student::query()->findOrFail($request->integer('student'));
                app(TeachingScope::class)->authorizeStudent($request->user(), $student);
                $set = $cards->student($student);
                $name = 'id-card-'.$student->fullName();
            } else {
                abort_unless($request->integer('class') > 0, 404);
                // A teacher prints only the sections they teach.
                $set = $cards->studentsOfClass($request->integer('class'), $request->integer('section') ?: null, $request->user());
                $name = 'id-cards-class-'.$request->integer('class');
            }
        } catch (DomainRefusal) {
            abort(404);
        }

        return $this->pdf($cards, IdCardSetting::STUDENT, $set['cards'], $request->query('format', IdCardService::SHEET), $name);
    }

    public function staff(Request $request, IdCardService $cards): Response
    {
        if ($request->filled('staff')) {
            $member = Staff::query()->findOrFail($request->integer('staff'));
            $set = $cards->staffMember($member);
            $name = 'id-card-'.$member->fullName();
        } else {
            $set = $cards->staffOf($request->integer('department') ?: null);
            $name = 'staff-id-cards';
        }

        return $this->pdf($cards, IdCardSetting::STAFF, $set['cards'], $request->query('format', IdCardService::SHEET), $name);
    }

    /** @param list<array<string, mixed>> $list */
    private function pdf(IdCardService $cards, string $type, array $list, mixed $format, string $name): Response
    {
        // Nobody with a photograph: nothing to print.
        abort_if($list === [], 404);

        return $cards->pdf($type, $list, (string) $format)->stream(Str::slug($name).'.pdf');
    }
}
