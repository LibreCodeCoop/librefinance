<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\PublicAPI\FiscalDocument;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read-only access to the fiscal documents of registered sources, for
 * reports and statutory accounting apps. Needs reports.read.
 *
 * Core validates what a source returns (order, range, page size, types) and
 * never trusts it blindly: a misbehaving source fails closed.
 */
class FiscalDocumentService {
    public const PAGE_SIZE = 200;
    public const MAX_RANGE_DAYS = 366;
    private const CAPABILITY = 'reports.read';
    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/D';

    public function __construct(
        private AccessService $access,
        private FiscalDocumentSourceRegistry $sources,
        private LoggerInterface $logger,
    ) {}

    /** @return list<array{id:string,label:string,appId:string}> */
    public function sources(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
        $result = [];
        foreach ($this->sources->all() as $source) {
            $result[] = ['id' => $source->id(), 'label' => $source->label(), 'appId' => $source->appId()];
        }
        return $result;
    }

    /** @return array{source:string,from:string,to:string,documents:list<array<string,mixed>>,nextAfterKey:?string} */
    public function documents(int $spaceId, string $sourceId, string $from, string $to, string $afterKey = ''): array {
        $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
        self::assertRange($from, $to);
        if ($afterKey !== '' && preg_match(self::KEY_PATTERN, $afterKey) !== 1) {
            throw new DomainException('invalid_cursor');
        }
        $source = $this->sources->get($sourceId);
        if ($source === null) {
            throw new DomainException('fiscal_source_not_found');
        }
        try {
            $page = $source->documents($spaceId, $from, $to, $afterKey, self::PAGE_SIZE + 1);
        } catch (Throwable $e) {
            $this->logger->warning('Fiscal document source failed', ['app' => 'librefinance', 'source' => $sourceId, 'exception' => $e]);
            throw new DomainException('fiscal_source_unavailable');
        }
        self::assertPage($page, $from, $to, $afterKey);
        $next = null;
        if (count($page) > self::PAGE_SIZE) {
            $page = array_slice($page, 0, self::PAGE_SIZE);
            $next = $page[self::PAGE_SIZE - 1]->key;
        }
        return [
            'source' => $sourceId,
            'from' => $from,
            'to' => $to,
            'documents' => array_map(static fn (FiscalDocument $d): array => $d->toArray(), $page),
            'nextAfterKey' => $next,
        ];
    }

    public static function assertRange(string $from, string $to): void {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to) {
            throw new DomainException('invalid_date');
        }
        if ($end < $start || (int)$start->diff($end)->days >= self::MAX_RANGE_DAYS) {
            throw new DomainException('invalid_fiscal_document_range');
        }
    }

    /**
     * A source page must be a list of FiscalDocument, keys strictly ascending
     * and after the cursor, competences inside the range, at most one more
     * than a page.
     *
     * @param mixed $page
     */
    public static function assertPage(mixed $page, string $from, string $to, string $afterKey): void {
        if (!is_array($page) || !array_is_list($page) || count($page) > self::PAGE_SIZE + 1) {
            throw new DomainException('fiscal_source_invalid');
        }
        $previous = $afterKey;
        foreach ($page as $document) {
            if (!$document instanceof FiscalDocument
                || ($previous !== '' && strcmp($document->key, $previous) <= 0)
                || $document->competence < $from || $document->competence > $to) {
                throw new DomainException('fiscal_source_invalid');
            }
            $previous = $document->key;
        }
    }
}
