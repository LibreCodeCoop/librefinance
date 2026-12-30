<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceFieldTest\Fiscal;

use OCA\LibreFinance\PublicAPI\FiscalDocument;
use OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface;
use OCA\LibreFinance\PublicAPI\FiscalDocumentTax;
use RuntimeException;

/**
 * Synthetic fiscal documents, generated in memory: 205 in December 2026 (more
 * than one page) and one cancelled in November. The key carries the workspace
 * id, so a test can prove which workspace core asked for. Two other ids break
 * the contract on purpose.
 */
class SyntheticSource implements FiscalDocumentSourceInterface {
    public function __construct(
        private string $id,
    ) {}

    public function id(): string {
        return $this->id;
    }

    public function appId(): string {
        return 'librefinance_fieldtest';
    }

    public function label(): string {
        return 'Synthetic documents';
    }

    public function documents(int $spaceId, string $from, string $to, string $afterKey, int $limit): array {
        if ($this->id === 'synthetic-failing') {
            throw new RuntimeException('synthetic private detail');
        }
        $all = [self::document($spaceId, 0, '2026-11-30', 'cancelled')];
        for ($i = 1; $i <= 205; $i++) {
            $all[] = self::document($spaceId, $i, '2026-12-10', 'authorized');
        }
        $page = array_values(array_filter($all, static fn (FiscalDocument $d): bool => $d->competence >= $from
            && $d->competence <= $to && strcmp($d->key, $afterKey) > 0));
        $page = array_slice($page, 0, $limit);
        return $this->id === 'synthetic-unordered' ? array_reverse($page) : $page;
    }

    private static function document(int $spaceId, int $number, string $competence, string $status): FiscalDocument {
        return new FiscalDocument(
            key: sprintf('S%d-%05d', $spaceId, $number),
            model: 'nfse',
            direction: 'outbound',
            status: $status,
            number: (string)$number,
            issuedAt: 1796904000,
            competence: $competence,
            issuerTaxId: '11222333000181',
            counterpartyTaxId: null,
            totalMinor: 10000,
            currency: 'BRL',
            taxes: [new FiscalDocumentTax('ISS', 10000, 500, '5.00', true)],
        );
    }
}
