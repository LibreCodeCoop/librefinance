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
 * @psalm-type LibreFinanceOriginIdentity = array{
 *     id: int,
 *     sourceNamespace: string,
 *     sourceCompany: string,
 *     resource: string,
 *     sourceRecordId: string,
 *     invoiceId: int,
 *     recordedBy: string,
 *     recordedAt: int,
 * }
 *
 * @psalm-type LibreFinanceOriginIdentityRecorded = array{
 *     replayed: bool,
 *     identity: LibreFinanceOriginIdentity,
 * }
 *
 * @psalm-type LibreFinanceOriginIdentityMatch = array{
 *     status: 'verified',
 *     invoiceId: int,
 *     identity: LibreFinanceOriginIdentity,
 * }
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
 *
 * @psalm-type LibreFinanceCustomFieldValues = list<string>|array<string, string|bool|null>
 *
 * @psalm-type LibreFinanceTaxRule = array{
 *     id: int,
 *     code: string,
 *     label: string,
 *     country: string,
 *     region: ?string,
 *     kind: string,
 *     rate_bps: int,
 *     inclusive: bool,
 *     valid_from: string,
 *     valid_through: ?string,
 *     source_ref: string,
 * }
 *
 * @psalm-type LibreFinanceTaxRuleList = array{
 *     rules: list<LibreFinanceTaxRule>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceTaxComponent = array{
 *     position: int,
 *     ruleId: ?int,
 *     code: ?string,
 *     kind: string,
 *     rateBps: int,
 *     inclusive: bool,
 *     taxableBaseMinor: int,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinanceTaxSnapshot = array{
 *     contractVersion: string,
 *     isFiscalDocument: bool,
 *     grossMinor: int,
 *     discountMinor: int,
 *     rules: list<LibreFinanceTaxRule>,
 *     components: list<LibreFinanceTaxComponent>,
 * }
 *
 * @psalm-type LibreFinanceInvoiceLineInput = array{
 *     description: string,
 *     quantity: int,
 *     unitPriceMinor: int,
 *     taxRuleId?: int,
 *     taxRuleIds?: list<int>,
 *     discountMinor?: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceSummary = array{
 *     id: int,
 *     number: string,
 *     kind: string,
 *     status: string,
 *     contact_id: ?int,
 *     currency: string,
 *     issue_on: string,
 *     due_on: string,
 *     country: ?string,
 *     region: ?string,
 *     subtotal_minor: int,
 *     tax_minor: int,
 *     withheld_minor: int,
 *     total_minor: int,
 *     paid_minor: int,
 *     version: int,
 *     custom_fields: LibreFinanceCustomFieldValues,
 *     origin: array{status: string, identities: list<LibreFinanceOriginIdentity>},
 * }
 *
 * @psalm-type LibreFinanceInvoiceList = array{
 *     invoices: list<LibreFinanceInvoiceSummary>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceHeader = array{
 *     id: int,
 *     space_id: int|string,
 *     number: string,
 *     kind: string,
 *     status: string,
 *     contact_id: ?int,
 *     currency: string,
 *     issue_on: string,
 *     due_on: string,
 *     country: ?string,
 *     region: ?string,
 *     subtotal_minor: int,
 *     tax_minor: int,
 *     withheld_minor: int,
 *     total_minor: int,
 *     paid_minor: int,
 *     version: int,
 *     created_by: string,
 *     created_at: int|string,
 *     issued_at: int|string|null,
 *     custom_fields: LibreFinanceCustomFieldValues,
 *     origin: array{status: string, identities: list<LibreFinanceOriginIdentity>},
 * }
 *
 * @psalm-type LibreFinanceInvoiceLine = array{
 *     id: int,
 *     line_no: int,
 *     description: string,
 *     quantity: int,
 *     unit_price_minor: int,
 *     tax_rule_id: ?int,
 *     tax_snapshot: LibreFinanceTaxRule|LibreFinanceTaxSnapshot|null,
 *     base_minor: int,
 *     tax_minor: int,
 *     withheld_minor: int,
 *     total_minor: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceAllocation = array{
 *     id: int,
 *     bank_account_id: int,
 *     journal_id: int,
 *     amount_minor: int,
 *     created_at: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDetail = array{
 *     invoice: LibreFinanceInvoiceHeader,
 *     lines: list<LibreFinanceInvoiceLine>,
 *     allocations: list<LibreFinanceInvoiceAllocation>,
 *     obligationId: ?int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDuplicateEvidence = array{
 *     kind: string,
 *     contactId: ?int,
 *     currency: string,
 *     reference: ?string,
 *     issueOn: ?string,
 *     totalMinor: ?int,
 *     dateToleranceDays: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDuplicateCandidate = array{
 *     id: int,
 *     reference: string,
 *     kind: string,
 *     contactId: int,
 *     currency: string,
 *     status: string,
 *     issueOn: string,
 *     totalMinor: int,
 *     matchReasons: list<string>,
 *     classification: string,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDuplicateCandidates = array{
 *     contractVersion: int,
 *     knownDocumentId: ?int,
 *     originIdentityStatus: string,
 *     evidence: LibreFinanceInvoiceDuplicateEvidence,
 *     status: string,
 *     candidates: list<LibreFinanceInvoiceDuplicateCandidate>,
 *     nextAfterId: int|null,
 * }
 *
 * @psalm-type LibreFinanceInvoiceCreated = array{
 *     id: int,
 *     number: string,
 *     status: string,
 *     currency: string,
 *     country: string,
 *     region: ?string,
 *     subtotalMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceIssued = array{
 *     id: int,
 *     status: string,
 *     isFiscalDocument: bool,
 * }
 *
 * @psalm-type LibreFinanceInvoiceAllocated = array{
 *     id: int,
 *     invoiceId: int,
 *     status: string,
 *     paidMinor: int,
 *     ledgerJournalId: int,
 * }
 *
 * @psalm-type LibreFinanceObligation = array{
 *     id: int,
 *     kind: string,
 *     description: string,
 *     reference: string,
 *     contact_id: ?int,
 *     amount_minor: int,
 *     paid_minor: int,
 *     currency: string,
 *     issued_on: string,
 *     due_on: string,
 *     status: string,
 *     version: int,
 *     linkedInvoiceId: ?int,
 *     ledgerPaidMinor: int,
 *     administrativePaidMinor: int,
 * }
 *
 * @psalm-type LibreFinanceObligationList = array{
 *     obligations: list<LibreFinanceObligation>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceObligationRecord = array{
 *     id: int,
 *     space_id: int|string,
 *     kind: string,
 *     description: string,
 *     reference: string,
 *     contact_id: ?int,
 *     amount_minor: int,
 *     paid_minor: int,
 *     currency: string,
 *     issued_on: string,
 *     due_on: string,
 *     status: string,
 *     version: int,
 *     created_by: string,
 *     created_at: int|string,
 *     linkedInvoiceId: ?int,
 *     ledgerPaidMinor: int,
 *     administrativePaidMinor: int,
 * }
 *
 * @psalm-type LibreFinanceObligationDetail = array{
 *     obligation: LibreFinanceObligationRecord,
 * }
 *
 * @psalm-type LibreFinanceObligationOccurrence = array{
 *     issuedOn: string,
 *     dueOn: string,
 * }
 *
 * @psalm-type LibreFinanceObligationRecurrencePreview = array{
 *     templateId: int,
 *     kind: string,
 *     description: string,
 *     amountMinor: int,
 *     currency: string,
 *     contactId: ?int,
 *     occurrences: list<LibreFinanceObligationOccurrence>,
 * }
 *
 * @psalm-type LibreFinanceObligationCreated = array{
 *     id: int,
 *     reference: string,
 *     status: string,
 *     kind: string,
 *     description: string,
 *     currency: string,
 *     amount_minor: int,
 *     paid_minor: int,
 *     issued_on: string,
 *     due_on: string,
 * }
 *
 * @psalm-type LibreFinanceObligationSettled = array{
 *     id: int,
 *     obligationId: int,
 *     status: string,
 *     paidMinor: int,
 *     replayed: bool,
 * }
 *
 * @psalm-type LibreFinanceObligationSettlementReplayed = array{
 *     id: int,
 *     replayed: bool,
 * }
 *
 * @psalm-type LibreFinanceObligationCancelled = array{
 *     id: int,
 *     status: string,
 * }
 *
 * @psalm-type LibreFinanceObligationSettlement = array{
 *     id: int,
 *     amount_minor: int,
 *     paid_on: string,
 *     journal_id: ?int,
 *     note: ?string,
 *     created_by: string,
 *     created_at: int|string,
 * }
 *
 * @psalm-type LibreFinanceObligationSettlementList = array{
 *     settlements: list<LibreFinanceObligationSettlement>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinancePaymentRecorded = array{
 *     replayed: bool,
 *     journalId: int,
 *     id: int,
 *     sourceId: int,
 * }
 */
final class ResponseDefinitions {
}
