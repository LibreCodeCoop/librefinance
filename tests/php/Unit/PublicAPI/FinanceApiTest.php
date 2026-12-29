<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

class FinanceApiTest extends TestCase {
    /** A FinanceApi whose capability gate is open; no collaborator is ever reached by the date guard. */
    private function api(): FinanceApi {
        $api = new class() extends FinanceApi {
            public function __construct() {}

            public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {}
        };
        return (new ReflectionClass($api))->newInstanceWithoutConstructor();
    }

    /** @return array<string,array{string}> */
    public static function impossibleDates(): array {
        return [
            'month and day out of range' => ['2026-99-99'],
            'february 30th' => ['2026-02-30'],
            'month 13' => ['2026-13-01'],
            'non leap day' => ['2025-02-29'],
            'zero year' => ['0000-01-01'],
            'bad shape' => ['2026-2-28'],
            'empty' => [''],
        ];
    }

    #[DataProvider('impossibleDates')]
    public function testBankClosingBalanceRejectsImpossibleCalendarDates(string $date): void {
        try {
            $this->api()->bankClosingBalance(1, $date);
            self::fail('invalid date accepted');
        } catch (DomainException $e) {
            self::assertSame('invalid_date', $e->getMessage());
        }
    }

    public function testSplitTotalIsExactWhenAnIntermediateSumExceedsInt64ButTheFinalTotalFits(): void {
        $base = 4294967296;
        $amount = 9000000000000;
        $n = 1024820;
        // Positive postings followed by an equal negative one: quotient/remainder sums stay small.
        $hi = ($n * intdiv($amount, $base)) - intdiv($amount, $base);
        $lo = ($n * ($amount % $base)) - ($amount % $base);
        self::assertSame((string)(($n - 1) * $amount), FinanceApi::combineSplitTotal($hi, $lo));
        self::assertSame('0', FinanceApi::combineSplitTotal(0, 0));
        self::assertSame('-1', FinanceApi::combineSplitTotal(0, -1));
        self::assertSame('-1', FinanceApi::combineSplitTotal(-1, $base - 1));
        self::assertSame('9223372036854775807', FinanceApi::combineSplitTotal(2147483647, $base - 1));
        self::assertSame('-9223372036854775808', FinanceApi::combineSplitTotal(-2147483648, 0));
    }

    public function testSplitTotalBeyondInt64IsUnverified(): void {
        self::assertNull(FinanceApi::combineSplitTotal(2147483648, 0));
        self::assertNull(FinanceApi::combineSplitTotal(-2147483648, -1));
        self::assertNull(FinanceApi::combineSplitTotal(PHP_INT_MAX, 4294967296));
    }

    public function testImportContactProfileIsAnOptionalTrailingArgumentForOlderCallers(): void {
        $parameters = (new \ReflectionMethod(FinanceApi::class, 'importContact'))->getParameters();
        self::assertSame(['spaceId', 'moduleId', 'name', 'kind', 'email', 'taxId', 'profile', 'active'],
            array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $parameters));
        // Older six- and seven-argument callers still import active contacts.
        $profile = $parameters[6];
        self::assertTrue($profile->isOptional());
        self::assertSame([], $profile->getDefaultValue());
        self::assertSame('array', (string)$profile->getType());
        $active = $parameters[7];
        self::assertTrue($active->isOptional());
        self::assertTrue($active->getDefaultValue());
        self::assertSame('bool', (string)$active->getType());
    }

    public function testCustomFieldImportOperationsAreDeniedBeforeAnyCollaboratorIsReached(): void {
        $api = new class() extends FinanceApi {
            /** @var list<string> */
            public array $asked = [];

            public function __construct() {}

            public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {
                $this->asked[] = $capability;
                throw new DomainException('permission_denied');
            }
        };
        $api = (new ReflectionClass($api))->newInstanceWithoutConstructor();
        $calls = [
            'imports.read' => [
                static fn() => $api->importCustomFieldDefinitions(1, 'librefinance_import', 'contact'),
                static fn() => $api->importCustomFieldValues(1, 'librefinance_import', 'contact', [1]),
                static fn() => $api->importCustomFieldEntities(1, 'librefinance_import', 'contact', [1]),
            ],
            'imports.apply' => [
                static fn() => $api->importCustomField(1, 'librefinance_import', 'region', 'Region', 'text',
                    false, [], 'contact'),
                static fn() => $api->importCustomValue(1, 'librefinance_import', 'contact', 1, 1, 'north'),
            ],
        ];
        foreach ($calls as $capability => $operations) {
            foreach ($operations as $operation) {
                $api->asked = [];
                try {
                    $operation();
                    self::fail('custom-field import operation was not gated');
                } catch (DomainException $e) {
                    self::assertSame('permission_denied', $e->getMessage());
                }
                self::assertSame([$capability], $api->asked);
            }
        }
    }

    public function testBankClosingBalanceAcceptsARealDateAtTheGuard(): void {
        foreach (['2026-02-28', '2024-02-29'] as $date) {
            try {
                $this->api()->bankClosingBalance(1, $date);
            } catch (Throwable $e) {
                // Past the guard the uninitialised collaborators fail; only invalid_date would be a regression.
                self::assertNotSame('invalid_date', $e->getMessage(), $date);
            }
        }
        self::assertTrue(true);
    }

    /** Legacy extension callers pass no evidence: the new trailing parameter must stay optional and empty. */
    public function testHistoricalImportsTakeOptionalSourceEvidenceLastAndLegacyCallersStayValid(): void {
        foreach (['importBill', 'importSalesInvoice'] as $method) {
            $parameters = (new \ReflectionMethod(FinanceApi::class, $method))->getParameters();
            // The optional category classification comes last; legacy callers omit both.
            $last = end($parameters);
            self::assertSame('categoryId', $last->getName());
            self::assertTrue($last->isOptional());
            self::assertNull($last->getDefaultValue());
            $evidence = $parameters[count($parameters) - 2];
            self::assertSame('sourceEvidence', $evidence->getName());
            self::assertTrue($evidence->isOptional());
            self::assertSame([], $evidence->getDefaultValue());
            self::assertSame('paidMinor', $parameters[count($parameters) - 3]->getName());
            self::assertFalse($parameters[count($parameters) - 3]->isOptional());
        }
    }

    /** Module financial reads ask every listed read capability before any collaborator is reached. */
    public function testModuleFinancialReadsAreGatedBeforeAnyCollaboratorIsReached(): void {
        $api = new class() extends FinanceApi {
            /** @var list<string> */
            public array $asked = [];

            public function __construct() {}

            public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {
                $this->asked[] = $capability;
            }
        };
        $api = (new ReflectionClass($api))->newInstanceWithoutConstructor();
        $cases = [
            [['ledger.read', 'invoice.read'], static fn() => $api->cashEvents(1, 'm', '2026-01-01', '2025-12-31')],
            [['invoice.read'], static fn() => $api->documents(1, 'm', [], 'invoice', '2026-02-01', '2026-01-01')],
            [['invoice.read', 'obligations.read'], static fn() => $api->documents(1, 'm', [], null, '2026-02-01', '2026-01-01')],
            [['invoice.read', 'obligations.read'], static fn() => $api->documents(1, 'm', [], 'bill', '2026-02-01', '2026-01-01')],
            [['categories.read'], static fn() => $api->categoryTree(1, 'm', -1)],
            [['invoice.read'], static fn() => $api->taxRules(1, 'm', -1)],
            [['reports.read'], static fn() => $api->fiscalDocuments(1, 'm', 'nfse', '2026-02-30', '2026-03-01')],
            [['contacts.read'], static fn() => $api->contactsByIds(1, 'm', [0])],
            [['contacts.read'], static fn() => $api->contactsByTaxIds(1, 'm', ['12.345'])],
            [['custom_fields.read', 'invoice.read'], static fn() => $api->customFieldValues(1, 'm', 'invoice', [0], ['k1'])],
            [['custom_fields.read', 'invoice.read', 'obligations.read'], static fn() => $api->customFieldValues(1, 'm', 'bill', [0], ['k1'])],
            [['custom_fields.read', 'ledger.read'], static fn() => $api->customFieldValues(1, 'm', 'journal', [0], ['k1'])],
            // Module bill writes need invoice.issue (manager) on the calling module before anything else.
            [['invoice.issue'], static fn() => $api->createModuleBills(1, 'm', 'short', [])],
            [['invoice.issue'], static fn() => $api->voidModuleBills(1, 'm', 'run 2026-03', 'superseded')],
            // Module journals need ledger.post and ledger.reverse (manager) on the calling module first.
            [['ledger.post', 'ledger.reverse'], static fn() => $api->postModuleJournals(1, 'm', 'short', [])],
            [['ledger.post', 'ledger.reverse'], static fn() => $api->voidModuleJournals(1, 'm', 'run 2026-03', 'superseded')],
        ];
        foreach ($cases as [$expected, $call]) {
            $api->asked = [];
            try {
                $call();
                self::fail('invalid request accepted');
            } catch (DomainException) {
            }
            self::assertSame($expected, $api->asked);
        }
    }

    /** @return array<string,array{\Closure(FinanceApi):mixed,string}> */
    public static function invalidModuleReads(): array {
        return [
            'reversed period' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-02-01', '2026-01-31'), 'invalid_period'],
            'impossible date' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-02-30', '2026-03-01'), 'invalid_date'],
            'zero limit' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-01-01', '2026-01-31', null, 0), 'invalid_limit'],
            'limit above maximum' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-01-01', '2026-01-31', null, 201), 'invalid_limit'],
            'malformed cursor' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-01-01', '2026-01-31', 'not a cursor'), 'invalid_cursor'],
            'empty cursor' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-01-01', '2026-01-31', ''), 'invalid_cursor'],
            'json that is not a cursor' => [static fn(FinanceApi $a) => $a->cashEvents(1, 'm', '2026-01-01', '2026-01-31',
                rtrim(strtr(base64_encode('{"v":1,"s":9,"id":1}'), '+/', '-_'), '=')), 'invalid_cursor'],
            'unknown kind' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [], 'quote'), 'invalid_invoice_kind'],
            'unknown status' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [], 'invoice', null, null, ['removed']), 'invalid_invoice_status'],
            'empty status list' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [], 'invoice', null, null, []), 'invalid_invoice_status'],
            'reversed due window' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [], 'invoice', '2026-02-01', '2026-01-01'), 'invalid_period'],
            'negative afterId' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [], 'invoice', null, null, null, -1), 'invalid_cursor'],
            'non-positive document id' => [static fn(FinanceApi $a) => $a->documents(1, 'm', [0], 'invoice'), 'invalid_document_id'],
            'too many document ids' => [static fn(FinanceApi $a) => $a->documents(1, 'm', range(1, 501), 'invoice'), 'too_many_ids'],
            'negative category cursor' => [static fn(FinanceApi $a) => $a->categoryTree(1, 'm', -1), 'invalid_cursor'],
            'negative tax rule cursor' => [static fn(FinanceApi $a) => $a->taxRules(1, 'm', -1), 'invalid_cursor'],
            'impossible fiscal document date' => [static fn(FinanceApi $a) => $a->fiscalDocuments(1, 'm', 'nfse', '2026-02-30', '2026-03-01'), 'invalid_date'],
            'reversed fiscal document range' => [static fn(FinanceApi $a) => $a->fiscalDocuments(1, 'm', 'nfse', '2026-03-01', '2026-02-01'), 'invalid_fiscal_document_range'],
            'non-positive contact id' => [static fn(FinanceApi $a) => $a->contactsByIds(1, 'm', [-3]), 'invalid_contact_id'],
            'too many contact ids' => [static fn(FinanceApi $a) => $a->contactsByIds(1, 'm', range(1, 501)), 'too_many_ids'],
            'custom fields of an unsupported kind' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'company', [1], ['k1']), 'invalid_entity_kind'],
            'non-positive custom field entity id' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'invoice', [0], ['k1']), 'invalid_entity_id'],
            'string custom field entity id' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'invoice', ['1'], ['k1']), 'invalid_entity_id'],
            'too many custom field entity ids' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'bill', range(1, 501), ['k1']), 'too_many_ids'],
            'invalid custom field key' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'journal', [1], ['Bad Key']), 'invalid_custom_field_key'],
            'too many custom field keys' => [static fn(FinanceApi $a) => $a->customFieldValues(1, 'm', 'journal', [1],
                array_map(static fn(int $i): string => 'k' . $i, range(1, 31))), 'too_many_keys'],
            'formatted tax id' => [static fn(FinanceApi $a) => $a->contactsByTaxIds(1, 'm', ['12.345.678/0001-90']), 'invalid_tax_id'],
            'empty tax id' => [static fn(FinanceApi $a) => $a->contactsByTaxIds(1, 'm', ['']), 'invalid_tax_id'],
            'lower-case tax id' => [static fn(FinanceApi $a) => $a->contactsByTaxIds(1, 'm', ['12abc34']), 'invalid_tax_id'],
            'too many tax ids' => [static fn(FinanceApi $a) => $a->contactsByTaxIds(1, 'm',
                array_map('strval', range(1, 501))), 'too_many_ids'],
        ];
    }

    /** @param \Closure(FinanceApi):mixed $call */
    #[DataProvider('invalidModuleReads')]
    public function testModuleFinancialReadsRejectInvalidRequestsBeforeAnyQuery(\Closure $call, string $code): void {
        try {
            $call($this->api());
            self::fail('invalid request accepted');
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    /** Nothing to read answers empty without a query (no collaborator is reached). */
    public function testEmptyCustomFieldAndTaxIdReadsAnswerEmpty(): void {
        $api = $this->api();
        self::assertSame([], $api->customFieldValues(1, 'm', 'invoice', [], ['k1']));
        self::assertSame([], $api->customFieldValues(1, 'm', 'journal', [1, 1], []));
        self::assertSame(['contacts' => []], $api->contactsByTaxIds(1, 'm', []));
    }

    /** An imported payment in another currency is not an event of the book currency: it is skipped. */
    public function testHistoricalPaymentInAnotherCurrencyIsNotABookCurrencyEvent(): void {
        $guard = new \ReflectionMethod(FinanceApi::class, 'isBookCurrency');
        self::assertTrue($guard->invoke(null, 'BRL', 'BRL'));
        foreach (['USD', 'brl', ''] as $currency) {
            self::assertFalse($guard->invoke(null, $currency, 'BRL'), 'currency ' . $currency . ' accepted for a BRL book');
        }
    }

    /** @return array<string,array{string}> */
    public static function reservedJournalKeys(): array {
        return [
            'native opening' => ['opening:2026-01-01'],
            'historical opening' => ['hcop:abc'],
            'historical transfer' => ['hctr:abc'],
            'historical transaction' => ['hctx:abc'],
            'module journal' => ['mj:abc'],
            'module journal upper case' => ['MJ:abc'],
            'upper case' => ['HCTX:abc'],
            'mixed case' => ['Opening:x'],
        ];
    }

    /** A module key with a core-reserved prefix is refused before any collaborator is reached. */
    #[DataProvider('reservedJournalKeys')]
    public function testImportedPaymentJournalRefusesAReservedKeyPrefix(string $key): void {
        try {
            $this->api()->postImportedPaymentJournal(1, 'm', '2026-01-01', 'memo', $key, 1, '4000', 100, true);
            self::fail('reserved key accepted');
        } catch (DomainException $e) {
            self::assertSame('reserved_journal_key', $e->getMessage());
        }
    }

    public function testImportedPaymentJournalAcceptsAnUnreservedKeyAtTheGuard(): void {
        foreach (['neutralpay:abc', 'my-opening:x', 'hct:abc', 'hctx', ''] as $key) {
            try {
                $this->api()->postImportedPaymentJournal(1, 'm', '2026-01-01', 'memo', $key, 1, '4000', 100, true);
            } catch (Throwable $e) {
                // Past the guard the uninitialised collaborators fail; only the guard's code would be a regression.
                self::assertNotSame('reserved_journal_key', $e->getMessage(), $key);
            }
        }
        self::assertTrue(true);
    }

    /** The cursor is opaque, round-trips its position and is bound to its window. */
    public function testCashEventCursorRoundTripsAndIsBoundToItsWindow(): void {
        $encode = new \ReflectionMethod(FinanceApi::class, 'encodeCashCursor');
        $decode = new \ReflectionMethod(FinanceApi::class, 'decodeCashCursor');
        $cursor = $encode->invoke(null, 2, 4294967297, '2026-01-01', '2026-01-31');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $cursor);
        self::assertSame([2, 4294967297], $decode->invoke(null, $cursor, '2026-01-01', '2026-01-31'));
        try {
            $decode->invoke(null, $cursor, '2026-01-01', '2026-02-28');
            self::fail('cursor of another window accepted');
        } catch (DomainException $e) {
            self::assertSame('invalid_cursor', $e->getMessage());
        }
    }

    /** @return array<string,array{callable(FinanceApi):mixed,string}> */
    public static function badModuleFieldRequests(): array {
        return [
            'unknown kind on read' => [static fn(FinanceApi $api) => $api->moduleFieldValues(1, 'librefinance_example', 'origin', 'payment', [1]), 'invalid_entity_kind'],
            'unknown kind on write' => [static fn(FinanceApi $api) => $api->setModuleFieldValues(1, 'librefinance_example', 'origin', 'payment', [1 => 2]), 'invalid_entity_kind'],
            'string id' => [static fn(FinanceApi $api) => $api->moduleFieldValues(1, 'librefinance_example', 'origin', 'bill', ['1']), 'invalid_entity_id'],
            'zero id' => [static fn(FinanceApi $api) => $api->setModuleFieldValues(1, 'librefinance_example', 'origin', 'journal', [0 => 2]), 'invalid_entity_id'],
            'too many ids' => [static fn(FinanceApi $api) => $api->moduleFieldValues(1, 'librefinance_example', 'origin', 'bill_line',
                range(1, FinanceApi::DOCUMENTS_MAX_IDS + 1)), 'too_many_ids'],
        ];
    }

    #[DataProvider('badModuleFieldRequests')]
    public function testModuleFieldRequestsAreValidatedFirst(callable $call, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        $call($this->api());
    }
}
