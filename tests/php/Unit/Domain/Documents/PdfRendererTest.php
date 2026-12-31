<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use OCA\LibreFinance\Domain\Documents\PdfRenderer;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

final class PdfRendererTest extends TestCase {
    private string $folder = '';

    /** The unit environment ships no nextcloud/ocp types: declare the one boundary used. */
    public static function setUpBeforeClass(): void {
        if (!interface_exists('OCP\\ITempManager')) {
            eval('namespace OCP; interface ITempManager { public function getTemporaryFolder($postFix = ""); }');
        }
    }

    protected function setUp(): void {
        $this->folder = sys_get_temp_dir() . '/lf-pdf-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700);
    }

    protected function tearDown(): void {
        array_map(unlink(...), glob($this->folder . '/*') ?: []);
        rmdir($this->folder);
    }

    private function renderer(): PdfRenderer {
        $temp = $this->createStub(ITempManager::class);
        $temp->method('getTemporaryFolder')->willReturn($this->folder . '/');
        return new PdfRenderer($temp);
    }

    public function testRendersPagesWithoutLoadingFilesOrRunningScripts(): void {
        $pdf = $this->renderer()->render('<html><body><p>Um</p><img src="' . __FILE__ . '"><img src="http://127.0.0.1:9/x.png">'
            . '<script type="text/php">throw new \RuntimeException("php ran");</script>'
            . '<script>app.alert(1)</script><p style="page-break-before:always">Dois</p></body></html>', 'Título', 'Página {n} de {total}');
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame(2, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
        self::assertStringNotContainsString('/JavaScript', $pdf);
        self::assertStringContainsString('DejaVuSans', $pdf);
    }

    public function testRefusesAnEndlessDocument(): void {
        $this->expectExceptionMessage('pdf_too_large');
        $this->renderer()->render(str_repeat('x', PdfRenderer::MAX_HTML_BYTES + 1), 't', '{n}');
    }

    public function testKnowsTheScriptsItCannotPrint(): void {
        self::assertTrue(PdfRenderer::canPrint('Ação Ωmega Жук łódź ß €'));
        foreach (['株式会社', 'شركة', 'חברה'] as $name) {
            self::assertFalse(PdfRenderer::canPrint($name), $name);
        }
    }
}
