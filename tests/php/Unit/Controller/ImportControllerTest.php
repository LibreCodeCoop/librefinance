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
            'conflicting source evidence replay' => ['import_conflict', 409],
            'invalid source evidence stays 422' => ['invalid_source_evidence', 422],
            'invalid input stays 422' => ['invalid_import_bundle', 422],
            'unconfirmed stays 422' => ['import_confirmation_required', 422],
            'permission' => ['permission_denied', 403],
            'invalid contact profile stays 422' => ['invalid_import_contact', 422],
            'conflicting contact profile replay is 409' => ['import_conflict', 409],
            // Custom-field import (#442): a conflicting definition or value is a conflict, bad input is not.
            'custom field conflict' => ['import_conflict', 409],
            'invalid custom field definition' => ['invalid_import_custom_field', 422],
            'invalid custom field value' => ['invalid_import_custom_value', 422],
            'duplicate custom field definition' => ['duplicate_import_custom_field', 422],
            'duplicate custom field value' => ['duplicate_import_custom_value', 422],
            // Attachment linking (#443).
            'stale attachment digest' => ['import_preview_changed', 409],
            'stale attachment workspace' => ['evidence_stale_workspace', 409],
            'stale attachment file revision' => ['evidence_stale_revision', 409],
            'ambiguous attachment file' => ['evidence_ambiguous_selection', 409],
            'attachment file absent or unreadable' => ['file_not_found', 404],
            'attachment original absent' => ['evidence_not_found', 404],
            'invalid attachment mapping' => ['invalid_attachment_mapping', 422],
            'no verified attachment' => ['no_verified_attachments', 422],
            'oversized attachment' => ['evidence_too_large', 422],
        ];
    }

    public function testCurrencyInventoryRouteIsAReadOnlyUserRoute(): void {
        // Source-level check: the OCP framework classes are not loaded in the unit suite.
        $source = (string)file_get_contents(dirname(__DIR__, 4) . '/lib/Controller/ImportController.php');
        $found = preg_match('/(#\[OpenAPI[^\n]*\n\s*#\[NoAdminRequired\]\n\s*#\[FrontpageRoute\([^\n]*\)\]\n)'
            . '\s*public function currencyInventory\(int \$spaceId, string \$bundleJson, string \$sourceWorkspaceId,\s*'
            . 'int \$offset = 0\): JSONResponse \{/', $source, $match);
        self::assertSame(1, $found);
        self::assertStringContainsString("#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]", $match[1]);
        self::assertStringContainsString("verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/currency-inventory'", $match[1]);
        self::assertStringNotContainsString('PublicPage', $match[1]);
        self::assertStringContainsString('JSONResponse<Http::STATUS_OK, LibreFinanceNeutralCurrencyInventory, array{}>', $source);
        self::assertStringContainsString('$this->neutral->currencyInventory($spaceId, $bundleJson, $sourceWorkspaceId, $offset)', $source);
        $routes = (string)file_get_contents(dirname(__DIR__, 3) . '/ci/routes-expected.json');
        self::assertStringContainsString('"librefinance.import.currencyinventory"', $routes);
    }

    public function testStagedCurrencyInventoryRouteIsAReadOnlyUserRouteAndNeutralRouteIsUnchanged(): void {
        $source = (string)file_get_contents(dirname(__DIR__, 4) . '/lib/Controller/ImportController.php');
        $found = preg_match('/(#\[OpenAPI[^\n]*\n\s*#\[NoAdminRequired\]\n\s*#\[FrontpageRoute\([^\n]*\)\]\n)'
            . '\s*public function stagedCurrencyInventory\(int \$spaceId, string \$captureId, string \$resource,\s*'
            . 'int \$after = 0, string \$chain = \'\', bool \$retained = false\): JSONResponse \{/', $source, $match);
        self::assertSame(1, $found);
        self::assertStringContainsString("verb: 'GET', url: '/api/spaces/{spaceId}/staged-captures/{captureId}/currency-inventory'", $match[1]);
        self::assertStringNotContainsString('PublicPage', $match[1]);
        self::assertStringContainsString('JSONResponse<Http::STATUS_OK, LibreFinanceStagedCurrencyInventory, array{}>', $source);
        self::assertStringContainsString('$this->captures->currencyInventory($spaceId, $captureId, $resource,', $source);
        self::assertStringContainsString("verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/currency-inventory'", $source);
    }

    /** @return array<string,array{string,int}> */
    public static function inventoryDenials(): array {
        return [
            'imports.read denied' => ['permission_denied', 403],
            'module disabled' => ['module_disabled', 403],
            'unauthenticated' => ['authentication_required', 401],
            'unknown workspace' => ['space_not_found', 404],
            'module missing' => ['module_not_found', 404],
        ];
    }

    #[DataProvider('inventoryDenials')]
    public function testInventoryDenialsMapToTheDocumentedStatuses(string $code, int $status): void {
        self::assertSame($status, self::httpStatusOf($code));
    }

    #[DataProvider('codes')]
    public function testDestinationStateConflictsAreConflictsAndInvalidInputIsNot(string $code, int $status): void {
        self::assertSame($status, self::httpStatusOf($code));
    }
}
