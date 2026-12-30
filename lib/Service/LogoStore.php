<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Images of accounts, companies, contacts and items, private to a finance space and stored in
 * Nextcloud AppData as {kind}-logos/space-{id}/{kind}-{id}. There is no public URL,
 * external host, SVG, local file path, or shared user folder. Callers authorize first.
 */
final class LogoStore {
    public const ACCOUNT = 'account';
    public const COMPANY = 'company';
    public const CONTACT = 'contact';
    public const ITEM = 'item';

    private const MAX_BYTES = 524288;
    private const MAX_SIDE = 2048;

    public function __construct(private IAppData $appData) {}

    /** @return int the new random version: one per change, no global public appdata path */
    public function save(string $kind, int $spaceId, int $id, string $imageBase64): int {
        if ($imageBase64 === '' || strlen($imageBase64) > (int)ceil(self::MAX_BYTES * 4 / 3) + 8
            || preg_match('~[^A-Za-z0-9+/=]~', $imageBase64)) {
            throw new DomainException('invalid_' . $kind . '_logo');
        }
        $content = base64_decode($imageBase64, true);
        if ($content === false || strlen($content) === 0 || strlen($content) > self::MAX_BYTES) {
            throw new DomainException('invalid_' . $kind . '_logo');
        }
        self::mime($kind, $content);
        $folder = $this->folder($kind, $spaceId, true);
        $name = $kind . '-' . $id;
        if ($folder->fileExists($name)) $folder->getFile($name)->putContent($content);
        else $folder->newFile($name, $content);
        return random_int(1, 2147483647);
    }

    /** @return array{content:string,mime:string} */
    public function read(string $kind, int $spaceId, int $id): array {
        try {
            $file = $this->folder($kind, $spaceId)->getFile($kind . '-' . $id);
            if ($file->getSize() > self::MAX_BYTES) throw new DomainException('invalid_' . $kind . '_logo');
            $content = $file->getContent();
            return ['content' => $content, 'mime' => self::mime($kind, $content)];
        } catch (NotFoundException) {
            throw new DomainException($kind . '_logo_not_found');
        }
    }

    public function delete(string $kind, int $spaceId, int $id): void {
        try {
            $folder = $this->folder($kind, $spaceId);
            if ($folder->fileExists($kind . '-' . $id)) $folder->getFile($kind . '-' . $id)->delete();
        } catch (NotFoundException) {
            // Nothing stored for this space.
        }
    }

    private function folder(string $kind, int $spaceId, bool $create = false): ISimpleFolder {
        $rootName = $kind . '-logos';
        try {
            $root = $this->appData->getFolder($rootName);
        } catch (NotFoundException $e) {
            if (!$create) throw $e;
            try { $root = $this->appData->newFolder($rootName); }
            catch (\Throwable) { $root = $this->appData->getFolder($rootName); }
        }
        try {
            return $root->getFolder('space-' . $spaceId);
        } catch (NotFoundException $e) {
            if (!$create) throw $e;
            return $root->getOrCreateFolder('space-' . $spaceId);
        }
    }

    private static function mime(string $kind, string $data): string {
        $image = @getimagesizefromstring($data);
        if (!is_array($image) || count($image) < 3
            || (int)$image[0] < 1 || (int)$image[1] < 1
            || (int)$image[0] > self::MAX_SIDE || (int)$image[1] > self::MAX_SIDE) {
            throw new DomainException('invalid_' . $kind . '_logo');
        }
        $mime = (string)($image['mime'] ?? '');
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new DomainException('invalid_' . $kind . '_logo');
        }
        return $mime;
    }
}
