<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\OriginIdentityService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OriginIdentityServiceTest extends TestCase {
    public function testNormalizesIdentifiersAndPreservesSourceValues(): void {
        self::assertSame(
            ['sourceNamespace' => 'erp.synthetic', 'sourceCompany' => 'Co-01',
                'resource' => 'bill', 'sourceRecordId' => 'AbC/123'],
            OriginIdentityService::normalize(' ERP.Synthetic ', ' Co-01 ', ' BILL ', ' AbC/123 '));
    }

    /** @return iterable<string,array{0:string,1:array{0:string,1:string,2:string,3:string}}> */
    public static function invalidKeys(): iterable {
        yield 'empty namespace' => ['invalid_origin_namespace', ['', 'c', 'bill', 'r']];
        yield 'namespace charset' => ['invalid_origin_namespace', ['a b', 'c', 'bill', 'r']];
        yield 'namespace too long' => ['invalid_origin_namespace', [str_repeat('a', 65), 'c', 'bill', 'r']];
        yield 'empty company' => ['invalid_origin_company', ['ns', '', 'bill', 'r']];
        yield 'company control char' => ['invalid_origin_company', ['ns', "c\n1", 'bill', 'r']];
        yield 'resource digit first' => ['invalid_origin_resource', ['ns', 'c', '1bill', 'r']];
        yield 'empty record' => ['invalid_origin_record', ['ns', 'c', 'bill', '   ']];
        yield 'record too long' => ['invalid_origin_record', ['ns', 'c', 'bill', str_repeat('9', 129)]];
        yield 'record trailing newline' => ['invalid_origin_record', ['ns', 'c', 'bill', "9\n9"]];
    }

    /** @param array{0:string,1:string,2:string,3:string} $key */
    #[DataProvider('invalidKeys')]
    public function testRejectsInvalidKeys(string $code, array $key): void {
        try {
            OriginIdentityService::normalize(...$key);
            self::fail('Expected DomainException ' . $code);
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    public function testDistinctSourcesProduceDistinctKeys(): void {
        $a = OriginIdentityService::normalize('erp', 'company-a', 'bill', '100');
        self::assertNotSame($a, OriginIdentityService::normalize('erp', 'company-b', 'bill', '100'));
        self::assertNotSame($a, OriginIdentityService::normalize('erp2', 'company-a', 'bill', '100'));
        self::assertNotSame($a, OriginIdentityService::normalize('erp', 'company-a', 'invoice', '100'));
        self::assertSame($a, OriginIdentityService::normalize('ERP', 'company-a', 'BILL', '100'));
    }

    public function testSalesInvoiceIdentityIsDistinctFromTheSameRecordIdOfAPurchaseBill(): void {
        $sale = OriginIdentityService::normalize('Generic', 'co-1', ' Invoice ', '77');
        self::assertSame(['sourceNamespace' => 'generic', 'sourceCompany' => 'co-1',
            'resource' => 'invoice', 'sourceRecordId' => '77'], $sale);
        self::assertNotSame($sale, OriginIdentityService::normalize('generic', 'co-1', 'bill', '77'));
    }
}
