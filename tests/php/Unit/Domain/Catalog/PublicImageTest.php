<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Catalog;

use DomainException;
use OCA\LibreFinance\Domain\Catalog\PublicImage;
use PHPUnit\Framework\TestCase;

final class PublicImageTest extends TestCase {
    private static function jpeg(): string {
        ob_start();
        imagejpeg(imagecreatetruecolor(8, 6));
        return (string)ob_get_clean();
    }

    public function testMetadataIsNotPublished(): void {
        $jpeg = self::jpeg();
        $comment = 'GPS -23.55 -46.63 someone';
        $tagged = substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment . substr($jpeg, 2);
        self::assertSame([8, 6], array_slice((array)getimagesizefromstring($tagged), 0, 2));
        $clean = PublicImage::redraw($tagged, 'image/jpeg');
        self::assertStringNotContainsString('GPS', $clean);
        self::assertSame([8, 6, 'image/jpeg'], [getimagesizefromstring($clean)[0], getimagesizefromstring($clean)[1], getimagesizefromstring($clean)['mime']]);
    }

    public function testATransparentImageStaysTransparent(): void {
        $image = imagecreatetruecolor(2, 2);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int)imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $clean = imagecreatefromstring(PublicImage::redraw((string)ob_get_clean(), 'image/png'));
        self::assertNotFalse($clean);
        self::assertSame(127, imagecolorsforindex($clean, (int)imagecolorat($clean, 0, 0))['alpha']);
    }

    public function testRefusesWhatIsNotAnImageItKnows(): void {
        foreach ([['<svg/>', 'image/png'], [self::jpeg(), 'image/svg+xml']] as [$content, $mime]) {
            try {
                PublicImage::redraw($content, $mime);
                self::fail($mime);
            } catch (DomainException $e) {
                self::assertSame('invalid_item_logo', $e->getMessage());
            }
        }
    }
}
