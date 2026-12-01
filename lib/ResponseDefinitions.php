<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance;

/**
 * Shared native OpenAPI response types. Naming: LibreFinance<Domain><Shape>.
 * Each type is owned by the controller group that first adapts it; other
 * groups import it with @psalm-import-type instead of redefining it.
 *
 * @psalm-type LibreFinanceError = array{error: string}
 *
 * @psalm-type LibreFinanceRateSelection = array{
 *     sourceCurrency: string,
 *     targetCurrency: string,
 *     asOf: string,
 *     sourceType: ?string,
 * }
 *
 * @psalm-type LibreFinanceExchangeRate = array{
 *     id: int,
 *     metadataVersion: int,
 *     sourceCurrency: string,
 *     targetCurrency: string,
 *     sourcePrecision: int,
 *     targetPrecision: int,
 *     rate: string,
 *     effectiveOn: string,
 *     sourceType: string,
 *     sourceRef: string,
 *     createdBy: string,
 *     createdAt: int,
 *     fingerprint: string,
 * }
 *
 * @psalm-type LibreFinanceExchangeRateList = array{
 *     contractVersion: int,
 *     metadataVersion: int,
 *     supportedCurrencies: array<string, int>,
 *     rates: list<LibreFinanceExchangeRate>,
 *     nextAfterId: ?int,
 *     selection?: LibreFinanceRateSelection,
 * }
 *
 * @psalm-type LibreFinanceExchangeRatePreview = array{
 *     contractVersion: int,
 *     rate: LibreFinanceExchangeRate,
 *     sourceMinor: int,
 *     targetMinor: int,
 *     rounding: string,
 *     postingCreated: bool,
 *     selection?: LibreFinanceRateSelection,
 * }
 *
 * @psalm-type LibreFinanceExchangeRateRecorded = array{
 *     rate: LibreFinanceExchangeRate,
 *     replayed: bool,
 * }
 */
final class ResponseDefinitions {
}
