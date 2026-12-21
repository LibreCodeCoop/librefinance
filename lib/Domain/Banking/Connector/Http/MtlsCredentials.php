<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

/** Client certificate and key by path; the key password, if any, is read from a file at send time. */
final readonly class MtlsCredentials {
    public function __construct(
        public string $certificatePath,
        public string $keyPath,
        public ?string $keyPasswordPath = null,
    ) {
    }

    public function usable(): bool {
        return is_file($this->certificatePath) && is_readable($this->certificatePath)
            && is_file($this->keyPath) && is_readable($this->keyPath)
            && ($this->keyPasswordPath === null || (is_file($this->keyPasswordPath) && is_readable($this->keyPasswordPath)));
    }
}
