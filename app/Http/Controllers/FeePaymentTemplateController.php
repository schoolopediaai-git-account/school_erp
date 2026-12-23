<?php

namespace App\Http\Controllers;

use App\Services\FeePaymentTemplateService;
use App\Support\Context\SchoolContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The fee payments workbook to fill in, made from this session's fee setup
 * (FeePaymentTemplateService). The route carries `can:fees.import`.
 */
class FeePaymentTemplateController extends Controller
{
    public function __invoke(FeePaymentTemplateService $template, SchoolContext $context): StreamedResponse
    {
        $session = $context->session();

        abort_if($session === null, 404);

        return $template->download($session);
    }
}
