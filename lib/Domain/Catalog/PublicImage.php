<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Catalog;

use DomainException;

/** Redraws an image, so nothing but its pixels is published: a photo may carry the place and the person in its metadata. */
final class PublicImage {
    /** @param string $content PNG, JPEG or WebP whose size was already checked */
    public static function redraw(string $content, string $mime): string {
        $image = @imagecreatefromstring($content);
        if ($image === false) {
            throw new DomainException('invalid_item_logo');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        $drawn = match ($mime) {
            'image/png' => imagepng($image),
            'image/jpeg' => imagejpeg($image, null, 88),
            'image/webp' => imagewebp($image, null, 88),
            default => false,
        };
        $result = (string)ob_get_clean();
        if (!$drawn || $result === '') {
            throw new DomainException('invalid_item_logo');
        }
        return $result;
    }
}
