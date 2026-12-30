<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserSession;

/**
 * Keeps the exact bytes of an imported statement in the importing person's own Files, where only they see it
 * until they share it. The import then links the file as evidence, with its hash.
 */
final class StatementOriginalStore {
    private const FOLDERS = ['LibreFinance', 'Statements'];
    private const EXTENSIONS = ['camt053' => 'xml', 'mt940' => 'sta'];

    public function __construct(private IRootFolder $root, private IUserSession $session) {}

    public function write(int $bankAccountId, string $format, ?string $through, string $sha256, string $bytes): File {
        $uid = $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
        try {
            $folder = $this->root->getUserFolder($uid);
            foreach (self::FOLDERS as $name) {
                $node = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFolder($name);
                if (!$node instanceof Folder) {
                    throw new DomainException('file_path_conflict');
                }
                $folder = $node;
            }
            // Never overwrites: a file with this name, even an equal one, stays as it is.
            $name = $folder->getNonExistingName(
                self::name($bankAccountId, $format, $through, $sha256));
            return $folder->newFile($name, $bytes);
        } catch (DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Quota, encryption or storage problems: nothing was imported.
            throw new DomainException('file_write_failed', previous: $e);
        }
    }

    public function discard(File $file): void {
        try {
            $file->delete();
        } catch (\Throwable) {
            // The import already failed; an unlinked copy in the person's own files is harmless.
        }
    }

    public static function name(int $bankAccountId, string $format, ?string $through, string $sha256): string {
        return ($through ?? 'statement') . '-' . $bankAccountId . '-' . substr($sha256, 0, 12) . '.' . self::EXTENSIONS[$format];
    }
}
