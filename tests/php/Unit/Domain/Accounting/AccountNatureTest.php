<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountNatureTest extends TestCase {
    /** @return array<string, array{string, string}> */
    public static function classes(): array {
        return [
            'asset' => ['asset', 'asset'],
            'liability' => ['liability', 'liability'],
            'equity' => ['equity', 'equity'],
            'revenue is result' => ['revenue', 'result'],
            'expense is result' => ['expense', 'result'],
        ];
    }

    #[DataProvider('classes')]
    public function testNatureIsDerivedFromClass(string $class, string $nature): void {
        $this->assertSame($nature, AccountNature::derive($class));
        $this->assertSame($nature, AccountNature::effective($class, null));
        $this->assertSame($nature, AccountNature::effective($class, ''));
    }

    public function testOverrideWinsOverDerivedNature(): void {
        $this->assertSame('memorandum', AccountNature::effective('asset', 'memorandum'));
        $this->assertSame('other', AccountNature::effective('expense', 'other'));
    }

    public function testUnknownClassIsRejected(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_account_class');
        AccountNature::derive('income');
    }

    public function testUnknownOverrideIsRejected(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_account_nature');
        AccountNature::effective('asset', 'revenue');
    }

    public function testAllNaturesAreValid(): void {
        foreach (AccountNature::ALL as $nature) {
            $this->assertSame($nature, AccountNature::assertValid($nature));
        }
    }
}
