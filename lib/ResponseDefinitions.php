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
 *
 * @psalm-type LibreFinanceBankProvider = array{
 *     id: string,
 *     name: string,
 *     automatic: bool,
 *     credentialsRequired: bool,
 *     available: bool,
 * }
 *
 * @psalm-type LibreFinanceBankProviderList = array{
 *     providers: list<LibreFinanceBankProvider>,
 *     automaticSyncEnabled: bool,
 * }
 *
 * @psalm-type LibreFinanceBankTransaction = array{
 *     id: int,
 *     bank_account_id: int,
 *     external_id: string,
 *     booking_date: string,
 *     amount_minor: int,
 *     description: string,
 *     status: string,
 *     matched_journal_id: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankTransactionList = array{
 *     transactions: list<LibreFinanceBankTransaction>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankTransfer = array{
 *     id: int,
 *     fromAccountId: int,
 *     toAccountId: int,
 *     bookingDate: string,
 *     amountMinor: int,
 *     currency: string,
 *     description: string,
 *     status: string,
 *     ledgerEntriesPosted: int,
 *     statementLegsCreated: int,
 * }
 *
 * @psalm-type LibreFinanceBankTransferList = array{
 *     transfers: list<LibreFinanceBankTransfer>,
 *     nextAfterId: ?int,
 *     allTransfersReconciled: bool,
 * }
 *
 * @psalm-type LibreFinanceBankImportCounts = array{
 *     new: int,
 *     replayed: int,
 *     conflicting: int,
 * }
 *
 * @psalm-type LibreFinanceBankImportRow = array{
 *     row: int,
 *     externalId: string,
 *     date: string,
 *     amountMinor: int,
 *     description: string,
 *     classification: string,
 * }
 *
 * @psalm-type LibreFinanceBankImportFileError = array{
 *     classification: string,
 *     code: string,
 *     row: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankImportPreview = array{
 *     contractVersion: int,
 *     bankAccountId: int,
 *     format: string,
 *     currency: string,
 *     currencyPrecision: int,
 *     counts: ?LibreFinanceBankImportCounts,
 *     rows: list<LibreFinanceBankImportRow>,
 *     fileError: ?LibreFinanceBankImportFileError,
 *     ready: bool,
 *     previewHash: ?string,
 *     postingCreated: bool,
 * }
 *
 * @psalm-type LibreFinanceBankImportResult = array{
 *     imported: int,
 *     skipped: int,
 *     currency: string,
 * }
 *
 * @psalm-type LibreFinanceBankMatch = array{
 *     id: int,
 *     status: string,
 *     journalId: int,
 * }
 *
 * @psalm-type LibreFinanceReportProfitLoss = array{
 *     from: string,
 *     through: string,
 *     revenueMinor: int,
 *     expenseMinor: int,
 *     resultMinor: int,
 * }
 *
 * @psalm-type LibreFinanceReportTrialBalanceAccount = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 *     balanceMinor: int,
 * }
 *
 * @psalm-type LibreFinanceReportTrialBalance = array{
 *     through: string,
 *     accounts: list<LibreFinanceReportTrialBalanceAccount>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceReportCashFlowMonth = array{
 *     month: string,
 *     netMinor: int,
 * }
 *
 * @psalm-type LibreFinanceReportCashFlow = array{
 *     from: string,
 *     through: string,
 *     currency: string,
 *     bankAccountId: int,
 *     openingMinor: int,
 *     months: list<LibreFinanceReportCashFlowMonth>,
 *     netMinor: int,
 *     closingMinor: int,
 *     basis: string,
 *     isForecast: bool,
 * }
 *
 * @psalm-type LibreFinanceLedgerAccount = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 * }
 *
 * @psalm-type LibreFinanceLedgerRow = array{
 *     postingId: int,
 *     journalId: int,
 *     date: string,
 *     memo: string,
 *     reversedJournalId: ?int,
 *     currency: string,
 *     amountMinor: string,
 *     debitMinor: string,
 *     creditMinor: string,
 *     runningMinor: string,
 * }
 *
 * @psalm-type LibreFinanceLedgerCursor = array{
 *     afterDate: string,
 *     afterId: int,
 * }
 *
 * @psalm-type LibreFinanceLedgerPage = array{
 *     basis: string,
 *     account: LibreFinanceLedgerAccount,
 *     currency: string,
 *     currencyPrecision: int,
 *     from: string,
 *     through: string,
 *     snapshot: string,
 *     openingMinor: string,
 *     closingMinor: string,
 *     pageOpeningMinor: string,
 *     rowCount: int,
 *     rows: list<LibreFinanceLedgerRow>,
 *     nextCursor: ?LibreFinanceLedgerCursor,
 * }
 *
 * @psalm-type LibreFinanceLedgerPosting = array{
 *     accountId: int,
 *     code: string,
 *     name: string,
 *     amountMinor: string,
 *     currency: string,
 * }
 *
 * @psalm-type LibreFinanceLedgerJournal = array{
 *     id: int,
 *     date: string,
 *     memo: string,
 *     reversedJournalId: ?int,
 *     postings: list<LibreFinanceLedgerPosting>,
 * }
 *
 * @psalm-type LibreFinanceSavedReport = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     from: ?string,
 *     through: string,
 *     columns: list<string>,
 *     accountClass: ?string,
 *     created_by: string,
 *     created_at: int,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinanceSavedReportList = array{
 *     reports: list<LibreFinanceSavedReport>,
 *     nextAfterId: ?int,
 *     supportedKinds: list<string>,
 * }
 *
 * @psalm-type LibreFinanceSavedReportCreated = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     from: ?string,
 *     through: string,
 *     columns: list<string>,
 *     accountClass: ?string,
 *     created_at: int,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinanceSavedReportUpdated = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     from: ?string,
 *     through: string,
 *     columns: list<string>,
 *     accountClass: ?string,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinanceSavedReportArchived = array{
 *     id: int,
 *     archived: bool,
 * }
 *
 * @psalm-type LibreFinanceSavedReportDeleted = array{
 *     id: int,
 *     deleted: bool,
 * }
 *
 * @psalm-type LibreFinanceImportCoverageKind = array{
 *     mapped: int,
 *     targetPresent: int,
 *     missingTarget: int,
 *     snapshotsPresent?: int,
 *     missingSnapshots?: int,
 *     balanceReconciled?: bool,
 * }
 *
 * @psalm-type LibreFinanceImportCoverage = array{
 *     sourceSystem: string,
 *     sourceCompanyId: string,
 *     kinds: array{
 *         company: LibreFinanceImportCoverageKind,
 *         contact: LibreFinanceImportCoverageKind,
 *         category: LibreFinanceImportCoverageKind,
 *         account: LibreFinanceImportCoverageKind,
 *     },
 *     sourceInventoryVerified: bool,
 *     completeSourceMigration: bool,
 *     note: string,
 * }
 *
 * @psalm-type LibreFinanceImportSourceAccount = array{
 *     sourceId: string,
 *     targetAccountId: int,
 *     code: ?string,
 *     name: ?string,
 *     currency: ?string,
 *     active: ?bool,
 *     kind: ?string,
 *     bankName: ?string,
 *     numberMasked: ?string,
 *     openingBalanceMinor: ?int,
 *     sourceCurrentBalanceMinor: ?int,
 *     balanceAsOf: ?string,
 *     ledgerBalanceMinor: ?int,
 *     unreconciledDifferenceMinor: ?int,
 *     integrity: string,
 *     balanceReconciled: bool,
 * }
 *
 * @psalm-type LibreFinanceImportSourceAccountList = array{
 *     sourceSystem: string,
 *     sourceCompanyId: string,
 *     accounts: list<LibreFinanceImportSourceAccount>,
 *     nextAfterId: ?int,
 *     sourceInventoryVerified: bool,
 *     balanceReconciled: bool,
 * }
 *
 * @psalm-type LibreFinanceImportRecord = array{
 *     kind: string,
 *     sourceId: string,
 *     status: string,
 * }
 *
 * @psalm-type LibreFinanceImportIssue = array{
 *     kind: string,
 *     sourceId: string,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceImportPreview = array{
 *     source: array{system: string, companyId: string},
 *     previewHash: string,
 *     total: int,
 *     counts: array{new: int, unchanged: int, conflict: int},
 *     records: list<LibreFinanceImportRecord>,
 *     issues: list<LibreFinanceImportIssue>,
 *     ready: bool,
 * }
 *
 * @psalm-type LibreFinanceImportApplied = array{
 *     created: int,
 *     skipped: int,
 *     total: int,
 *     sourceSystem: string,
 *     previewHash: string,
 *     complete: bool,
 * }
 *
 * @psalm-type LibreFinanceInventoryResource = array{
 *     resource: string,
 *     sourceCount: int,
 *     mapped: int,
 *     targetPresent: int,
 *     missing: int,
 *     extra: int,
 *     brokenReferences: int,
 *     importSupported: bool,
 *     status: string,
 * }
 *
 * @psalm-type LibreFinanceInventoryPreview = array{
 *     format: string,
 *     source: array{system: string, companyId: string, asOf: string},
 *     manifestHash: string,
 *     resources: list<LibreFinanceInventoryResource>,
 *     summary: array{
 *         resourcesExamined: int,
 *         sourceRecordsDeclared: int,
 *         destinationRecordsPresent: int,
 *         resourcesWithCountDifferences: int,
 *         resourcesWithUnimplementedImports: int,
 *         brokenSourceMappings: int,
 *     },
 *     sourceInventoryIndependentlyVerified: bool,
 *     sourceIdentitiesFullyCompared: bool,
 *     financialBalancesReconciled: bool,
 *     fiscalAuthorizationVerified: bool,
 *     functionalParityCertified: bool,
 *     readOnly: bool,
 *     notes: list<string>,
 * }
 *
 * @psalm-type LibreFinanceAccount = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 *     is_bank: bool,
 *     active: bool,
 *     institution_name: ?string,
 *     institution_code: ?string,
 *     branch_number: ?string,
 *     account_number: ?string,
 *     account_type: ?string,
 *     iban: ?string,
 *     swift_bic: ?string,
 *     logo_version: ?int,
 *     balance_minor: int,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 * }
 *
 * @psalm-type LibreFinanceAccountList = array{
 *     accounts: list<LibreFinanceAccount>,
 * }
 *
 * @psalm-type LibreFinanceAccountCreated = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 *     is_bank: bool,
 *     active: bool,
 *     balance_minor: int,
 *     institution_name?: ?string,
 *     institution_code?: ?string,
 *     branch_number?: ?string,
 *     account_number?: ?string,
 *     account_type?: ?string,
 *     iban?: ?string,
 *     swift_bic?: ?string,
 * }
 *
 * @psalm-type LibreFinanceAccountUpdated = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 *     is_bank: bool,
 *     active: bool,
 *     institution_name?: ?string,
 *     institution_code?: ?string,
 *     branch_number?: ?string,
 *     account_number?: ?string,
 *     account_type?: ?string,
 *     iban?: ?string,
 *     swift_bic?: ?string,
 * }
 *
 * @psalm-type LibreFinanceAccountDeletionPreview = array{
 *     accountId: int,
 *     canDelete: bool,
 *     reasons: list<string>,
 * }
 *
 * @psalm-type LibreFinanceAccountDeleted = array{
 *     id: int,
 *     deleted: bool,
 * }
 *
 * @psalm-type LibreFinanceJournalPosting = array{
 *     accountId: int,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinanceJournal = array{
 *     id: int,
 *     effective_on: string,
 *     memo: string,
 *     notes_md: ?string,
 *     payment_method_id: ?int,
 *     created_by: string,
 *     created_at: int,
 *     reversed_journal_id: ?int,
 *     category_id: ?int,
 *     custom_fields: array<string, string|int|float|bool|null>|list<empty>,
 *     postings: list<LibreFinanceJournalPosting>,
 * }
 *
 * @psalm-type LibreFinanceJournalList = array{
 *     journals: list<LibreFinanceJournal>,
 *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceJournalPosted = array{
 *     id: int,
 *     replayed: bool,
 * }
 *
 * @psalm-type LibreFinanceActivityItem = array{
 *     source: string,
 *     sourceId: int,
 *     date: string,
 *     description: string,
 *     amountMinor: int,
 *     totalMinor?: int,
 *     paidMinor?: int,
 *     kind: string,
 *     state: string,
 *     countsAsCash: bool,
 *     accountId: ?int,
 *     obligationId: ?int,
 *     invoiceId: ?int,
 *     reversal?: bool,
 *     reference?: string,
 * }
 *
 * @psalm-type LibreFinanceActivityList = array{
 *     items: list<LibreFinanceActivityItem>,
 *     nextCursor: ?string,
 * }
 *
 * @psalm-type LibreFinanceMovementSource = array{
 *     system: string,
 *     companyId: string,
 * }
 *
 * @psalm-type LibreFinanceMovementCounts = array{
 *     new: int,
 *     unchanged: int,
 *     conflict: int,
 * }
 *
 * @psalm-type LibreFinanceMovementRecord = array{
 *     sourceId: string,
 *     accountSourceId: string,
 *     status: string,
 * }
 *
 * @psalm-type LibreFinanceMovementIssue = array{
 *     sourceId: string,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceMovementPreview = array{
 *     source: LibreFinanceMovementSource,
 *     previewHash: string,
 *     total: int,
 *     counts: LibreFinanceMovementCounts,
 *     records: list<LibreFinanceMovementRecord>,
 *     issues: list<LibreFinanceMovementIssue>,
 *     ready: bool,
 *     ledgerEntriesPosted: int,
 *     transfersImported: int,
 * }
 *
 * @psalm-type LibreFinanceMovementApplied = array{
 *     created: int,
 *     skipped: int,
 *     total: int,
 *     source: LibreFinanceMovementSource,
 *     bankEntriesPending: bool,
 *     ledgerEntriesPosted: int,
 *     transfersImported: int,
 *     sourceInventoryVerified: bool,
 * }
 *
 * @psalm-type LibreFinanceMovementCoverage = array{
 *     sourceSystem: string,
 *     sourceCompanyId: string,
 *     mapped: int,
 *     targetPresent: int,
 *     missingTarget: int,
 *     pending: int,
 *     matched: int,
 *     sourceInventoryVerified: bool,
 *     balanceReconciled: bool,
 *     completeSourceMigration: bool,
 * }
 *
 * @psalm-type LibreFinanceMovementReconciliationAccount = array{
 *     accountSourceId: string,
 *     targetAccountId: int,
 *     currency: string,
 *     balanceAsOf: ?string,
 *     sourceOpeningBalanceMinor: int,
 *     importedMovementNetMinor: int,
 *     importedMovementCount: int,
 *     pendingMovementCount: int,
 *     matchedMovementCount: int,
 *     reconstructedFromImportedMinor: int,
 *     sourceCurrentBalanceMinor: int,
 *     unexplainedDifferenceMinor: int,
 *     historyComplete: bool,
 *     balanceReconciled: bool,
 * }
 *
 * @psalm-type LibreFinanceMovementReconciliation = array{
 *     sourceSystem: string,
 *     sourceCompanyId: string,
 *     accounts: list<LibreFinanceMovementReconciliationAccount>,
 *     nextAfterId: ?int,
 *     sourceInventoryVerified: bool,
 *     balanceReconciled: bool,
 *     note: string,
 * }
 *
 * @psalm-type LibreFinanceTransferRecord = array{
 *     sourceId: string,
 *     status: string,
 *     fromAccountSourceId?: string,
 *     toAccountSourceId?: string,
 * }
 *
 * @psalm-type LibreFinanceTransferPreview = array{
 *     source: LibreFinanceMovementSource,
 *     previewHash: string,
 *     total: int,
 *     counts: LibreFinanceMovementCounts,
 *     records: list<LibreFinanceTransferRecord>,
 *     issues: list<LibreFinanceMovementIssue>,
 *     ready: bool,
 *     statementLegsCreated: int,
 *     ledgerEntriesPosted: int,
 * }
 *
 * @psalm-type LibreFinanceTransferApplied = array{
 *     created: int,
 *     skipped: int,
 *     total: int,
 *     source: LibreFinanceMovementSource,
 *     transfersPendingSourceMatch: bool,
 *     statementLegsCreated: int,
 *     ledgerEntriesPosted: int,
 *     sourceInventoryVerified: bool,
 * }
 *
 * @psalm-type LibreFinanceTransferCoverage = array{
 *     sourceSystem: string,
 *     sourceCompanyId: string,
 *     mapped: int,
 *     targetPresent: int,
 *     missingTarget: int,
 *     pendingSourceMatch: int,
 *     statementLegsCreated: int,
 *     ledgerEntriesPosted: int,
 *     sourceInventoryVerified: bool,
 *     transferLegsReconciled: bool,
 *     completeSourceMigration: bool,
 * }
 *
 * @psalm-type LibreFinancePaymentMethod = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     bank_account_id: ?int,
 *     active: bool,
 *     created_at: int,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinancePaymentMethodList = array{
 *     methods: list<LibreFinancePaymentMethod>,
 *     nextAfterId: ?int,
 *     supportedKinds: list<string>,
 *     automaticProvidersConnected: bool,
 * }
 *
 * @psalm-type LibreFinancePaymentMethodSaved = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     bank_account_id: ?int,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinancePaymentMethodDeleted = array{
 *     id: int,
 *     deleted: bool,
 * }
 */
final class ResponseDefinitions {
}
