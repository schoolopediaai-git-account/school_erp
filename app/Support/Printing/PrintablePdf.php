<?php

namespace App\Support\Printing;

use App\Models\PrintSetting;
use App\Support\Content\Words;
use Barryvdh\DomPDF\PDF;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The dompdf wrapper every Pdf::loadView() gets (bound in
 * AppServiceProvider). On top of it, printView(): a report opens first as
 * a printable HTML page - paper, orientation and margins picked by the
 * school - and only "Download PDF" there builds the PDF, on the paper picked
 * Download Excel there gives the same page's tables as a workbook
 * (HtmlTableExcel). (owner, 2026-12-04: "pdf se phele html view ... sara report main same
 * rule hoga").
 */
class PrintablePdf extends PDF
{
    /** Paper sizes offered, in mm (portrait). */
    #[Words]
    public const PAPERS = [
        'a4' => ['A4', 210, 297],
        'a3' => ['A3', 297, 420],
        'a5' => ['A5', 148, 210],
        'letter' => ['Letter', 215.9, 279.4],
        'legal' => ['Legal', 215.9, 355.6],
    ];

    /** Margins offered, in mm; "" keeps the report's own margins. */
    #[Words]
    public const MARGINS = [
        '' => ['As designed', null],
        'narrow' => ['Narrow', 5],
        'normal' => ['Normal', 10],
        'wide' => ['Wide', 20],
    ];

    /** Table line widths offered, in px; "" keeps the report's own lines. */
    #[Words]
    public const LINE_WIDTHS = ['' => 'As designed', '0.5' => 'Thin (0.5 px)', '1' => 'Normal (1 px)', '1.5' => 'Thick (1.5 px)', '2' => 'Thicker (2 px)', '3' => 'Very thick (3 px)'];

    /** Hides what a report marks as for the screen only, on paper (the PDF and the browser's Print). */
    public const SCREEN_ONLY = '.pv-screen-only { display: none !important; } .pv-screen-line { border: 0 !important; }';

    /**
     * Last touches that need the paper the PDF is drawn on (an admit card
     * filling its share of the sheet): fn (html, width pt, height pt, margin
     * mm or null for the report's own) => html. See finishWith().
     */
    private ?\Closure $finisher = null;

    /** The file name of a report brought back by kept(). */
    public ?string $keptName = null;

    private string $html = '';

    /** HTML dompdf has not read yet: only a PDF needs it to, and on a long report that takes minutes. */
    private ?string $unread = null;

    /** @var array<string, string> pictures the HTML names by imageToken(), as data URIs (withImages()) */
    private array $images = [];

    /** @var string|float[] */
    private string|array $paper = 'a4';

    private string $orientation = 'portrait';

    public function loadHTML(string $string, ?string $encoding = null): self
    {
        $this->html = $string;
        $this->unread = $string;
        $this->rendered = false;

        return $this;
    }

    /**
     * Pictures a long report repeats on every page (its header), each kept
     * once: the HTML has imageToken() as the src.
     *
     * @param  iterable<string|null>  $images  data URIs
     */
    public function withImages(iterable $images): self
    {
        foreach ($images as $image) {
            if (filled($image)) {
                $this->images[self::imageToken($image)] = $image;
            }
        }

        return $this;
    }

    /** What an <img src> says for a picture given to withImages(). */
    public static function imageToken(string $image): string
    {
        return 'pv-image:'.md5($image);
    }

    public function getDomPDF(): Dompdf
    {
        $this->read();

        return parent::getDomPDF();
    }

    public function render(): void
    {
        $this->read();
        parent::render();
    }

    public function __call($method, $parameters)
    {
        $this->read();

        return parent::__call($method, $parameters);
    }

    /** Hand dompdf the HTML it has not read yet. */
    private function read(): void
    {
        if ($this->unread !== null) {
            $this->draw($this->unread);
        }
    }

    /** Give dompdf this HTML to draw, its shared pictures put in. */
    private function draw(string $html): void
    {
        $this->unread = null;
        parent::loadHTML($this->images === [] ? $html : strtr($html, $this->images));
    }

    /** @param  string|float[]  $paper */
    public function setPaper(string|array $paper, string $orientation = 'portrait'): self
    {
        $this->paper = is_string($paper) ? strtolower($paper) : $paper;
        $this->orientation = strtolower($orientation) === 'landscape' ? 'landscape' : 'portrait';
        // An own size in points (a landscape card): its shape says which way it lies.
        if (is_array($paper) && (float) ($paper[2] ?? 0) > (float) ($paper[3] ?? 0)) {
            $this->orientation = 'landscape';
        }
        $this->dompdf->setPaper($paper, $orientation);

        return $this;
    }

    /** Run $finisher on the HTML just before the PDF is drawn, on its final paper. */
    public function finishWith(\Closure $finisher): self
    {
        $this->finisher = $finisher;

        return $this;
    }

    /** The finishing touches on this paper and the report's own margins, for a PDF streamed straight away. */
    public function finish(): self
    {
        $this->draw($this->finished($this->html, null));

        return $this;
    }

    private function finished(string $html, ?float $marginMm): string
    {
        if ($this->finisher === null) {
            return $html;
        }
        $size = $this->dompdf->getPaperSize();

        return ($this->finisher)($html, (float) $size[2] - (float) $size[0], (float) $size[3] - (float) $size[1], $marginMm);
    }

    /** The HTML the PDF is made from. */
    public function html(): string
    {
        return $this->html;
    }

    /**
     * The printable page, or - with ?pdf=1 - the PDF on the paper,
     * orientation and margins the page's bar sent.
     */
    public function printView(string $fileName, ?\Closure $excel = null, ?Request $request = null): Response|StreamedResponse
    {
        $request ??= request();
        $reportKey = self::reportKey($request, $fileName);
        $saved = self::saved($reportKey);
        // The school's saved settings for this report are where it starts; what the address sends wins.
        if ($saved !== []) {
            $request = $request->duplicate(array_merge($saved, $request->query()));
        }

        // A report with an Excel file of its own (toolsheets, UDISE) gives
        // that; any other gives its page's tables (HtmlTableExcel).
        if ($request->boolean('excel')) {
            return $excel !== null
                ? $excel()
                : HtmlTableExcel::download($this->html, preg_replace('/\.pdf$/i', '', $fileName).'.xlsx');
        }
        [$paper, $orientation, $margin] = $this->choice($request);
        [$look, $lines] = self::looks($request);

        // The mobile app (api/*) always gets the PDF itself.
        if ($request->boolean('pdf') || $request->is('api/*')) {
            if ($paper !== 'original') {
                $this->setPaper($paper, $orientation);
            }
            // Marks drawn for the screen only (a card's guides) never reach the paper.
            $style = self::SCREEN_ONLY.($margin !== '' ? '@page { margin: '.self::MARGINS[$margin][1].'mm; }' : '')
                .self::linesCss($lines);
            $this->draw($this->finished(
                PrintLook::apply(self::inject($this->html, '<style>'.$style.'</style>'), $look, $this->dompdf->getOptions()),
                $margin !== '' ? (float) self::MARGINS[$margin][1] : null,
            ));

            return $this->stream($fileName);
        }

        return response(self::inject(
            self::inlineFiles($this->html, $this->images),
            view('pdf.print-view.head', $this->viewData($paper, $orientation, $margin))->render(),
            view('pdf.print-view.bar', $this->viewData($paper, $orientation, $margin) + [
                'title' => preg_replace('/\.pdf$/i', '', $fileName),
                'query' => $request->except(['pdf', 'excel', 'paper', 'orientation', 'margin', 'look', 'lines']),
                'url' => $request->url(),
                'look' => (object) $look,
                'isSaved' => $saved !== [],
                'lines' => $lines,
                'lineWidths' => self::LINE_WIDTHS,
                // Which report this is, so its text size and lines are remembered for it.
                'reportKey' => $reportKey,
            ])->render(),
        ))->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * For a report built inside a Livewire action, which cannot answer with
     * a page: keeps the report for an hour, for this user only, and gives the
     * address of its printable view (PrintViewController).
     */
    public function printLater(string $fileName): string
    {
        $token = Str::random(40);
        Cache::put(self::cacheKey($token), [
            'user' => auth()->id(),
            // Packed: the database cache cannot take a long report as it is (max_allowed_packet).
            'packed' => base64_encode((string) gzcompress($this->html)),
            'images' => array_values($this->images),
            'paper' => $this->paper,
            'orientation' => $this->orientation,
            'file' => $fileName,
        ], now()->addHour());

        return route('print-view', $token);
    }

    /** A report kept by printLater(), for this user, or null. */
    public static function kept(string $token): ?self
    {
        $kept = Cache::get(self::cacheKey($token));
        if (! is_array($kept) || $kept['user'] !== auth()->id()) {
            return null;
        }

        /** @var self $pdf */
        $pdf = app('dompdf.wrapper');
        // 'html': one kept before reports were packed.
        $pdf->loadHTML(isset($kept['packed']) ? (string) gzuncompress((string) base64_decode($kept['packed'])) : $kept['html']);
        $pdf->withImages($kept['images'] ?? []);
        $pdf->setPaper($kept['paper'], $kept['orientation']);
        $pdf->keptName = $kept['file'];

        return $pdf;
    }

    private static function cacheKey(string $token): string
    {
        return 'print-view:'.$token;
    }

    /**
     * Pictures a report names by their path on the server (a card's page,
     * a photo - dompdf reads them from disk) cannot be loaded by a browser.
     * Each is put into the page once, as a data URI, and set on its <img>s
     * when the page opens. Pictures only: any other file stays as it was.
     * The pictures of withImages() are set the same way.
     *
     * @param  array<string, string>  $shared
     */
    private static function inlineFiles(string $html, array $shared = []): string
    {
        $images = [];
        $html = (string) preg_replace_callback('/\ssrc="([^"]+)"/i', function (array $m) use (&$images, $shared) {
            if (isset($shared[$m[1]])) {
                $key = 'i'.substr(md5($m[1]), 0, 12);
                $images[$key] = $shared[$m[1]];

                return ' src="" data-pv-src="'.$key.'"';
            }
            $path = html_entity_decode($m[1], ENT_QUOTES);
            if (preg_match('#^(data:|https?:|//)#i', $path) === 1 || ! @is_file($path)) {
                return $m[0];
            }
            $key = 'i'.substr(md5($path), 0, 12);
            if (! isset($images[$key])) {
                $mime = (string) @mime_content_type($path);
                if (! str_starts_with($mime, 'image/')) {
                    return $m[0];
                }
                $images[$key] = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
            }

            return ' src="" data-pv-src="'.$key.'"';
        }, $html);

        if ($images === []) {
            return $html;
        }

        $script = '<script>(function () { var img = '.json_encode($images, JSON_UNESCAPED_SLASHES).';'
            .' document.querySelectorAll("[data-pv-src]").forEach(function (el) { el.src = img[el.getAttribute("data-pv-src")] || ""; }); })();</script>';

        return stripos($html, '</body>') !== false
            ? substr_replace($html, $script.'</body>', strripos($html, '</body>'), 7)
            : $html.$script;
    }

    /**
     * Each section's text size and bold (?look=, JSON - PrintLook) and the
     * table line width the bar sent; "" lines keeps the report's own.
     *
     * @return array{0: array<string, array{size: float, bold: bool}>, 1: string}
     */
    private static function looks(Request $request): array
    {
        $lines = (string) $request->query('lines', '');

        return [PrintLook::clean($request->query('look', '')), array_key_exists($lines, self::LINE_WIDTHS) ? $lines : ''];
    }

    /** Every table line at the width picked (the PDF; the bar does the same on screen). */
    private static function linesCss(string $lines): string
    {
        return $lines === '' ? '' : 'table, th, td { border-width: '.$lines.'px !important; }';
    }

    /**
     * The school's saved print settings for this report (PrintSetting), as
     * the address would send them, or [] when it has none or cannot be read.
     *
     * @return array<string, string>
     */
    private static function saved(string $reportKey): array
    {
        try {
            $settings = PrintSetting::query()->where('report_key', $reportKey)->value('settings');
        } catch (Throwable) {
            return [];
        }
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }
        if (! is_array($settings)) {
            return [];
        }

        return array_filter([
            'paper' => $settings['paper'] ?? null,
            'orientation' => $settings['orientation'] ?? null,
            'margin' => $settings['margin'] ?? null,
            'lines' => $settings['lines'] ?? null,
            'look' => isset($settings['look']) ? json_encode((object) PrintLook::clean($settings['look'])) : null,
        ], fn ($v) => is_string($v));
    }

    /**
     * A name for the report that stays the same between prints of it: the
     * route's name, or - for a report kept by printLater() - its file name
     * without the dates and numbers that change.
     */
    private static function reportKey(Request $request, string $fileName): string
    {
        $route = $request->route()?->getName();
        if (is_string($route) && $route !== 'print-view') {
            return $route;
        }

        return 'kept:'.trim((string) preg_replace('/[-_\s]*\d[\d_-]*/', '-', preg_replace('/\.pdf$/i', '', $fileName)), '-');
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function choice(Request $request): array
    {
        $own = is_string($this->paper) && isset(self::PAPERS[$this->paper]) ? $this->paper : 'original';
        $paper = (string) $request->query('paper', $own);
        if (! isset(self::PAPERS[$paper]) && ! ($paper === 'original' && $own === 'original')) {
            $paper = $own;
        }

        $orientation = (string) $request->query('orientation', $this->orientation);
        if (! in_array($orientation, ['portrait', 'landscape'], true)) {
            $orientation = $this->orientation;
        }

        $margin = (string) $request->query('margin', '');
        if (! array_key_exists($margin, self::MARGINS)) {
            $margin = '';
        }

        return [$paper, $orientation, $margin];
    }

    /** @return array<string, mixed> */
    private function viewData(string $paper, string $orientation, string $margin): array
    {
        return [
            'paper' => $paper,
            'orientation' => $orientation,
            'margin' => $margin,
            'papers' => self::PAPERS,
            'margins' => self::MARGINS,
            'original' => $this->originalSize(),
            'own' => self::ownMargin($this->html),
        ];
    }

    /**
     * A report's own odd-sized paper (ID cards, stickers), in mm as set,
     * or null when it is a named size.
     *
     * @return array{0: float, 1: float}|null
     */
    private function originalSize(): ?array
    {
        if (! is_array($this->paper)) {
            return null;
        }
        $pt = fn ($v) => round((float) $v * 25.4 / 72, 1);

        return [$pt($this->paper[2] ?? 0), $pt($this->paper[3] ?? 0)];
    }

    /**
     * The margin (mm) the report sets on its own @page, so the sheet on
     * screen sits where the paper will: 0 for a report card drawn edge to
     * edge, which then is centred like the paper. Null when it sets none.
     */
    private static function ownMargin(string $html): ?float
    {
        if (preg_match('/@page\s*\{[^}]*?margin\s*:\s*([\d.]+)\s*(mm|cm|in|pt|px)?/i', $html, $m) !== 1) {
            return null;
        }

        return round((float) $m[1] * match (strtolower($m[2] ?? '')) {
            'cm' => 10, 'in' => 25.4, 'pt' => 25.4 / 72, 'px' => 25.4 / 96, default => 1,
        }, 2);
    }

    /** Put $head before </head> and $body just after <body ...>. */
    private static function inject(string $html, string $head, string $body = ''): string
    {
        $html = stripos($html, '</head>') !== false
            ? substr_replace($html, $head.'</head>', stripos($html, '</head>'), 7)
            : $head.$html;

        if ($body !== '' && preg_match('/<body[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            $html = substr($html, 0, $at).$body.substr($html, $at);
        } elseif ($body !== '') {
            $html = $body.$html;
        }

        return $html;
    }
}
