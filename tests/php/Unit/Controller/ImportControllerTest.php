<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Controller;

use OCA\LibreFinance\Service\NeutralBundleImportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The controller answers with NeutralBundleImportService::httpStatus for every domain error. */
final class ImportControllerTest extends TestCase {
    private static function httpStatusOf(string $code): int {
        return NeutralBundleImportService::httpStatus($code);
    }

    /** @return array<string,array{string,int}> */
    public static function codes(): array {
        return [
            'overpayment after the plan' => ['invoice_overpayment', 409],
            'journal reversed after the plan' => ['journal_not_available', 409],
            'bill not issued' => ['invoice_not_issued', 409],
            'concurrent allocation' => ['invoice_concurrent_change', 409],
            'idempotency conflict' => ['idempotency_conflict', 409],
            'stale mapping' => ['import_mapping_stale', 409],
            'invalid input stays 422' => ['invalid_import_bundle', 422],
            'unconfirmed stays 422' => ['import_confirmation_required', 422],
            'permission' => ['permission_denied', 403],
            'invalid contact profile stays 422' => ['invalid_import_contact', 422],
            'conflicting contact profile replay is 409' => ['import_conflict', 409],
        ];
    }

    #[DataProvider('codes')]
    public function testDestinationStateConflictsAreConflictsAndInvalidInputIsNot(string $code, int $status): void {
        self::assertSame($status, self::httpStatusOf($code));
    }
}
