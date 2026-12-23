<?php

namespace App\Support\Admissions\Reading;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\ErrorType;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Context\SchoolContext;
use Psr\Http\Client\ClientInterface;

/**
 * Reads a scanned paper admission form with Claude (Anthropic API).
 *
 * One request per scan: every page (a PDF as a document block, a photo as an
 * image block), then the instruction. The answer is constrained to a JSON
 * schema generated from AdmissionFormCatalogue - the same list the paper form
 * is printed from - so the two cannot drift. It is the beta messages call
 * because that is where the server-side refusal fallback lives
 * (`server-side-fallback-2026-07-01`, `fallbacks: "default"`).
 *
 * Nothing here decides what happens next: the result goes back to
 * ScanExtractionService, which checks every value against the form's rules
 * and flags what staff must look at. What the model says is never written
 * to the register directly.
 */
class ClaudeAdmissionFormReader implements AdmissionFormReader
{
    /** The request body limit is 32 MB; base64 grows a file by a third. */
    public const MAX_REQUEST_BYTES = 32 * 1024 * 1024;

    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function __construct(
        private readonly AdmissionFormCatalogue $form,
        private readonly SchoolContext $context,
        // For tests: a PSR-18 client that answers instead of the network.
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    public function read(array $pages): ReadResult
    {
        if (! $this->isConfigured()) {
            throw new ScanReadFailed(__('Reading scans with AI is not set up. Type the form in by hand.'));
        }

        $content = [];
        $size = 0;

        foreach ($pages as $page) {
            // No newlines in the base64 - base64_encode never adds them.
            $data = base64_encode($page->bytes);
            $size += strlen($data);

            $content[] = $page->isPdf()
                ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $data]]
                : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $this->imageType($page->mime), 'data' => $data]];
        }

        if ($size > self::MAX_REQUEST_BYTES - 512 * 1024) {
            throw new ScanReadFailed(__('The scan is too large to read in one go (over 32 MB). Upload it as smaller images or a lower-resolution PDF.'));
        }

        // The pages first, then what to do with them.
        $content[] = ['type' => 'text', 'text' => $this->prompt()];

        try {
            $message = $this->client()->beta->messages->create(
                model: (string) config('services.anthropic.model', 'claude-opus-5'),
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $this->form->readerSchema()]],
                fallbacks: 'default',
                betas: [self::FALLBACK_BETA],
            );
        } catch (APIStatusException $e) {
            throw $this->statusFailure($e);
        } catch (APIConnectionException $e) {
            // Timeouts are connection errors too. The SDK has already retried
            // twice; the queue tries again later.
            throw new ScanReadFailed(__('Could not reach the AI service. It will be tried again.'), retryable: true, previous: $e);
        }

        if ($message->stopReason === 'refusal') {
            throw new ScanReadFailed(__('The AI declined to read this scan. Type the form in by hand.'));
        }

        if ($message->stopReason === 'max_tokens') {
            throw new ScanReadFailed(__('The AI’s answer was cut short. It will be tried again.'), retryable: true);
        }

        $text = null;

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text = $block->text;
                break;
            }
        }

        $json = $text === null ? null : json_decode($text, true);

        if (! is_array($json) || ! is_array($json['fields'] ?? null)) {
            throw new ScanReadFailed(__('The AI’s answer could not be understood. It will be tried again.'), retryable: true);
        }

        return new ReadResult(
            fields: $this->normaliseFields($json['fields']),
            raw: (string) $text,
            model: $message->model,
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
            formCode: is_string($json['form_code'] ?? null) ? $json['form_code'] : null,
        );
    }

    private function client(): Client
    {
        return new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: $this->transporter ? ['transporter' => $this->transporter] : null,
        );
    }

    /**
     * The instruction. Plain and specific: what the document is, what to
     * return for each field, and to leave a field blank with low confidence
     * rather than guess - a wrong date of birth on a marksheet is worse than
     * an empty box a clerk fills in.
     */
    public function prompt(): string
    {
        $school = $this->context->school()?->name ?? 'the school';
        $code = config('admissions.paper_form_code').' v'.config('admissions.paper_form_version');

        return <<<PROMPT
        These pages are a handwritten admission application form for {$school}, an Indian school. The form was printed by the school (form code {$code}, printed in the footer of every page with "Page n of N") and filled in by hand by a parent, then scanned or photographed. Pages may be out of order, rotated or photographed at an angle.

        Read every field listed below and return, for each one:
        - value: what is written, in the format given for the field. For a tick-box field, the code of the option that is ticked. Use an empty string when the field is blank, crossed out, or you cannot read it.
        - confidence: "high" when the writing is clear and unambiguous; "medium" when you are fairly sure but a character or two could be read another way; "low" when you are guessing or the field is blank or unreadable.
        - note: a few words when something is unclear (for example "last digit smudged", "two boxes ticked", "overwritten"); otherwise an empty string.

        Do not guess. If you cannot read a value with reasonable certainty, return an empty value with low confidence rather than a plausible-looking one - staff will check every uncertain field against the paper. Never invent a value that is not on the page, and do not copy a value from one field into another (for example, do not fill the mother's mobile from the father's).

        Formats: dates are written DD/MM/YYYY in boxes - return them as YYYY-MM-DD. Aadhaar numbers are 12 digits, mobile numbers 10 digits (Indian, starting 6-9, without +91), PIN codes 6 digits: return digits only, no spaces. If a number has the wrong count of digits, return what is written and say so in the note with low confidence. Names: return them as written, with normal capitalisation.

        Also return form_code: the form code and version printed in the page footer, or an empty string if you cannot see it.

        Fields:
        {$this->form->readerFieldGuide()}
        PROMPT;
    }

    private function statusFailure(APIStatusException $e): ScanReadFailed
    {
        $type = $e->type;

        return match (true) {
            in_array($type, [ErrorType::RATE_LIMIT_ERROR, ErrorType::OVERLOADED_ERROR, ErrorType::API_ERROR, ErrorType::TIMEOUT_ERROR], true),
            ($e->status ?? 0) >= 500 || $e->status === 429 => new ScanReadFailed(__('The AI service is busy. It will be tried again.'), retryable: true, previous: $e),
            $type === ErrorType::AUTHENTICATION_ERROR, $type === ErrorType::PERMISSION_ERROR => new ScanReadFailed(__('The AI key was refused. Check ANTHROPIC_API_KEY on the server.'), previous: $e),
            $type === ErrorType::BILLING_ERROR => new ScanReadFailed(__('The AI account has a billing problem. Check the Anthropic console.'), previous: $e),
            default => new ScanReadFailed(__('The AI service refused the request (:status). Type the form in by hand, or try again.', ['status' => $e->status ?? '?']), previous: $e),
        };
    }

    /** The image types the API takes; UploadHandler stores every image as WebP. */
    private function imageType(string $mime): string
    {
        return in_array($mime, ['image/webp', 'image/jpeg', 'image/png', 'image/gif'], true) ? $mime : 'image/webp';
    }

    /**
     * Every field the form has, whether or not the answer carried it.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, array{value: string, confidence: string, note: string}>
     */
    private function normaliseFields(array $fields): array
    {
        $out = [];

        foreach ($this->form->readerFields() as $key) {
            $field = is_array($fields[$key] ?? null) ? $fields[$key] : [];
            $confidence = (string) ($field['confidence'] ?? 'low');

            $out[$key] = [
                'value' => (string) ($field['value'] ?? ''),
                'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : 'low',
                'note' => (string) ($field['note'] ?? ''),
            ];
        }

        return $out;
    }
}
