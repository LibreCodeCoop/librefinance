<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A fiscal document as authorized by the tax authority (fiscal document
 * contract v1). It is a read-only fact: core never edits or posts it.
 *
 * - key: stable identifier inside the source and workspace (for example the
 *   access key); pages are ordered by key.
 * - model: document model, for example nfse, nfe, nfce, cte.
 * - direction: outbound (issued by the workspace) or inbound (received).
 * - status: authorized, cancelled or replaced.
 * - issuedAt: UTC epoch seconds. competence: business date Y-m-d.
 * - issuerTaxId / counterpartyTaxId: digits only (CPF 11 or CNPJ 14), the
 *   counterparty may be unknown (null).
 * - totalMinor: document total in minor units of currency (ISO 4217).
 * - invoiceId: the core invoice this document belongs to, when linked.
 */
final class FiscalDocument {
    public const DIRECTIONS = ['outbound', 'inbound'];
    public const STATUSES = ['authorized', 'cancelled', 'replaced'];
    public const MAX_TAXES = 50;
    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/D';
    private const MODEL_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D';
    private const TAX_ID_PATTERN = '/^(\d{11}|\d{14})$/D';

    /** @param list<FiscalDocumentTax> $taxes */
    public function __construct(
        public readonly string $key,
        public readonly string $model,
        public readonly string $direction,
        public readonly string $status,
        public readonly string $number,
        public readonly int $issuedAt,
        public readonly string $competence,
        public readonly string $issuerTaxId,
        public readonly ?string $counterpartyTaxId,
        public readonly int $totalMinor,
        public readonly string $currency,
        public readonly array $taxes = [],
        public readonly ?int $invoiceId = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_document_key');
        }
        if (preg_match(self::MODEL_PATTERN, $model) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_document_model');
        }
        if (!in_array($direction, self::DIRECTIONS, true) || !in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('invalid_fiscal_document_state');
        }
        if ($number === '' || strlen($number) > 64 || preg_match('/^[\P{C}]+$/u', $number) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_document_number');
        }
        if ($issuedAt <= 0) {
            throw new InvalidArgumentException('invalid_fiscal_document_issued_at');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $competence);
        if ($date === false || $date->format('Y-m-d') !== $competence) {
            throw new InvalidArgumentException('invalid_fiscal_document_competence');
        }
        if (preg_match(self::TAX_ID_PATTERN, $issuerTaxId) !== 1
            || ($counterpartyTaxId !== null && preg_match(self::TAX_ID_PATTERN, $counterpartyTaxId) !== 1)) {
            throw new InvalidArgumentException('invalid_fiscal_document_tax_id');
        }
        if ($totalMinor < 0 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_document_total');
        }
        if (!array_is_list($taxes) || count($taxes) > self::MAX_TAXES) {
            throw new InvalidArgumentException('invalid_fiscal_document_taxes');
        }
        foreach ($taxes as $tax) {
            if (!$tax instanceof FiscalDocumentTax) {
                throw new InvalidArgumentException('invalid_fiscal_document_taxes');
            }
        }
        if ($invoiceId !== null && $invoiceId <= 0) {
            throw new InvalidArgumentException('invalid_fiscal_document_invoice');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array {
        return [
            'key' => $this->key,
            'model' => $this->model,
            'direction' => $this->direction,
            'status' => $this->status,
            'number' => $this->number,
            'issuedAt' => $this->issuedAt,
            'competence' => $this->competence,
            'issuerTaxId' => $this->issuerTaxId,
            'counterpartyTaxId' => $this->counterpartyTaxId,
            'totalMinor' => $this->totalMinor,
            'currency' => $this->currency,
            'invoiceId' => $this->invoiceId,
            'taxes' => array_map(static fn (FiscalDocumentTax $tax): array => $tax->toArray(), $this->taxes),
        ];
    }
}
