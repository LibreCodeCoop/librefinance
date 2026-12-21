<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Pix;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * The receiving side of the BACEN Pix API (github.com/bacen/pix-api) for one
 * connection: what a bank app implements with its own authentication, base URL
 * and quirks. Methods return the decoded bank JSON; transport errors are thrown
 * as Http\HttpFailure. BacenPixProvider maps everything to core objects.
 */
interface BacenPixApi {
    /** The connection this client is bound to. */
    public function boundContext(): BankConnectionContext;

    /**
     * Every received Pix in [$start, $end] (the bank's window, inclusive), all pages.
     * @return list<array<string,mixed>>
     */
    public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array;

    /** GET /pix/{e2eid}. @return array<string,mixed> */
    public function pixByEndToEndId(string $endToEndId): array;

    /** PUT /pix/{e2eid}/devolucao/{id}. @return array<string,mixed> */
    public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array;

    /** GET /pix/{e2eid}/devolucao/{id}. @return array<string,mixed> */
    public function pixRefundStatus(string $endToEndId, string $refundId): array;
}
