<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\Student;
use App\Models\User;
use App\Services\AdmitCardService;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * One child's admit card as a PDF, for the parents' app - the same card the
 * office prints (AdmitCardService::cards + pdf).
 *
 * The `signed` middleware proves the address was handed out by
 * AdmitCardService::pdfUrl, for this parent, a short while ago. It is still
 * checked again here: the parent must still be this child's, and the card
 * still shown to the child's class - hidden since, it is gone.
 */
class AdmitCardPdfController extends Controller
{
    public function __invoke(Request $request, int $exam, int $student, AdmitCardService $cards, SchoolContext $context): Response
    {
        $parent = User::query()->whereNull('blocked_at')->find($request->integer('user'));
        $child = Student::query()->find($student);
        $found = Exam::query()->find($exam);

        abort_if($parent === null || $child === null || $found === null, 404);
        abort_unless(app(ParentScope::class)->allowsStudent($parent, $child), 404);

        // The exam has to be of the session this parent has picked (their
        // own choice, else the school's default) - the one the app listed
        // the card in. Another session's exam is a 404.
        $chosen = $parent->academic_session_id ?? $context->defaultSession()?->id;
        abort_if($chosen !== null && (int) $found->academic_session_id !== (int) $chosen, 404);

        // The exam's own session: there is no login here to choose one.
        $session = AcademicSession::query()->find($found->academic_session_id);

        if ($session !== null) {
            $context->useSession($session);
        }

        $card = $cards->childCard($found, $child, $parent);

        abort_if($card === null, 404, __('This admit card is not ready yet.'));

        $name = Str::slug('admit-card '.$found->name.' '.$child->fullName()).'.pdf';

        return $cards->pdf($found, [$card['card']])->finish()->stream($name);
    }
}
