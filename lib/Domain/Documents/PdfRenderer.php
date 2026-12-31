<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;
use DomainException;
use OCP\ITempManager;

/**
 * HTML of our own templates to PDF, with dompdf (LGPL-2.1, see docs/THIRD-PARTY.md). Nothing is loaded from
 * outside the given HTML: remote content, scripts and embedded PHP are off, and only data: images are read.
 * The text stays selectable and in the order of the HTML; DejaVu Sans is embedded (the glyphs used only).
 */
final class PdfRenderer {
    /** Above this the document is refused instead of exhausting the server. */
    public const MAX_HTML_BYTES = 4194304;
    private const FONT = 'DejaVu Sans';

    public function __construct(private ITempManager $temp) {}

    /** @param string $pageLabel text of the page counter, with {n} and {total} */
    public function render(string $html, string $title, string $pageLabel): string {
        self::load();
        if (strlen($html) > self::MAX_HTML_BYTES) {
            throw new DomainException('pdf_too_large');
        }
        $folder = $this->temp->getTemporaryFolder();
        if (!is_string($folder)) {
            throw new DomainException('pdf_unavailable');
        }
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['data://']);
        // An empty folder: a file path in the HTML can never read a file of the server.
        $options->setChroot($folder);
        $options->setTempDir($folder);
        $options->setFontCache($folder);
        $options->setIsFontSubsettingEnabled(true);
        $options->setDefaultFont(self::FONT);
        $options->setDefaultPaperSize('a4');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont(self::FONT);
        $canvas->page_text($canvas->get_width() - 110, $canvas->get_height() - 30,
            strtr($pageLabel, ['{n}' => '{PAGE_NUM}', '{total}' => '{PAGE_COUNT}']), $font, 7, [0.35, 0.35, 0.35]);
        $pdf->addInfo('Title', $title);
        $pdf->addInfo('Creator', 'LibreFinance');
        $bytes = $pdf->output();
        if (!is_string($bytes) || !str_starts_with($bytes, '%PDF-')) {
            throw new DomainException('pdf_unavailable');
        }
        return $bytes;
    }

    /**
     * Whether every character can be printed as written. The embedded font covers Latin, Greek, Cyrillic and
     * more, but not Chinese, Japanese or Korean, and right-to-left scripts are not reordered.
     */
    public static function canPrint(string $text): bool {
        return preg_match('/[\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Devanagari}'
            . '\p{Bengali}\p{Tamil}\p{Telugu}\p{Thai}\p{Khmer}\p{Myanmar}\p{Sinhala}\p{Ethiopic}\x{1F000}-\x{1FFFF}]/u', $text) === 0;
    }

    /** The PDF library is loaded only when a document is generated. */
    private static function load(): void {
        if (class_exists(Dompdf::class)) {
            return;
        }
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(Dompdf::class)) {
            throw new DomainException('pdf_unavailable');
        }
    }
}
