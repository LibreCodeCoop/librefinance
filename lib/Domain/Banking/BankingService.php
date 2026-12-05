<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\SaasPolicyRuntimeGate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

final class BankingService {
    private const MODULE = 'librefinance_banking';
    private const MAX_MINOR = 9000000000000;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private SaasPolicyRuntimeGate $policies,
        private StatementIdentifierEquivalence $identifiers,
        private AccountReferenceGuard $accountGuard,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $bankAccountId = 0, string $status = 'all',
        int $afterId = 0, string $from = '', string $through = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (!in_array($status, ['all', 'pending', 'matched'], true)) {
            throw new DomainException('invalid_status');
        }
        foreach ([$from, $through] as $date) {
            if ($date === '') {
                continue;
            }
            if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
                throw new DomainException('invalid_date');
            }
            self::date($date);
        }
        if ($from !== '' && $through !== '' && $from > $through) {
            throw new DomainException('invalid_period');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'bank_account_id', 'external_id', 'booking_date', 'amount_minor',
            'description', 'status', 'matched_journal_id')
            ->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(51);
        if ($bankAccountId > 0) {
            $q->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        }
        if ($status !== 'all') {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        if ($from !== '') {
            $q->andWhere($q->expr()->gte('booking_date', $q->createNamedParameter($from)));
        }
        if ($through !== '') {
            $q->andWhere($q->expr()->lte('booking_date', $q->createNamedParameter($through)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['bank_account_id'] = (int)$row['bank_account_id'];
            $row['amount_minor'] = (int)$row['amount_minor'];
            $row['matched_journal_id'] = $row['matched_journal_id'] === null ? null : (int)$row['matched_journal_id'];
        }
        unset($row);
        return ['transactions' => $rows, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Authorize before processing even malformed or unsupported input. Return
     * the current effective policy projection for the preview fingerprint.
     *
     * @return array<string,mixed>
     */
    private function importContext(int $spaceId, int $bankAccountId, string $format): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.import_statement');
        $enabled = $this->policies->workspace($spaceId, 'imports.enabled');
        $formats = $this->policies->workspace($spaceId, 'banking.allowedImportFormats');
        if ($enabled['effectiveValue'] !== true
            || (in_array($format, ['csv', 'ofx'], true)
                && !in_array($format, $formats['effectiveValue'], true))) {
            throw new DomainException('module_disabled');
        }
        return [
            'currency' => $this->finance->requireBankAccount($spaceId, self::MODULE, $bankAccountId),
            'importsPolicy' => $enabled,
            'formatsPolicy' => $formats,
        ];
    }

    /** @return array<string,mixed> */
    private static function parseStatement(string $csv, string $format, string $ofx, string $currency): array {
        // The account currency's stored precision is authoritative; an
        // unsupported currency is rejected rather than assumed to be base-100.
        $precision = $format === 'csv' || $format === 'ofx'
            ? CurrencyMetadata::precision($currency) : 2;
        if ($format === 'csv') {
            if (strlen($csv) < 1 || strlen($csv) > 262144 || !mb_check_encoding($csv, 'UTF-8')
                || $ofx !== '') {
                throw new DomainException('invalid_csv');
            }
            $statement = ['rows' => self::parse($csv, $precision)];
        } elseif ($format === 'ofx') {
            if ($csv !== '') {
                throw new DomainException('invalid_ofx');
            }
            $statement = OfxStatementParser::parse($ofx, $precision, $currency);
            if ($statement['currency'] !== null && $statement['currency'] !== $currency) {
                throw new DomainException('bank_import_currency_mismatch');
            }
        } else {
            throw new DomainException('unsupported_bank_import_format');
        }
        if ($statement['rows'] === []) {
            throw new DomainException('empty_import');
        }
        return $statement;
    }

    /**
     * Match using the database's actual equality rule, including a legacy
     * case-insensitive collation. Do not normalize opaque bank identifiers.
     * Bounded batches keep both lookup work and the number of SQL parameters
     * independent of the size of the existing statement.
     *
     * @return array<string,array<string,mixed>>
     */
    private function existingStatementRows(int $spaceId, int $bankAccountId, array $rows, bool $locked): array {
        $existing = [];
        foreach (array_chunk(array_column($rows, 'id'), 100) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'amount_minor', 'booking_date', 'description')
                ->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            // Use the column's own collation for each requested spelling.
            // One stored row may match several requested IDs.
            foreach ($ids as $index => $id) {
                $parameter = $q->createNamedParameter($id);
                $q->selectAlias($q->createFunction('CASE WHEN external_id = ' . $parameter
                    . ' THEN 1 ELSE 0 END'), 'matches_' . $index);
            }
            // Confirmation must observe current rows under MariaDB
            // repeatable-read while the account reservation serializes writers.
            if ($locked && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $current = [
                    'id' => (int)$row['id'],
                    'amount_minor' => (int)$row['amount_minor'],
                    'booking_date' => (string)$row['booking_date'],
                    'description' => (string)$row['description'],
                ];
                foreach ($ids as $index => $id) {
                    if ((int)$row['matches_' . $index] === 1) {
                        $existing[$id] = $current;
                    }
                }
            }
        }
        return $existing;
    }

    /** @return array<string,mixed> */
    private function inspectStatement(int $spaceId, int $bankAccountId, string $format,
        array $context, array $statement, string $fileHash, bool $locked = false): array {
        $rows = $statement['rows'];
        $existing = $this->existingStatementRows($spaceId, $bankAccountId, $rows, $locked);
        $groups = $this->identifiers->representatives(array_column($rows, 'id'));
        $newByGroup = [];
        $counts = ['new' => 0, 'replayed' => 0, 'conflicting' => 0];
        $diagnostics = [];
        $state = [];
        foreach ($rows as $index => $row) {
            $group = $groups[$index];
            $current = $existing[$row['id']] ?? $newByGroup[$group] ?? null;
            if ($current === null) {
                // A later equivalent ID must replay or conflict with this
                // prospective insert, including across lookup batch boundaries.
                $newByGroup[$group] = [
                    'id' => null, 'amount_minor' => $row['amount_minor'],
                    'booking_date' => $row['date'], 'description' => $row['description'],
                ];
            }
            $classification = $current === null ? 'new' : (
                $current['amount_minor'] === $row['amount_minor']
                && $current['booking_date'] === $row['date']
                && $current['description'] === $row['description'] ? 'replayed' : 'conflicting');
            ++$counts[$classification];
            $diagnostics[] = [
                'row' => $index + 1,
                'externalId' => $row['id'],
                'date' => $row['date'],
                'amountMinor' => $row['amount_minor'],
                'description' => $row['description'],
                'classification' => $classification,
            ];
            $state[] = $current;
        }
        $ready = $counts['conflicting'] === 0;
        return [
            'contractVersion' => 1,
            'bankAccountId' => $bankAccountId,
            'format' => $format,
            'currency' => $context['currency'],
            'currencyPrecision' => CurrencyMetadata::precision($context['currency']),
            'counts' => $counts,
            'rows' => $diagnostics,
            'fileError' => null,
            'ready' => $ready,
            'previewHash' => $ready ? hash('sha256', json_encode([
                'version' => 1, 'actor' => $this->uid(), 'spaceId' => $spaceId,
                'bankAccountId' => $bankAccountId, 'format' => $format,
                'context' => $context, 'statement' => $statement,
                'fileHash' => $fileHash, 'existing' => $state,
            ], JSON_THROW_ON_ERROR)) : null,
            'postingCreated' => false,
        ];
    }

    /** Strict all-or-nothing parser; invalid files never produce partial rows. */
    public function previewImport(int $spaceId, int $bankAccountId, string $csv,
        string $format = 'csv', string $ofx = ''): array {
        $context = $this->importContext($spaceId, $bankAccountId, $format);
        try {
            $statement = self::parseStatement($csv, $format, $ofx, $context['currency']);
        } catch (DomainException $e) {
            // A failed strict parser has no reliable complete row count.
            $reason = $e->getMessage();
            return [
                'contractVersion' => 1, 'bankAccountId' => $bankAccountId,
                'format' => $format, 'currency' => $context['currency'],
                'currencyPrecision' => CurrencyMetadata::supported()[$context['currency']] ?? null,
                'counts' => null, 'rows' => [], 'ready' => false, 'previewHash' => null,
                'fileError' => ['classification' => in_array($reason, [
                    'unsupported_bank_import_format', 'bank_import_currency_mismatch', 'invalid_ofx_currency',
                    'unsupported_currency',
                ], true) ? 'unsupported' : 'malformed', 'code' => $reason,
                    'row' => $e instanceof StatementParseException ? $e->row : null],
                'postingCreated' => false,
            ];
        }
        return $this->inspectStatement($spaceId, $bankAccountId, $format, $context, $statement,
            hash('sha256', $format === 'ofx' ? $ofx : $csv));
    }

    /** @return array<string,mixed> */
    public function import(int $spaceId, int $bankAccountId, string $csv,
        string $format = 'csv', string $ofx = '', ?string $previewHash = null): array {
        // Preserve the legacy immediate API while requiring a supplied
        // fingerprint to match the current authoritative preview.
        $initialContext = $this->importContext($spaceId, $bankAccountId, $format);
        if ($previewHash !== null && !preg_match('/^[0-9a-f]{64}$/D', $previewHash)) {
            throw new DomainException('bank_import_preview_changed');
        }
        // Pure file validation needs no write reservation. Recheck authority
        // and currency under the reservation before inspecting or writing rows.
        $statement = self::parseStatement($csv, $format, $ofx, $initialContext['currency']);
        $created = 0;
        $skipped = 0;
        $this->db->beginTransaction();
        try {
            // importContext already authorized this exact space and account
            // before the transaction. Reserve it BEFORE any consistent read:
            // a capability check here could establish an old InnoDB snapshot
            // while we wait for a concurrent account writer. The guard uses
            // a scoped UPDATE and a current locking read. Reauthorize only
            // after the reservation, before inspecting evidence or writing.
            $reservedCurrency = $this->accountGuard->reserve($spaceId, $bankAccountId, true);
            $context = $this->importContext($spaceId, $bankAccountId, $format);
            $currency = $context['currency'];
            if ($reservedCurrency !== $currency || $initialContext['currency'] !== $currency) {
                throw new DomainException('bank_import_preview_changed');
            }
            $review = $this->inspectStatement($spaceId, $bankAccountId, $format, $context, $statement,
                hash('sha256', $format === 'ofx' ? $ofx : $csv), true);
            if ($previewHash !== null && (!$review['ready']
                || !hash_equals($review['previewHash'], $previewHash))) {
                throw new DomainException('bank_import_preview_changed');
            }
            if (!$review['ready']) {
                throw new DomainException('bank_import_conflict');
            }
            foreach ($statement['rows'] as $index => $row) {
                if ($review['rows'][$index]['classification'] === 'replayed') {
                    ++$skipped;
                    continue;
                }
                $this->insert('lfb_transactions', [
                    'space_id' => $spaceId, 'bank_account_id' => $bankAccountId,
                    'external_id' => $row['id'], 'booking_date' => $row['date'],
                    'amount_minor' => $row['amount_minor'], 'description' => $row['description'],
                    'status' => 'pending', 'matched_journal_id' => null,
                    'created_by' => $this->uid(), 'created_at' => time(),
                ]);
                $id = (int)$this->db->lastInsertId('*PREFIX*lfb_transactions');
                $this->audit($spaceId, $id, 'bank_transaction.imported');
                ++$created;
            }
            $this->db->commit();
            return ['imported' => $created, 'skipped' => $skipped, 'currency' => $currency];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('bank_import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function match(int $spaceId, int $transactionId, int $journalId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.reconcile');
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'bank_account_id', 'amount_minor', 'status')
                ->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
            $transaction = $q->executeQuery()->fetchAssociative();
            if (!$transaction) {
                throw new DomainException('bank_transaction_not_found');
            }
            if ($transaction['status'] !== 'pending') {
                throw new DomainException('bank_transaction_matched');
            }
            if ($journalId < 1) {
                throw new DomainException('journal_posting_not_found');
            }
            $this->finance->journalContainsBankPosting(
                $spaceId, self::MODULE, (int)$transaction['bank_account_id'],
                $journalId, (int)$transaction['amount_minor'],
            );
            $this->finance->claimJournal($spaceId, self::MODULE, $journalId,
                'bank:' . $transactionId);
            $q = $this->db->getQueryBuilder();
            $count = $q->update('lfb_transactions')
                ->set('status', $q->createNamedParameter('matched'))
                ->set('matched_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->executeStatement();
            if ($count !== 1) {
                throw new DomainException('bank_transaction_matched');
            }
            $this->audit($spaceId, $transactionId, 'bank_transaction.matched');
            $this->db->commit();
            return ['id' => $transactionId, 'status' => 'matched', 'journalId' => $journalId];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('journal_already_matched', previous: $e);
            }
            throw $e;
        }
    }

    /** @return array<int,array{id:string,date:string,amount_minor:int,description:string}> */
    private static function parse(string $csv, int $precision = 2): array {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new DomainException('invalid_csv');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $header = fgetcsv($stream, 0, ',', '"', '\\');
            if (!is_array($header)) {
                throw new DomainException('invalid_csv_header');
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            $rawHeader = preg_replace('/^\xEF\xBB\xBF/', '', substr($csv, 0, (int)ftell($stream)));
            if ($header !== ['id', 'date', 'amount', 'description'] || self::malformedQuotedField($rawHeader)) {
                throw new DomainException('invalid_csv_header');
            }
            $rows = [];
            $ids = [];
            $start = ftell($stream);
            while (($record = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
                $end = ftell($stream);
                $raw = substr($csv, (int)$start, (int)$end - (int)$start);
                $start = $end;
                if ($record === [null]) {
                    continue;
                }
                try {
                    if (self::malformedQuotedField($raw)) {
                        throw new DomainException('invalid_csv_row');
                    }
                    if (count($rows) >= 500 || count($record) !== 4) {
                        throw new DomainException('invalid_csv_row');
                    }
                    [$id, $date, $amount, $description] = $record;
                    $id = trim($id);
                    $description = trim($description);
                    self::date($date);
                    if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $id)
                        || $description === '' || mb_strlen($description) > 255
                        || str_contains($description, "\0")
                        || isset($ids[$id])) {
                        throw new DomainException('invalid_csv_row');
                    }
                    $minor = self::minor($amount, $precision);
                    $ids[$id] = true;
                    $rows[] = ['id' => $id, 'date' => $date, 'amount_minor' => $minor, 'description' => $description];
                } catch (DomainException $e) {
                    throw new StatementParseException($e, count($rows) + 1);
                }
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Reject unterminated quoted fields and non-whitespace after a closing
     * quote. Preserve the doubled quotes, escapes and multiline fields
     * supported by fgetcsv.
     */
    private static function malformedQuotedField(string $raw): bool {
        $inQuote = false;
        $afterQuote = false;
        $fieldStart = true;
        $length = strlen($raw);
        for ($i = 0; $i < $length; ++$i) {
            $char = $raw[$i];
            if ($inQuote) {
                if ($char === '\\' && $i + 1 < $length) {
                    ++$i;
                } elseif ($char === '"') {
                    if ($i + 1 < $length && $raw[$i + 1] === '"') {
                        ++$i;
                    } else {
                        $inQuote = false;
                        $afterQuote = true;
                    }
                }
                continue;
            }
            $whitespace = str_contains(" \t\n\v\f\r", $char);
            if ($afterQuote) {
                if ($char === ',') {
                    $afterQuote = false;
                    $fieldStart = true;
                } elseif (!$whitespace) {
                    return true;
                }
                continue;
            }
            if ($char === '"' && $fieldStart) {
                $inQuote = true;
                $fieldStart = false;
            } elseif ($char === ',') {
                $fieldStart = true;
            } elseif (!$whitespace) {
                // fgetcsv skips isspace() bytes before an opening quote.
                $fieldStart = false;
            }
        }
        return $inQuote;
    }

    private static function minor(string $amount, int $precision = 2): int {
        $fraction = $precision > 0 ? '(?:\.(\d{1,' . $precision . '}))?' : '';
        if (!preg_match('/^(-?)(\d{1,13})' . $fraction . '$/', trim($amount), $match)) {
            throw new DomainException('invalid_csv_amount');
        }
        $minor = (int)$match[2] * (10 ** $precision)
            + (int)str_pad($match[3] ?? '', $precision, '0');
        if ($match[1] === '-') {
            $minor = -$minor;
        }
        if ($minor === 0 || abs($minor) > self::MAX_MINOR) {
            throw new DomainException('invalid_csv_amount');
        }
        return $minor;
    }

    private static function date(string $value): void {
        if (str_contains($value, "\0")) {
            throw new DomainException('invalid_date');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    /** @param array<string,string|int|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function audit(int $spaceId, int $transactionId, string $action): void {
        $this->insert('lfb_audit', [
            'space_id' => $spaceId, 'transaction_id' => $transactionId,
            'actor_uid' => $this->uid(), 'action' => $action, 'occurred_at' => time(),
        ]);
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
