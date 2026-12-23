<?php

namespace App\Services;

use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Models\SchoolClass;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use App\Support\Privacy\Mask;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Carbon;

/**
 * The two printed pieces of Online Admission, rendered on the server
 * (ADR-005):
 *
 *   - the blank paper form, filled in by hand, scanned and read back
 *     (ScanExtractionService) - printed from AdmissionFormCatalogue, so its
 *     fields and their order are the online form's;
 *   - the acknowledgement an applicant gets on submitting: the application
 *     number, what was sent, and the document checklist.
 *
 * Every page carries the form code, its version and "Page n of N" in the
 * footer, so a loose page is never mistaken for another.
 */
class AdmissionPdfService
{
    public function __construct(
        private readonly AdmissionFormCatalogue $form,
        private readonly AdmissionDocumentRules $documents,
        private readonly AdmissionSettingsService $settings,
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    public function blankForm(): string
    {
        $classes = $this->settings->openClasses();

        if ($classes->isEmpty()) {
            $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();
        }

        $sections = [];

        foreach ($this->form->sections() as $section) {
            if ($section['fields'] === [] || $section['key'] === 'submit') {
                continue;
            }

            $sections[] = [
                'label' => $section['label'],
                'fields' => array_map(fn (string $key) => $this->paperField($key, $classes->pluck('name', 'id')->all()), $section['fields']),
            ];
        }

        $pdf = Pdf::loadView('pdf.admission-form', [
            'letterhead' => Letterhead::for($this->context->school()),
            'session' => $this->settings->session()?->name,
            'sections' => $sections,
            'documents' => $this->documentList(),
            'code' => $this->code(),
        ])->setPaper('a4', 'portrait');

        return $this->withFooter($pdf, __('Admission application form'), withCode: true);
    }

    public function acknowledgement(AdmissionApplication $application, ?string $resumeUrl = null): string
    {
        $data = $application->data ?? [];
        $attached = $application->documents()->get();
        $attachedCodes = $attached->map(fn (AdmissionDocument $doc) => (string) $doc->type)->all();

        $rows = [];

        foreach ($this->form->sections() as $section) {
            foreach ($section['fields'] as $key) {
                if ($key === 'declaration' || ! $this->form->isVisible($key, $data)) {
                    continue;
                }

                $value = $this->display($key, $data);

                // Only what was answered: a page of dashes hides what matters.
                if ($value === '—') {
                    continue;
                }

                $rows[$section['label']][] = ['label' => $this->form->field($key)['label'], 'value' => $value];
            }
        }

        $documents = collect($this->documents->forApplication($data, $application->documentRulesAsSent()))->map(fn (array $doc) => $doc + [
            'attached' => in_array($doc['code'], $attachedCodes, true),
        ])->filter(fn (array $doc) => $doc['required'] || $doc['attached'])->values()->all();

        $pdf = Pdf::loadView('pdf.admission-acknowledgement', [
            'letterhead' => Letterhead::for($this->context->school()),
            'application' => $application,
            'session' => $application->academicSession?->name,
            'rows' => $rows,
            'documents' => $documents,
            'resumeUrl' => $resumeUrl,
        ])->setPaper('a4', 'portrait');

        return $this->withFooter($pdf, __('Acknowledgement :no', ['no' => $application->application_no]), withCode: false);
    }

    /**
     * A field's answer as a person reads it: the list's name, not the code;
     * dates as dd/mm/yyyy; Aadhaar masked.
     *
     * @param  array<string, mixed>  $data
     */
    public function display(string $key, array $data): string
    {
        $value = $data[$key] ?? null;
        $field = $this->form->field($key);

        if ($field['type'] === 'flag') {
            return $value ? __('Yes') : __('No');
        }

        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field['type']) {
            'date' => rescue(fn () => Carbon::parse($value)->format('d/m/Y'), (string) $value, false),
            'digits' => $key === 'aadhaar' ? (Mask::aadhaar((string) $value) ?? '—') : (string) $value,
            'phone' => '+91 '.$value,
            'lookup', 'class', 'prev_class', 'choice', 'section' => (string) ($this->form->options($key, 'staff', $data)[$value] ?? $value),
            default => (string) $value,
        };
    }

    /**
     * @param  array<int, string>  $classes
     * @return array<string, mixed>
     */
    private function paperField(string $key, array $classes): array
    {
        $field = $this->form->field($key);

        $options = match ($field['type']) {
            'class' => $classes,
            'lookup', 'prev_class', 'choice', 'flag' => $this->form->options($key, 'staff'),
            default => [],
        };

        return [
            'key' => $key,
            'label' => $field['label'],
            'type' => $field['type'],
            'digits' => $field['digits'] ?? null,
            'boxes' => $field['boxes'] ?? null,
            'required' => $field['required'] ?? false,
            'when' => $field['when'] ?? [],
            'helper' => $field['helper'] ?? null,
            'options' => $options,
        ];
    }

    /** @return list<array{label: string, rule: string, always: bool}> */
    private function documentList(): array
    {
        $labels = $this->lookups->options('student_document_type');

        return collect($this->documents->catalogue())
            ->filter(fn ($spec, $code) => isset($labels[$code]))
            ->map(fn ($spec, $code) => ['label' => $labels[$code], 'rule' => $spec['rule'], 'always' => $spec['when'] === 'always'])
            ->values()->all();
    }

    private function code(): string
    {
        return config('admissions.paper_form_code').' v'.config('admissions.paper_form_version');
    }

    /** "Page n of N" on every page - and the paper form's code - drawn after layout. */
    private function withFooter(DomPdf $pdf, string $title, bool $withCode): string
    {
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $school = (string) ($this->context->school()?->name ?? '');

        $canvas->page_text(40, 815, ($withCode ? $this->code().'  ·  ' : '').$school.'  ·  '.$title, $font, 7, [0.37, 0.4, 0.44]);
        $canvas->page_text(500, 815, __('Page').' {PAGE_NUM} '.__('of').' {PAGE_COUNT}', $font, 8, [0.12, 0.14, 0.16]);

        return $pdf->output();
    }
}
