<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Pure validation and canonical form of a module journal request (FinanceApi::postModuleJournals). It
 * reads and writes nothing: accounts, contacts, periods and permissions are decided by the service inside
 * the write transaction. The request hash is computed over the canonical form, so an exact retry replays
 * and any other payload under the same key is idempotency_conflict.
 */
final class ModuleJournalRequest {
    /** Technical ceilings against malformed or abusive payloads, not business rules. */
    public const MAX_JOURNALS = 200;
    public const MAX_LINES = 50;
    public const REFERENCE_MAX_LENGTH = 80;
    private const MAX_MINOR = 9000000000000;
    /**
     * Prefix of the ledger key of every module journal. FinanceApi reserves it, so no other module write
     * can take it; the ledger key is derived from the module, its key and the journal's position.
     */
    public const JOURNAL_KEY_PREFIX = 'mj:';
    /** Classification of a member attribution of a module journal line (lf_member_equity). */
    public const CLASSIFICATION = 'retained_pending';
    private const JOURNAL_KEYS = ['date', 'description', 'reference', 'lines'];
    private const LINE_KEYS = ['accountId', 'debitMinor', 'creditMinor', 'memberContactId'];
    private const DATE = '/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])\z/';

    public static function assertKey(string $key): void {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $key) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
    }

    /** Ledger key of journal $seq of a module request: `mj:` and 48 hex digits (51 characters). */
    public static function journalKey(string $moduleId, string $key, int $seq): string {
        return self::JOURNAL_KEY_PREFIX . substr(hash('sha256', json_encode(['librefinance.module-journal.v1',
            $moduleId, $key, $seq], JSON_THROW_ON_ERROR)), 0, 48);
    }

    /**
     * @param array<mixed> $journals
     * @return array{journals:list<array{date:string,description:string,reference:?string,
     *     lines:list<array{accountId:int,debitMinor:int,creditMinor:int,memberContactId:?int}>}>,hash:string}
     */
    public static function normalize(array $journals, string $bookCurrency): array {
        if (!array_is_list($journals) || $journals === [] || count($journals) > self::MAX_JOURNALS) {
            throw new DomainException('invalid_module_journals');
        }
        $out = [];
        foreach ($journals as $journal) {
            $out[] = self::journal($journal);
        }
        $hash = hash('sha256', json_encode(['v' => 1, 'currency' => $bookCurrency, 'journals' => $out],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return ['journals' => $out, 'hash' => $hash];
    }

    /**
     * Ledger legs of one canonical journal (debit positive, book currency).
     *
     * @param array{lines:list<array{accountId:int,debitMinor:int,creditMinor:int,memberContactId:?int}>} $journal
     * @return list<array{accountId:int,functionalMinor:int,kind:string}>
     */
    public static function legs(array $journal): array {
        return array_map(static fn(array $l): array => ['accountId' => $l['accountId'],
            'functionalMinor' => $l['debitMinor'] - $l['creditMinor'], 'kind' => 'conversion'], $journal['lines']);
    }

    /** @return array{date:string,description:string,reference:?string,lines:list<array<string,mixed>>} */
    private static function journal(mixed $journal): array {
        if (!is_array($journal) || array_diff(array_keys($journal), self::JOURNAL_KEYS) !== []) {
            throw new DomainException('invalid_module_journals');
        }
        $date = $journal['date'] ?? null;
        if (!is_string($date) || preg_match(self::DATE, $date) !== 1
            || \DateTimeImmutable::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        $description = $journal['description'] ?? null;
        $description = is_string($description) ? trim($description) : '';
        if ($description === '' || mb_strlen($description) > 255 || preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
            throw new DomainException('invalid_memo');
        }
        $reference = $journal['reference'] ?? null;
        if ($reference !== null) {
            $reference = is_string($reference) ? trim($reference) : '';
            if ($reference === '' || mb_strlen($reference) > self::REFERENCE_MAX_LENGTH
                || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
                throw new DomainException('invalid_reference');
            }
        }
        $lines = $journal['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines) || count($lines) < 2 || count($lines) > self::MAX_LINES) {
            throw new DomainException('invalid_journal_legs');
        }
        $out = [];
        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            $line = self::line($line);
            $debits += $line['debitMinor'];
            $credits += $line['creditMinor'];
            if ($debits > self::MAX_MINOR || $credits > self::MAX_MINOR) {
                throw new DomainException('invalid_amount');
            }
            $out[] = $line;
        }
        if ($debits !== $credits) {
            throw new DomainException('unbalanced_journal');
        }
        return ['date' => $date, 'description' => $description, 'reference' => $reference, 'lines' => $out];
    }

    /** @return array{accountId:int,debitMinor:int,creditMinor:int,memberContactId:?int} */
    private static function line(mixed $line): array {
        if (!is_array($line) || array_diff(array_keys($line), self::LINE_KEYS) !== []) {
            throw new DomainException('invalid_journal_legs');
        }
        $account = $line['accountId'] ?? null;
        if (!is_int($account) || $account < 1) {
            throw new DomainException('account_not_found');
        }
        $debit = $line['debitMinor'] ?? null;
        $credit = $line['creditMinor'] ?? null;
        // Exactly one side, a positive integer of minor units.
        if (($debit === null) === ($credit === null)) {
            throw new DomainException('invalid_journal_legs');
        }
        $amount = $debit ?? $credit;
        if (!is_int($amount) || $amount < 1 || $amount > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $member = $line['memberContactId'] ?? null;
        if ($member !== null && (!is_int($member) || $member < 1)) {
            throw new DomainException('contact_not_found');
        }
        return ['accountId' => $account, 'debitMinor' => $debit ?? 0, 'creditMinor' => $credit ?? 0,
            'memberContactId' => $member];
    }
}
