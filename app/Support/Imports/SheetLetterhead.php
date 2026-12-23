<?php

namespace App\Support\Imports;

use App\Support\Context\SchoolContext;
use App\Support\Printing\PrintImage;
use RuntimeException;
use ZipArchive;

/**
 * The school's uploaded print header (Settings → School details) at the top
 * of an Excel report - the picture itself, as on the printed pages.
 *
 * OpenSpout cannot write pictures, so a report is written as usual with one
 * blank row left at the top of every sheet, and the finished .xlsx is then
 * opened as the zip it is and the picture added as a drawing anchored over
 * that row. The row is made just tall enough for the picture, and the picture
 * spans about the width of the sheet's columns with its shape kept.
 *
 * A school without a print header gets no picture and no blank row: its
 * reports stay exactly as they were (Sheet::report()).
 */
final class SheetLetterhead
{
    /** Rows a sheet leaves blank at the top for the picture. */
    public const ROWS = 1;

    /** Widest and narrowest the picture is drawn, in pixels. */
    private const MAX_WIDTH = 900;

    private const MIN_WIDTH = 480;

    /** Tallest the picture is drawn, in pixels - a row is at most 409 points. */
    private const MAX_HEIGHT = 200;

    /** Space above and below the picture inside its row, in pixels. */
    private const PAD = 6;

    /** Excel's column width when a sheet sets none, in characters. */
    private const DEFAULT_COLUMN = 8.43;

    private const EMU_PER_PIXEL = 9525;

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var array<string, self|false> one image a request, read once */
    private static array $cache = [];

    private function __construct(
        private readonly string $png,
        private readonly int $width,
        private readonly int $height,
    ) {}

    /** The current school's print header, or null when it has none (or it cannot be read). */
    public static function current(): ?self
    {
        $school = app(SchoolContext::class)->school();

        if (! $school?->hasPrintHeader()) {
            return null;
        }

        $key = $school->print_header_disk.'|'.$school->print_header_path;

        if (! array_key_exists($key, self::$cache)) {
            $image = PrintImage::pngBytes($school->print_header_disk, $school->print_header_path, 2400, trim: true);
            self::$cache[$key] = $image && $image['width'] > 0 && $image['height'] > 0
                ? new self($image['png'], $image['width'], $image['height'])
                : false;
        }

        return self::$cache[$key] ?: null;
    }

    /**
     * Put the picture at the top of every sheet of the workbook at $file.
     * Each sheet must have left its first row blank (ROWS).
     */
    public function stamp(string $file): void
    {
        $zip = new ZipArchive;

        if ($zip->open($file) !== true) {
            throw new RuntimeException('The Excel file could not be opened to add the letterhead.');
        }

        $temporary = [];

        try {
            $sheets = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (preg_match('#^xl/worksheets/sheet(\d+)\.xml$#', $name, $m)) {
                    $sheets[(int) $m[1]] = $name;
                }
            }

            ksort($sheets);
            $zip->addFromString('xl/media/letterhead.png', $this->png);
            $zip->setCompressionName('xl/media/letterhead.png', ZipArchive::CM_STORE);

            foreach ($sheets as $id => $name) {
                $drawing = 'letterhead'.$id.'.xml';
                [$path, $width, $height, $col, $offset] = $this->sheetXml($zip, $name);
                $temporary[] = $path;

                $zip->addFile($path, $name);
                $zip->addFromString('xl/drawings/'.$drawing, $this->drawingXml($width, $height, $col, $offset));
                $zip->addFromString('xl/drawings/_rels/'.$drawing.'.rels', $this->relationships([
                    ['rIdLetterheadImage', self::NS_REL.'/image', '../media/letterhead.png'],
                ]));
                $this->linkSheet($zip, 'xl/worksheets/_rels/sheet'.$id.'.xml.rels', '../drawings/'.$drawing);
            }

            $this->addContentTypes($zip, array_keys($sheets));

            if (! $zip->close()) {
                throw new RuntimeException('The Excel file could not be saved with the letterhead.');
            }
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * The sheet's xml copied a piece at a time - a register of thousands of
     * rows is never held in memory - with the tall first row added at the
     * start of the data and the drawing linked before the comments' drawing
     * (the order Excel insists on). Returns the copy and the picture's size.
     *
     * @return array{0: string, 1: int, 2: int}
     */
    private function sheetXml(ZipArchive $zip, string $name): array
    {
        $in = $zip->getStream($name);

        if ($in === false) {
            throw new RuntimeException("The sheet {$name} could not be read to add the letterhead.");
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'lhs');
        $out = fopen($path, 'wb');

        if ($out === false) {
            fclose($in);
            throw new RuntimeException('A temporary file for the letterhead could not be made.');
        }

        $link = '<drawing r:id="rIdLetterhead"/>';
        [$width, $height, $col, $offset] = [0, 0, 0, 0];
        $rowDone = false;
        $linkDone = false;
        $carry = '';

        while (true) {
            $chunk = fread($in, 1 << 20);
            $atEnd = $chunk === false || $chunk === '' || feof($in);
            $buffer = $carry.($chunk === false ? '' : $chunk);

            if (! $rowDone && ($at = strpos($buffer, '<sheetData>')) !== false) {
                [$width, $height, $col, $offset] = $this->size(substr($buffer, 0, $at));
                $row = sprintf('<row r="1" ht="%s" customHeight="1"/>', round(($height + 2 * self::PAD) * 0.75, 2));
                $buffer = substr_replace($buffer, '<sheetData>'.$row, $at, strlen('<sheetData>'));
                $rowDone = true;
            }

            if (! $linkDone && ($at = strpos($buffer, '<legacyDrawing')) !== false) {
                $buffer = substr_replace($buffer, $link, $at, 0);
                $linkDone = true;
            }

            if ($atEnd) {
                if (! $linkDone && ($at = strrpos($buffer, '</worksheet>')) !== false) {
                    $buffer = substr_replace($buffer, $link, $at, 0);
                    $linkDone = true;
                }

                fwrite($out, $buffer);
                break;
            }

            // Keep a tail back so a tag split across two pieces is still found.
            $keep = min(64, strlen($buffer));
            fwrite($out, substr($buffer, 0, strlen($buffer) - $keep));
            $carry = substr($buffer, -$keep);
        }

        fclose($in);
        fclose($out);

        if (! $rowDone || ! $linkDone) {
            @unlink($path);
            throw new RuntimeException("The sheet {$name} is not laid out as expected; the letterhead could not be added.");
        }

        return [$path, $width, $height, $col, $offset];
    }

    /**
     * How big the picture is drawn on a sheet: about as wide as its columns
     * (between MIN_WIDTH and MAX_WIDTH), never taller than MAX_HEIGHT, its
     * shape kept. Read from the sheet's <dimension> and <cols>.
     *
     * Centred over the sheet's columns (owner, 2026-12-04: "top center"):
     * also the column it starts in and how far into it, in pixels.
     *
     * @return array{0: int, 1: int, 2: int, 3: int} width, height, start column (from 0), offset
     */
    private function size(string $head): array
    {
        $columns = 1;

        if (preg_match('/<dimension ref="[A-Z]+\d+(?::([A-Z]+)\d+)?"/', $head, $m) && ($m[1] ?? '') !== '') {
            $columns = 0;
            foreach (str_split($m[1]) as $letter) {
                $columns = $columns * 26 + (ord($letter) - 64);
            }
        }

        $widths = array_fill(1, max($columns, 1), self::DEFAULT_COLUMN);

        preg_match_all('/<col\b[^>]*>/', $head, $cols);
        foreach ($cols[0] as $col) {
            if (preg_match('/min="(\d+)"/', $col, $min) && preg_match('/max="(\d+)"/', $col, $max) && preg_match('/width="([\d.]+)"/', $col, $w)) {
                for ($c = (int) $min[1]; $c <= min((int) $max[1], $columns); $c++) {
                    $widths[$c] = (float) $w[1];
                }
            }
        }

        // A character is about 7 pixels in Excel's default font, plus 5 of padding.
        $pixels = array_sum(array_map(fn (float $chars) => $chars * 7 + 5, $widths));
        $width = (int) round(min(max($pixels, self::MIN_WIDTH), self::MAX_WIDTH));
        $height = (int) round($width * $this->height / $this->width);

        if ($height > self::MAX_HEIGHT) {
            $height = self::MAX_HEIGHT;
            $width = (int) round($height * $this->width / $this->height);
        }

        // Where the centred picture starts: column by column from the left.
        $left = max(0, (int) round(($pixels - $width) / 2));
        $col = 0;
        foreach ($widths as $chars) {
            $px = (int) round($chars * 7 + 5);
            if ($left < $px) {
                break;
            }
            $left -= $px;
            $col++;
        }

        return [max($width, 1), max($height, 1), $col, $left];
    }

    private function drawingXml(int $width, int $height, int $col = 0, int $offset = 0): string
    {
        $cx = $width * self::EMU_PER_PIXEL;
        $cy = $height * self::EMU_PER_PIXEL;
        $top = self::PAD * self::EMU_PER_PIXEL;
        $description = htmlspecialchars(__('School letterhead'), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'.self::NS_REL.'">'
            .'<xdr:oneCellAnchor>'
            .'<xdr:from><xdr:col>'.$col.'</xdr:col><xdr:colOff>'.($offset * self::EMU_PER_PIXEL).'</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>'.$top.'</xdr:rowOff></xdr:from>'
            .'<xdr:ext cx="'.$cx.'" cy="'.$cy.'"/>'
            .'<xdr:pic>'
            .'<xdr:nvPicPr><xdr:cNvPr id="2" name="Letterhead" descr="'.$description.'"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            .'<xdr:blipFill><a:blip r:embed="rIdLetterheadImage"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            .'<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            .'</xdr:pic>'
            .'<xdr:clientData/>'
            .'</xdr:oneCellAnchor>'
            .'</xdr:wsDr>';
    }

    /** @param list<array{0: string, 1: string, 2: string}> $links id, type, target */
    private function relationships(array $links): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.self::NS_PACKAGE_REL.'">';

        foreach ($links as [$id, $type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.$type.'" Target="'.$target.'"/>';
        }

        return $xml.'</Relationships>';
    }

    /** The sheet's own relationships, with the drawing added (made when the sheet has none). */
    private function linkSheet(ZipArchive $zip, string $rels, string $target): void
    {
        $existing = $zip->getFromName($rels);
        $link = '<Relationship Id="rIdLetterhead" Type="'.self::NS_REL.'/drawing" Target="'.$target.'"/>';

        $zip->addFromString($rels, is_string($existing) && str_contains($existing, '</Relationships>')
            ? str_replace('</Relationships>', $link.'</Relationships>', $existing)
            : $this->relationships([['rIdLetterhead', self::NS_REL.'/drawing', $target]]));
    }

    /** @param list<int> $sheetIds */
    private function addContentTypes(ZipArchive $zip, array $sheetIds): void
    {
        $types = $zip->getFromName('[Content_Types].xml');

        if (! is_string($types) || ! str_contains($types, '</Types>')) {
            throw new RuntimeException('The Excel file has no content types; the letterhead could not be added.');
        }

        // Defaults first, as Excel itself writes them.
        if (! str_contains($types, 'Extension="png"')) {
            $at = strpos($types, '<Default ');
            $png = '<Default Extension="png" ContentType="image/png"/>';
            $types = $at === false ? str_replace('</Types>', $png.'</Types>', $types) : substr_replace($types, $png, $at, 0);
        }

        $add = '';

        foreach ($sheetIds as $id) {
            $add .= '<Override PartName="/xl/drawings/letterhead'.$id.'.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
        }

        $zip->addFromString('[Content_Types].xml', str_replace('</Types>', $add.'</Types>', $types));
    }
}
