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
 * @psalm-type LibreFinanceFrameworkMessage = array{message: string}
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
 * @psalm-type LibreFinancePartyAddress = array{
 *     line1: ?string,
 *     line2: ?string,
 *     city: ?string,
 *     region: ?string,
 *     postalCode: ?string,
 *     country: ?string,
 * }
 *
 * @psalm-type LibreFinancePartySnapshotProfile = array{
 *     contactPerson: ?string,
 *     phone: ?string,
 *     website: ?string,
 *     billingAddress: LibreFinancePartyAddress,
 *     shippingAddress: LibreFinancePartyAddress,
 * }
 *
 * @psalm-type LibreFinancePartySnapshotIdentity = array{
 *     contactId: int,
 *     version: int,
 *     name: string,
 *     kind: string,
 *     taxId: ?string,
 *     email: ?string,
 *     profile: LibreFinancePartySnapshotProfile,
 *     contentHash: string,
 *     capturedBy: string,
 *     capturedAt: int,
 * }
 *
 * @psalm-type LibreFinanceInvoicePartySnapshot = array{
 *     invoiceId: int,
 *     status: 'verified'|'unknown',
 *     snapshot: ?LibreFinancePartySnapshotIdentity,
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
 * @psalm-type LibreFinanceBankProviderConnections = array{
 *     active: int,
 *     paused: int,
 *     revoked: int,
 * }
 *
 * @psalm-type LibreFinanceBankProvider = array{
 *     id: string,
 *     name: string,
 *     automatic: bool,
 *     credentialsRequired: bool,
 *     available: bool,
 *     connections: LibreFinanceBankProviderConnections,
 * }
 *
 * @psalm-type LibreFinanceBankConnection = array{
 *     id: int,
 *     spaceId: int,
 *     bankAccountId: int,
 *     providerId: string,
 *     providerName: string,
 *     appId: string,
 *     currency: string,
 *     credentialReference: string,
 *     providerAccountBound: bool,
 *     providerAccountMask: ?string,
 *     status: string,
 *     autoSync: bool,
 *     version: int,
 *     createdBy: string,
 *     updatedBy: string,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceBankConnectionEvent = array{
 *     id: int,
 *     connectionId: int,
 *     action: string,
 *     fromStatus: ?string,
 *     toStatus: string,
 *     version: int,
 *     actorUid: string,
 *     occurredAt: int,
 * }
 *
 * @psalm-type LibreFinanceBankConnectionList = array{
 *     connections: list<LibreFinanceBankConnection>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankConnectionDetail = array{
 *     connection: LibreFinanceBankConnection,
 *     events: list<LibreFinanceBankConnectionEvent>,
 *     nextEventAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankSyncStatus = array{
 *     connectionId: int,
 *     windowStart: ?int,
 *     windowEnd: ?int,
 *     revision: int,
 *     fence: int,
 *     leased: bool,
 *     leaseExpiresAt: ?int,
 *     lastStatus: ?string,
 *     lastFailureCode: ?string,
 *     lastAttemptAt: ?int,
 *     lastSuccessAt: ?int,
 *     stagedCount: ?int,
 * }
 *
 * @psalm-type LibreFinancePixRefund = array{
 *     id: int,
 *     endToEndId: string,
 *     refundId: string,
 *     amountCents: int,
 *     description: string,
 *     status: string,
 *     failureCode: ?string,
 *     returnId: ?string,
 *     requestedBy: string,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceCharge = array{
 *     id: int,
 *     connectionId: int,
 *     invoiceId: int,
 *     method: string,
 *     chargeId: string,
 *     reference: string,
 *     amountCents: int,
 *     issuedOn: string,
 *     dueOn: ?string,
 *     expiresInSeconds: int,
 *     counterAccountId: int,
 *     status: string,
 *     failureCode: ?string,
 *     providerRef: ?string,
 *     pixCopyPaste: ?string,
 *     boletoLine: ?string,
 *     barcode: ?string,
 *     paidCents: ?int,
 *     paidAt: ?int,
 *     paymentRef: ?string,
 *     settlement: string,
 *     settlementCode: ?string,
 *     journalId: ?int,
 *     requestedBy: string,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceChargeList = array{
 *     charges: list<LibreFinanceCharge>,
 * }
 *
 * @psalm-type LibreFinancePixRefundList = array{
 *     refunds: list<LibreFinancePixRefund>,
 * }
 *
 * @psalm-type LibreFinanceReceivedPixRefund = array{
 *     refundId: string,
 *     amountCents: int,
 *     status: string,
 *     requestedBy: ?string,
 *     description: ?string,
 *     id: ?int,
 * }
 *
 * @psalm-type LibreFinanceReceivedPix = array{
 *     endToEndId: string,
 *     amountCents: int,
 *     receivedAt: int,
 *     txid: ?string,
 *     payerName: ?string,
 *     refundableCents: int,
 *     refunds: list<LibreFinanceReceivedPixRefund>,
 * }
 *
 * @psalm-type LibreFinanceReceivedPixList = array{
 *     items: list<LibreFinanceReceivedPix>,
 *     from: string,
 *     to: string,
 * }
 *
 * @psalm-type LibreFinanceBankLiveBalance = array{
 *     bankAccountId: int,
 *     currency: string,
 *     balanceMinor: int,
 *     blockedMinor: ?int,
 *     limitMinor: ?int,
 *     asOf: int,
 *     date: string,
 *     pixNotInStatementMinor: int,
 * }
 *
 * @psalm-type LibreFinanceLivePix = array{
 *     id: int,
 *     endToEndId: string,
 *     txid: ?string,
 *     amountCents: int,
 *     receivedAt: int,
 *     bookingDate: string,
 *     payerName: ?string,
 *     transactionId: ?int,
 *     overdue: bool,
 * }
 *
 * @psalm-type LibreFinanceLivePixList = array{
 *     pending: list<LibreFinanceLivePix>,
 *     pendingTotalCents: int,
 *     linked: list<LibreFinanceLivePix>,
 *     lastSuccessAt: ?int,
 *     lastFailureCode: ?string,
 *     lastFailureAt: ?int,
 * }
 *
 * @psalm-type LibreFinancePaymentDestination = array{
 *     method: string,
 *     keyType: ?string,
 *     key: ?string,
 *     ispb: ?string,
 *     bankCode: ?string,
 *     branch: ?string,
 *     account: ?string,
 *     accountDigit: ?string,
 *     accountType: ?string,
 *     holderName: ?string,
 *     holderTaxId: ?string,
 * }
 *
 * @psalm-type LibreFinancePaymentBatchItem = array{
 *     id: int,
 *     position: int,
 *     contactId: ?int,
 *     destinationRef: ?int,
 *     destination: LibreFinancePaymentDestination,
 *     destinationMasked: string,
 *     payeeTaxId: ?string,
 *     amountCents: int,
 *     description: string,
 *     obligationId: ?int,
 *     invoiceId: ?int,
 *     counterAccountId: ?int,
 *     requestKey: string,
 *     status: string,
 *     bankReference: ?string,
 *     failureCode: ?string,
 *     bankMessage: ?string,
 *     paidAt: ?int,
 *     settledJournalId: ?int,
 *     receiptNumber: ?string,
 *     settlementError: ?string,
 *     attempts: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinancePaymentBatch = array{
 *     id: int,
 *     connectionId: int,
 *     bankAccountId: int,
 *     description: string,
 *     source: string,
 *     status: string,
 *     scheduledAt: int,
 *     bankScheduling: bool,
 *     itemCount: int,
 *     totalCents: int,
 *     contentHash: ?string,
 *     preparedBy: string,
 *     submittedAt: ?int,
 *     approvedAt: ?int,
 *     startedAt: ?int,
 *     completedAt: ?int,
 *     cancelledBy: ?string,
 *     lastError: ?string,
 *     version: int,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinancePaymentBatchList = array{
 *     batches: list<LibreFinancePaymentBatch>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinancePaymentEffectiveRule = array{
 *     requiredApprovals: int,
 *     twoApprovalsFromCents: ?int,
 *     preparerMayApprove: bool,
 *     exemptUserIds: list<string>,
 *     scope: string,
 * }
 *
 * @psalm-type LibreFinancePaymentBatchApproval = array{
 *     userId: string,
 *     approvedAt: int,
 * }
 *
 * @psalm-type LibreFinancePaymentBatchDetail = array{
 *     id: int,
 *     connectionId: int,
 *     bankAccountId: int,
 *     description: string,
 *     source: string,
 *     status: string,
 *     scheduledAt: int,
 *     bankScheduling: bool,
 *     itemCount: int,
 *     totalCents: int,
 *     contentHash: ?string,
 *     preparedBy: string,
 *     submittedAt: ?int,
 *     approvedAt: ?int,
 *     startedAt: ?int,
 *     completedAt: ?int,
 *     cancelledBy: ?string,
 *     lastError: ?string,
 *     version: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     items: list<LibreFinancePaymentBatchItem>,
 *     approvals: list<LibreFinancePaymentBatchApproval>,
 *     rule: LibreFinancePaymentEffectiveRule,
 *     requiredApprovals: int,
 *     canApprove: bool,
 * }
 *
 * @psalm-type LibreFinancePaymentApprovalRule = array{
 *     connectionId: ?int,
 *     requiredApprovals: int,
 *     twoApprovalsFromCents: ?int,
 *     preparerMayApprove: bool,
 *     exemptUserIds: list<string>,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinancePaymentApprovalRules = array{
 *     global: ?LibreFinancePaymentApprovalRule,
 *     connections: list<LibreFinancePaymentApprovalRule>,
 *     default: LibreFinancePaymentEffectiveRule,
 * }
 *
 * @psalm-type LibreFinanceBankSyncRun = array{
 *     status: string,
 *     windowStart: ?int,
 *     windowEnd: ?int,
 *     entries: int,
 *     created: int,
 *     skipped: int,
 *     hasMore: bool,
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
 *     counterparty: ?string,
 *     matched_journal_id: ?int,
 *     source_id: ?string,
 *     source_status: string,
 *     pix?: ?array{endToEndId: string, payerName: ?string, txid: ?string},
 * }
 *
 * @psalm-type LibreFinanceBankStatementSource = array{
 *     sourceId: string,
 *     kind: string,
 *     sha256: ?string,
 *     evidenceStatus: string,
 *     format: string,
 *     rowCount: int,
 *     supersedesSourceId: ?string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceBankTransactionList = array{
 *     transactions: list<LibreFinanceBankTransaction>,
 *     sources: list<LibreFinanceBankStatementSource>,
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
 *     origin: string,
 *     journalId: ?int,
 *     replayed?: bool,
 * }
 *
 * @psalm-type LibreFinanceBankTransferList = array{
 *     transfers: list<LibreFinanceBankTransfer>,
 *     nextAfterId: ?int,
 *     allTransfersReconciled: bool,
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
 * @psalm-type LibreFinanceBankImportPreview = array{
 *     contractVersion: int,
 *     bankAccountId: int,
 *     format: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     counts: ?array{new: int, replayed: int, conflicting: int},
 *     rows: list<LibreFinanceBankImportRow>,
 *     fileError: ?array{classification: string, code: string, row: ?int},
 *     ready: bool,
 *     previewHash: ?string,
 *     postingCreated: bool,
 * }
 *
 * @psalm-type LibreFinanceBankImportResult = array{
 *     imported: int,
 *     skipped: int,
 *     currency: string,
 *     sourceId?: string,
 *     sourceSha256?: string,
 *     sourceKind?: string,
 * }
 *
 * @psalm-type LibreFinanceBankMatch = array{
 *     id: int,
 *     status: string,
 *     journalId: int,
 *     otherSideId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankRecorded = array{
 *     id: int,
 *     status: string,
 *     journalId: int,
 *     replayed: bool,
 *     otherSideId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBankMatchRelease = array{
 *     id: int,
 *     status: string,
 *     releasedJournalId: int,
 *     claimId: int,
 * }
 *
 * @psalm-type LibreFinanceBankStatementBalanceItem = array{
 *     id: string,
 *     amountMinor: int,
 *     side: string,
 *     transferId: ?string,
 *     kind: string,
 *     date: string,
 *     bankTransactionId: ?int,
 *     journalId: ?int,
 *     status: string,
 * }
 *
 * @psalm-type LibreFinanceBankStatementBalance = array{
 *     accountId: int,
 *     currency: string,
 *     currencyPrecision: int,
 *     cutoff: string,
 *     status: string,
 *     unknownReasons: list<string>,
 *     statementBalanceMinor: ?int,
 *     statementBalanceDate: ?string,
 *     statementPeriod: ?array{from: ?string, through: ?string},
 *     ledgerBalanceMinor: ?int,
 *     ledgerEffectiveDate: string,
 *     differenceMinor: ?int,
 *     pendingStatementOnlyMinor: ?int,
 *     pendingLedgerOnlyMinor: ?int,
 *     unresolvedDifferenceMinor: ?int,
 *     pending: list<LibreFinanceBankStatementBalanceItem>,
 *     matched: array{count: int, amountMinor: int},
 *     sources: list<array{sourceId: string, sha256: ?string, evidenceStatus: string}>,
 *     statementEvidence: array{kind: string, sha256: ?string},
 *     certified: bool,
 *     periodClosed: bool,
 *     adjustment: ?string,
 *     readOnly: bool,
 * }
 *
 * @psalm-type LibreFinanceReportProfitLoss = array{
 *     from: string,
 *     through: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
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
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 *     balanceMinor: int,
 *     balanceCurrency: string,
 *     balanceCurrencyPrecision: ?int,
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
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 *     bankAccountId: int,
 *     openingMinor: int,
 *     months: list<LibreFinanceReportCashFlowMonth>,
 *     netMinor: int,
 *     closingMinor: int,
 *     basis: string,
 *     isForecast: bool,
 * }
 *
 * @psalm-type LibreFinanceProjectedCashFlowBucket = array{
 *     receivableMinor: int,
 *     payableMinor: int,
 *     draftReceivableMinor: int,
 *     draftPayableMinor: int,
 *     scheduledReceivableMinor: int,
 *     scheduledPayableMinor: int,
 *     count: int,
 * }
 *
 * @psalm-type LibreFinanceProjectedCashFlowMonth = array{
 *     month: string,
 *     receivableMinor: int,
 *     payableMinor: int,
 *     draftReceivableMinor: int,
 *     draftPayableMinor: int,
 *     scheduledReceivableMinor: int,
 *     scheduledPayableMinor: int,
 *     count: int,
 *     inflowMinor: int,
 *     outflowMinor: int,
 *     netMinor: int,
 *     balanceMinor: int,
 * }
 *
 * @psalm-type LibreFinanceProjectedCashFlowItem = array{
 *     source: 'title'|'draft'|'scheduled',
 *     id: int,
 *     direction: 'receivable'|'payable',
 *     reference: string,
 *     description: string,
 *     contactId: ?int,
 *     contactName: ?string,
 *     dueOn: string,
 *     openMinor: int,
 *     period: string,
 * }
 *
 * @psalm-type LibreFinanceCalendarFeed = array{
 *     spaceId: int,
 *     name: string,
 *     mode: 'off'|'calendar'|'copy',
 *     calendarUri: string,
 *     davUrl: string,
 *     calendarId: ?int,
 *     lastSyncAt: ?int,
 *     lastError: ?string,
 * }
 *
 * @psalm-type LibreFinanceCalendarTarget = array{
 *     id: int,
 *     name: string,
 *     color: string,
 * }
 *
 * @psalm-type LibreFinanceCalendarFeeds = array{
 *     feeds: list<LibreFinanceCalendarFeed>,
 *     copyAvailable: bool,
 *     calendars: list<LibreFinanceCalendarTarget>,
 * }
 *
 * @psalm-type LibreFinanceProjectedCashFlow = array{
 *     asOf: string,
 *     through: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 *     includeDrafts: bool,
 *     draftsAvailable: bool,
 *     includeScheduled: bool,
 *     scheduledDocumentsAvailable: bool,
 *     openingMinor: int,
 *     overdue: LibreFinanceProjectedCashFlowBucket,
 *     months: list<LibreFinanceProjectedCashFlowMonth>,
 *     inflowMinor: int,
 *     outflowMinor: int,
 *     closingMinor: int,
 *     otherCurrencyCount: int,
 *     items: list<LibreFinanceProjectedCashFlowItem>,
 *     overdueItemsTruncated: bool,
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
 *     nextCursor: ?array{afterDate: string, afterId: int},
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
 * @psalm-type LibreFinanceLedgerControl = array{
 *     name: string,
 *     minor: string,
 * }
 *
 * @psalm-type LibreFinanceLedgerControlScope = array{
 *     workspaceId: string,
 *     currency: string,
 *     scale: int,
 *     controls: list<LibreFinanceLedgerControl>,
 * }
 *
 * @psalm-type LibreFinanceLedgerControlUnavailable = array{
 *     control: string,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceLedgerControlAccount = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     currency: string,
 *     debitMinor: ?string,
 *     creditMinor: ?string,
 *     balanceMinor: ?string,
 * }
 *
 * @psalm-type LibreFinanceLedgerControls = array{
 *     basis: string,
 *     effectiveOn: string,
 *     cutoff: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     fingerprint: string,
 *     destination: array{cutoff: string, scopes: list<LibreFinanceLedgerControlScope>},
 *     unavailable: list<LibreFinanceLedgerControlUnavailable>,
 *     accounts: list<LibreFinanceLedgerControlAccount>,
 *     nextContinuation: ?string,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityMonth = array{
 *     month: int,
 *     capitalMinor: string,
 *     reserveMinor: string,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityMember = array{
 *     contactId: int,
 *     name: string,
 *     capitalMinor: string,
 *     reserveMinor: string,
 *     months: list<LibreFinanceMemberEquityMonth>,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityUnresolved = array{
 *     postingId: int,
 *     journalId: int,
 *     date: string,
 *     memo: string,
 *     amountMinor: ?string,
 *     reason: string,
 *     attributionId: ?int,
 *     contactId: ?int,
 * }
 *
 * @psalm-type LibreFinanceMemberEquitySummary = array{
 *     basis: string,
 *     year: int,
 *     contactId: ?int,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     members: list<LibreFinanceMemberEquityMember>,
 *     months: list<LibreFinanceMemberEquityMonth>,
 *     capitalMinor: string,
 *     reserveMinor: string,
 *     supersededAnnualCount: int,
 *     overlapDifferenceMinor: string,
 *     unresolvedCount: int,
 *     unresolved: list<LibreFinanceMemberEquityUnresolved>,
 *     unavailable: list<LibreFinanceLedgerControlUnavailable>,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityPosting = array{
 *     attributionId: int,
 *     postingId: int,
 *     journalId: int,
 *     date: string,
 *     memo: string,
 *     contactId: int,
 *     contactName: string,
 *     year: int,
 *     month: int,
 *     classification: string,
 *     origin: string,
 *     evidenceId: string,
 *     equityMinor: ?string,
 *     counted: bool,
 *     problem: ?string,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityPostings = array{
 *     basis: string,
 *     year: int,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     snapshot: string,
 *     items: list<LibreFinanceMemberEquityPosting>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceMemberEquityAttribution = array{
 *     postingId: int,
 *     contactId: int,
 *     year: int,
 *     month: int,
 *     classification: string,
 *     origin: string,
 *     evidenceId: string,
 * }
 *
 * @psalm-type LibreFinanceAuditCheck = array{
 *     check: string,
 *     status: string,
 *     reason: ?string,
 *     omitted?: int,
 * }
 *
 * @psalm-type LibreFinanceAuditEntity = array{
 *     type: string,
 *     id: int,
 * }
 *
 * @psalm-type LibreFinanceAuditDrilldown = array{
 *     type: string,
 *     id: int,
 *     capability: string,
 *     available?: bool,
 *     reason?: string,
 * }
 *
 * @psalm-type LibreFinanceAuditEvidence = array{
 *     amounts: array<string, LibreFinanceNullableString>,
 *     records: list<LibreFinanceAuditEntity>,
 * }
 *
 * @psalm-type LibreFinanceAuditFinding = array{
 *     code: string,
 *     check: string,
 *     severity: string,
 *     entity: LibreFinanceAuditEntity,
 *     evidence: LibreFinanceAuditEvidence,
 *     drilldown: LibreFinanceAuditDrilldown,
 * }
 *
 * @psalm-type LibreFinanceAuditInconsistencies = array{
 *     basis: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     checks: list<LibreFinanceAuditCheck>,
 *     summary: array{error: int, warning: int, info: int},
 *     findingsTruncated: bool,
 *     findings: list<LibreFinanceAuditFinding>,
 *     ledger: array{postedPostings: string, maxPostingId: string},
 *     fingerprint: string,
 * }
 *
 *
 * @psalm-type LibreFinanceAgeingBucketBoundary = array{
 *     key: string,
 *     fromDays: ?int,
 *     toDays: ?int,
 * }
 *
 * @psalm-type LibreFinanceAgeingBucket = array{
 *     key: string,
 *     fromDays: ?int,
 *     toDays: ?int,
 *     count: int,
 *     outstandingMinor: string,
 * }
 *
 * @psalm-type LibreFinanceAgeingUnavailable = array{
 *     count: int,
 *     originalAmountMinor: string,
 * }
 *
 * @psalm-type LibreFinanceAgeingCurrency = array{
 *     currency: string,
 *     obligationCount: int,
 *     outstandingMinor: string,
 *     verifiedZeroCount: int,
 *     verifiedCancelledCount: int,
 *     evidenceUnavailable: LibreFinanceAgeingUnavailable,
 *     buckets: list<LibreFinanceAgeingBucket>,
 * }
 *
 * @psalm-type LibreFinanceAgeingSummary = array{
 *     asOf: string,
 *     direction: string,
 *     partyId: ?int,
 *     currencyFilter: ?string,
 *     basis: string,
 *     bucketBoundaries: list<LibreFinanceAgeingBucketBoundary>,
 *     currencies: list<LibreFinanceAgeingCurrency>,
 * }
 *
 * @psalm-type LibreFinanceAgeingItem = array{
 *     id: int,
 *     reference: string,
 *     description: string,
 *     partyId: ?int,
 *     linkedInvoiceId: ?int,
 *     currency: string,
 *     issuedOn: string,
 *     dueOn: string,
 *     amountMinor: int,
 *     settledByCutoffMinor: ?int,
 *     outstandingMinor: ?int,
 *     daysPastDue: ?int,
 *     bucket: ?string,
 *     state: string,
 *     unavailableReason: ?string,
 * }
 *
 * @psalm-type LibreFinanceAgeingDetail = array{
 *     asOf: string,
 *     direction: string,
 *     partyId: ?int,
 *     currencyFilter: ?string,
 *     items: list<LibreFinanceAgeingItem>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceSummaryTaxLine = array{
 *     direction: string,
 *     kind: string,
 *     code: ?string,
 *     rateBps: int,
 *     inclusive: bool,
 *     documentCount: int,
 *     taxableBaseMinor: string,
 *     amountMinor: string,
 * }
 *
 * @psalm-type LibreFinanceSummaryCurrency = array{
 *     currency: string,
 *     currencyPrecision: int,
 *     rowCount: int,
 *     incomeMinor?: string,
 *     expenseMinor?: string,
 *     resultMinor?: string,
 *     reversalRowCount?: int,
 *     discountMinor?: string,
 *     taxMinor?: string,
 *     withheldMinor?: string,
 *     totalMinor?: string,
 *     partialCount?: int,
 *     unavailableCount?: int,
 *     excludedCancelledCount?: int,
 *     settledMinor?: string,
 *     taxLines?: list<LibreFinanceSummaryTaxLine>,
 *     outputTaxMinor?: string,
 *     inputTaxMinor?: string,
 *     netTaxMinor?: string,
 *     withholdingOnSalesMinor?: string,
 *     withholdingOnPurchasesMinor?: string,
 * }
 *
 * @psalm-type LibreFinanceSummaryBreakdown = array{
 *     currency: string,
 *     month: string,
 *     categoryId: int,
 *     incomeMinor: string,
 *     expenseMinor: string,
 *     rowCount: int,
 * }
 *
 * @psalm-type LibreFinanceFinancialSummary = array{
 *     report: string,
 *     source: string,
 *     basis: string,
 *     from: string,
 *     through: string,
 *     categoryId: int,
 *     partyId: int,
 *     currencyFilter: string,
 *     equivalence: string,
 *     limited: bool,
 *     limitations: list<string>,
 *     rowCount: int,
 *     currencies: list<LibreFinanceSummaryCurrency>,
 *     breakdown: list<LibreFinanceSummaryBreakdown>,
 *     snapshot: string,
 * }
 *
 * @psalm-type LibreFinanceSummaryTaxComponent = array{
 *     kind: string,
 *     code: ?string,
 *     ruleId: ?int,
 *     rateBps: int,
 *     inclusive: bool,
 *     taxableBaseMinor: int,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinanceSummaryRow = array{
 *     id: int,
 *     kind: string,
 *     date: string,
 *     issueOn: ?string,
 *     currency: string,
 *     direction: string,
 *     evidence: string,
 *     unavailableReason: ?string,
 *     amountMinor: ?string,
 *     discountMinor: ?string,
 *     taxMinor: ?string,
 *     withheldMinor: ?string,
 *     totalMinor: ?string,
 *     settledMinor: ?string,
 *     journalId: ?int,
 *     accountId: ?int,
 *     accountCode: ?string,
 *     categoryId: ?int,
 *     memo: ?string,
 *     reversedJournalId: ?int,
 *     documentNumber: ?string,
 *     documentStatus: ?string,
 *     contactId: ?int,
 *     taxComponents: list<LibreFinanceSummaryTaxComponent>,
 * }
 *
 * @psalm-type LibreFinanceFinancialSummaryDetail = array{
 *     report: string,
 *     source: string,
 *     basis: string,
 *     from: string,
 *     through: string,
 *     snapshot: string,
 *     rowCount: int,
 *     limited: bool,
 *     limitations: list<string>,
 *     rows: list<LibreFinanceSummaryRow>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceMigrationControl = array{
 *     name: string,
 *     minor: string,
 * }
 *
 * @psalm-type LibreFinanceMigrationControlScope = array{
 *     workspaceId: string,
 *     currency: string,
 *     scale: int,
 *     controls: list<LibreFinanceMigrationControl>,
 * }
 *
 * @psalm-type LibreFinanceMigrationControlDiagnostic = array{
 *     code: string,
 *     control: string,
 *     currency: string,
 *     scale: ?int,
 *     reason: string,
 *     count: int,
 *     obligationIds: list<int>,
 * }
 *
 * @psalm-type LibreFinanceMigrationControlTotals = array{
 *     cutoff: string,
 *     scopes: list<LibreFinanceMigrationControlScope>,
 *     diagnostics: list<LibreFinanceMigrationControlDiagnostic>,
 *     diagnosticsTruncated: bool,
 * }
 *
 * @psalm-type LibreFinanceCutoverControlResult = array{
 *     name: string,
 *     status: 'matched'|'different'|'unverified',
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceCutoverDiagnostic = array{
 *     code: string,
 *     side: ?string,
 *     control: ?string,
 * }
 *
 * @psalm-type LibreFinanceCutoverReconciliation = array{
 *     cutoff: string,
 *     sourceWorkspaceId: string,
 *     destinationWorkspaceId: string,
 *     currency: string,
 *     scale: int,
 *     status: 'matched'|'different'|'unverified',
 *     controls: list<LibreFinanceCutoverControlResult>,
 *     diagnostics: list<LibreFinanceCutoverDiagnostic>,
 *     limitations: list<string>,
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
 * @psalm-type LibreFinanceImportSourceFormat = array{
 *     id: string,
 * }
 *
 * @psalm-type LibreFinanceImportSourceProvider = array{
 *     id: string,
 *     appId: string,
 *     contractVersion: int,
 *     formats: list<LibreFinanceImportSourceFormat>,
 *     capabilities: list<string>,
 *     legacy: bool,
 *     status: 'available'|'disabled'|'incompatible'|'unauthorized'|'duplicate'|'invalid',
 *     reason: string,
 *     selectable: bool,
 * }
 *
 * @psalm-type LibreFinanceImportSourceList = array{
 *     contractVersion: int,
 *     supportedContractVersions: list<int>,
 *     providers: list<LibreFinanceImportSourceProvider>,
 * }
 *
 * @psalm-type LibreFinanceImportSourcePreviewResource = array{
 *     status: string,
 *     count: ?int,
 *     observed: int,
 *     reportedTotal: ?int,
 *     unresolvedReferences: int,
 *     unverifiedReferences: int,
 * }
 *
 * @psalm-type LibreFinanceImportSourcePreviewWorkspace = array{
 *     workspaceId: string,
 *     resources: array<string, LibreFinanceImportSourcePreviewResource>,
 * }
 *
 * @psalm-type LibreFinanceImportSourcePreview = array{
 *     format: string,
 *     providerId: string,
 *     sourceSystem: string,
 *     sourceVersion: string,
 *     cutoff: string,
 *     scope: string,
 *     sourceAttested: bool,
 *     complete: bool,
 *     readOnly: bool,
 *     limits: array{pageSize: int, maxPages: int, maxRecords: int, timeoutSeconds: int},
 *     workspacesStatus: string,
 *     workspacesObserved: int,
 *     capabilities: array<string, string>,
 *     inventory: list<LibreFinanceImportSourcePreviewWorkspace>,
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
 * @psalm-type LibreFinanceImportOpeningBalances = array{
 *     posted: int,
 *     replayed: int,
 *     zero: int,
 *     unresolved: list<array{accountId: int, reason: string}>,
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
 *         item: LibreFinanceImportCoverageKind,
 *         taxRule: LibreFinanceImportCoverageKind,
 *         bill: LibreFinanceImportCoverageKind,
 *         salesInvoice: LibreFinanceImportCoverageKind,
 *     },
 *     unsupportedSourceFields: array{item: list<string>, taxRule: list<string>, bill: list<string>, salesInvoice: list<string>},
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
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: ?int,
 *     sourceCurrency: ?string,
 *     currencyScaleVerified: bool,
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
 *     note: string,
 * }
 *
 * @psalm-type LibreFinanceImportContactAddress = array{
 *     line1?: string,
 *     line2?: string,
 *     city?: string,
 *     region?: string,
 *     postalCode?: string,
 *     country?: string,
 * }
 *
 * @psalm-type LibreFinanceImportContactProfile = array{
 *     contactPerson?: string,
 *     phone?: string,
 *     website?: string,
 *     billingAddress?: LibreFinanceImportContactAddress,
 *     shippingAddress?: LibreFinanceImportContactAddress,
 * }
 *
 * @psalm-type LibreFinanceImportRecord = array{
 *     kind: string,
 *     sourceId: string,
 *     status: string,
 *     profile?: LibreFinanceImportContactProfile,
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
 * @psalm-type LibreFinanceImportMappingRecord = array{
 *     kind: string,
 *     sourceId: string,
 *     state: string,
 *     contentHash: string,
 *     destinationId: int|null,
 *     disposition: string|null,
 *     reasons: list<string>,
 *     preserveOnly: list<string>,
 *     unmappedFields?: list<string>,
 * }
 *
 * @psalm-type LibreFinanceImportMappingPlan = array{
 *     format: string,
 *     source: array{system: string, companyId: string},
 *     destination: array{spaceId: int, companyId: int|null},
 *     cutoff: string|null,
 *     sourceHash: string,
 *     mappingRevision: string,
 *     planHash: string,
 *     total: int,
 *     counts: array{mapped: int, create_candidate: int, conflict: int, missing_relation: int, unavailable: int},
 *     records: list<LibreFinanceImportMappingRecord>,
 *     unavailableResources: list<array{resource: string, state: string, reason: string}>,
 *     ready: bool,
 *     writes: bool,
 *     applyHandoff: string,
 * }
 *
 * @psalm-type LibreFinanceImportAppliedItem = array{
 *     kind: string,
 *     sourceId: string,
 *     destinationId: int|null,
 *     result: string,
 *     reason: string|null,
 * }
 *
 * @psalm-type LibreFinanceImportApplied = array{
 *     created: int,
 *     skipped: int,
 *     total: int,
 *     sourceSystem: string,
 *     previewHash: string,
 *     complete: bool,
 *     replayed?: int,
 *     planHash?: string,
 *     offset?: int,
 *     nextOffset?: int,
 *     items?: list<LibreFinanceImportAppliedItem>,
 * }
 *
 * @psalm-type LibreFinanceImportPlannedApplied = array{
 *     created: int,
 *     skipped: int,
 *     replayed: int,
 *     total: int,
 *     sourceSystem: string,
 *     previewHash: string,
 *     complete: bool,
 *     planHash: string,
 *     offset: int,
 *     nextOffset?: int,
 *     items: list<LibreFinanceImportAppliedItem>,
 * }
 *
 * @psalm-type LibreFinanceImportReportItem = array{
 *     kind: string,
 *     sourceId: string,
 *     destinationId: int,
 *     targetPresent: bool,
 *     active: bool|null,
 *     parent: ?array{destinationId: int|null, sourceId: string|null, status: string},
 *     ledgerAccount: ?array{destinationId: int|null, sourceId: string|null, status: string},
 *     snapshotPresent: bool|null,
 * }
 *
 * @psalm-type LibreFinanceImportReport = array{
 *     format: string,
 *     source: array{system: string, companyId: string},
 *     kinds: array{
 *         company: LibreFinanceImportCoverageKind,
 *         contact: LibreFinanceImportCoverageKind,
 *         category: LibreFinanceImportCoverageKind,
 *         account: LibreFinanceImportCoverageKind,
 *         item: LibreFinanceImportCoverageKind,
 *         taxRule: LibreFinanceImportCoverageKind,
 *         bill: LibreFinanceImportCoverageKind,
 *         salesInvoice: LibreFinanceImportCoverageKind,
 *     },
 *     items: list<LibreFinanceImportReportItem>,
 *     nextAfterId: int|null,
 *     unresolvedResources: list<array{resource: string, state: string, reason: string}>,
 *     sourceInventoryVerified: bool,
 *     journalsCreated: bool,
 *     readOnly: bool,
 * }
 *
 * @psalm-type LibreFinanceHistoricalCollection = array{
 *     workspaceId: string,
 *     resource: string,
 *     status: string,
 *     known: bool,
 * }
 *
 * @psalm-type LibreFinanceHistoricalDestination = array{
 *     state: string,
 *     targetId: int|null,
 *     targetStatus: string|null,
 *     stagingExternalId: string|null,
 * }
 *
 * @psalm-type LibreFinanceHistoricalItem = array{
 *     workspaceId: string,
 *     resource: string,
 *     id: string,
 *     classification: string,
 *     counted: bool,
 *     inTotals: bool,
 *     sourceState: string,
 *     status: string|null,
 *     date: string|null,
 *     currency: string|null,
 *     scale: int|null,
 *     amountMinor: string|null,
 *     direction: string|null,
 *     accountSourceId: string|null,
 *     counterAccountSourceId: string|null,
 *     destinationAccountId: int|null,
 *     destination: LibreFinanceHistoricalDestination,
 *     eventKey: string,
 *     relatedIds: list<string>,
 *     allocation: ?array{state: string, allocatedMinor: string|null, remainingMinor: string|null, settlementIds: list<string>},
 *     evidence: list<string>,
 * }
 *
 * @psalm-type LibreFinanceHistoricalControlTotal = array{
 *     workspaceId: string,
 *     accountSourceId: string|null,
 *     destinationAccountId: int|null,
 *     currency: string,
 *     scale: int,
 *     inflowMinor: string,
 *     outflowMinor: string,
 *     netMinor: string,
 *     events: int,
 * }
 *
 * @psalm-type LibreFinanceHistoricalRelationshipPreview = array{
 *     format: string,
 *     source: array{system: string, instanceId: string},
 *     snapshotId: string,
 *     cutoff: string,
 *     bundleStatus: string,
 *     complete: bool,
 *     planHash: string,
 *     collections: list<LibreFinanceHistoricalCollection>,
 *     counts: array{
 *         records: int,
 *         economicEvents: int,
 *         standaloneMovements: int,
 *         documentSettlements: int,
 *         transferLegs: int,
 *         transfers: int,
 *         documents: int,
 *         reconciliations: int,
 *         bankEvidence: int,
 *     },
 *     controlTotals: list<LibreFinanceHistoricalControlTotal>,
 *     controlTotalCheck: array{status: string, scopes: int, differences: int},
 *     evidenceSummary: list<array{code: string, count: int}>,
 *     items: list<LibreFinanceHistoricalItem>,
 *     total: int,
 *     offset: int,
 *     nextOffset: int|null,
 *     readOnly: bool,
 *     postingCreated: bool,
 *     paymentCreated: bool,
 *     reconciliationCreated: bool,
 *     sourceActivated: bool,
 * }
 *
 * @psalm-type LibreFinanceSourceBinding = array{
 *     spaceId: int,
 *     system: string,
 *     sourceCompanyId: string,
 *     instanceId: string,
 *     evidenceDigest: string,
 *     revision: int,
 *     confirmedBy: string,
 *     confirmedAt: int,
 *     status: string,
 *     created: bool,
 *     journalCreated: bool,
 *     paymentCreated: bool,
 *     reconciliationCreated: bool,
 *     settlementCreated: bool,
 *     recordsRewritten: bool,
 * }
 *
 * @psalm-type LibreFinanceNeutralImportCoverage = array{
 *     resource: string,
 *     status: string,
 *     declaredCount: int|null,
 *     state: string,
 *     reason: string|null,
 * }
 *
 * @psalm-type LibreFinanceNeutralImportDiagnostic = array{
 *     code: string,
 *     resource: string,
 *     recordId: string|null,
 *     field: string|null,
 *     detail: string|null,
 * }
 *
 * @psalm-type LibreFinanceNeutralImportBatch = array{
 *     index: int,
 *     sha256: string,
 *     records: int,
 *     bytes: int,
 *     counts: array<string, int>,
 * }
 *
 * @psalm-type LibreFinanceNeutralImportReview = array{
 *     format: string,
 *     source: array{system: string, instanceId: string, workspaceId: string, bindingVerified: bool},
 *     destination: array{spaceId: int},
 *     manifestSha256: string,
 *     bundleStatus: string,
 *     mappingHash: string,
 *     coverage: list<LibreFinanceNeutralImportCoverage>,
 *     records: array<string, array{verified: int, mapped: int, withheld: int}>,
 *     controls: list<array{control: string, currency: string, scale: int, minor: string}>,
 *     diagnosticTotal: int,
 *     diagnosticsTruncated: bool,
 *     diagnostics: list<LibreFinanceNeutralImportDiagnostic>,
 *     batches: list<LibreFinanceNeutralImportBatch>,
 *     writes: bool,
 * }
 *
 * @psalm-type LibreFinanceNeutralCurrencyInventoryCount = array{
 *     source: string,
 *     resource: string,
 *     currency: string|null,
 *     scale: int|null,
 *     classification: string,
 *     records: int,
 *     entries: int,
 * }
 *
 * @psalm-type LibreFinanceNeutralCurrencyInventoryRow = array{
 *     source: string,
 *     resource: string,
 *     recordId: string,
 *     currency: string|null,
 *     scale: int|null,
 *     classification: string,
 *     entries: int,
 *     detail: string|null,
 * }
 *
 * @psalm-type LibreFinanceNeutralCurrencyInventory = array{
 *     format: string,
 *     source: array{system: string, instanceId: string, workspaceId: string, bindingVerified: bool},
 *     destination: array{spaceId: int},
 *     manifestSha256: string,
 *     mappingHash: string,
 *     registryVersion: int,
 *     coverage: list<LibreFinanceNeutralImportCoverage>,
 *     evidenceComplete: bool,
 *     unavailableResources: list<string>,
 *     totals: array{records: int, entries: int},
 *     classes: array<string, int>,
 *     counts: list<LibreFinanceNeutralCurrencyInventoryCount>,
 *     total: int,
 *     returned: int,
 *     offset: int,
 *     nextOffset: int|null,
 *     truncated: bool,
 *     rows: list<LibreFinanceNeutralCurrencyInventoryRow>,
 *     inventoryHash: string,
 *     writes: bool,
 * }
 *
 * @psalm-type LibreFinanceStagedCurrencyInventoryCount = array{
 *     resource: string,
 *     currency: string|null,
 *     scale: int|null,
 *     classification: string,
 *     records: int,
 *     entries: int,
 * }
 *
 * @psalm-type LibreFinanceStagedCurrencyInventoryRow = array{
 *     ordinal: int,
 *     recordId: string,
 *     sha256: string,
 *     state: string,
 *     currency: string|null,
 *     scale: int|null,
 *     classification: string,
 *     entries: int,
 *     detail: string|null,
 * }
 *
 * @psalm-type LibreFinanceStagedCurrencyInventory = array{
 *     format: string,
 *     scope: string,
 *     authority: string,
 *     capture: array{id: string, state: string, chainSha256: string, cutoff: string, source: array{system: string, instanceId: string, workspaceId: string}},
 *     registryVersion: int,
 *     resource: string,
 *     resourceCount: int,
 *     resourceCounts: array<string, int>,
 *     unavailableResources: list<string>,
 *     after: int,
 *     returned: int,
 *     firstOrdinal: int|null,
 *     lastOrdinal: int|null,
 *     nextAfter: int|null,
 *     resourceExhausted: bool,
 *     aggregateComplete: bool,
 *     totals: array{records: int, entries: int},
 *     classes: array<string, int>,
 *     counts: list<LibreFinanceStagedCurrencyInventoryCount>,
 *     rows: list<LibreFinanceStagedCurrencyInventoryRow>,
 *     inventoryHash: string,
 *     sourceAttested: bool,
 *     applyAuthorized: bool,
 *     writes: bool,
 * }
 *
 * @psalm-type LibreFinanceNeutralImportPlan = array{
 *     batchIndex: int,
 *     batchCount: int,
 *     batchSha256: string,
 *     mappingHash: string,
 *     binding: string,
 *     plan: LibreFinanceImportMappingPlan,
 * }
 *
 * @psalm-type LibreFinanceNeutralEffectUnresolved = array{
 *     resource: string,
 *     recordId: string,
 *     reasons: list<string>,
 * }
 *
 * @psalm-type LibreFinanceNeutralEffectsPlan = array{
 *     format: string,
 *     mappingHash: string,
 *     effectsHash: string,
 *     effects: ?array{
 *         movements: list<array{sourceId: string, accountSourceId: string, type: string, bookingDate: string, amountMinor: int, currency: string, description: string, categorySourceId?: string, counterAccountCode?: string}>,
 *         transfers: list<array{sourceId: string, fromAccountSourceId: string, toAccountSourceId: string, bookingDate: string, amountMinor: int, currency: string, description: string}>,
 *         settlements: list<array{sourceId: string, documentSourceId: string, paymentSourceId: string, accountSourceId: string, journalId: ?int, counteraccount: string, bookingDate: string, amountMinor: int, currency: string, scale: int, paymentDate?: string}>,
 *         reconciliations: list<array{sourceId: string, movementSourceId: string, journalId: ?int, evidence: string, bookingDate: string, amountMinor: int, currency: string, paymentSourceId?: string}>,
 *         unresolved: list<LibreFinanceNeutralEffectUnresolved>,
 *         controls: list<array{control: string, currency: string, scale: int, minor: string}>,
 *         closings?: list<LibreFinanceStatementClosingEffect>,
 *         memberCapital?: list<LibreFinanceMemberCapitalEffect>,
 *     },
 *     writes: bool,
 * }
 *
 * @psalm-type LibreFinanceNeutralEffectsApplied = array{
 *     format: string,
 *     mappingHash: string,
 *     effectsHash: string,
 *     result: array{
 *         movements: array{created: int, skipped: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         transfers: array{created: int, skipped: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         settlements: array{applied: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         reconciliations: array{applied: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         closings?: array{created: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         memberCapital?: array{created: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *     },
 *     unresolved: list<LibreFinanceNeutralEffectUnresolved>,
 * }
 *
 * @psalm-type LibreFinanceNeutralAttachmentEntry = array{
 *     recordId: string,
 *     originId: ?string,
 *     subjectType: ?string,
 *     subjectId: ?string,
 *     role: ?string,
 *     fileId: ?int,
 *     status: 'verified'|'missing'|'mismatch'|'unsupported',
 *     reasons: list<string>,
 *     size: ?int,
 *     sha256: ?string,
 *     observedSize: ?int,
 *     observedSha256: ?string,
 *     expectedRevision: ?string,
 * }
 *
 * @psalm-type LibreFinanceNeutralAttachmentsPlan = array{
 *     format: string,
 *     digest: string,
 *     workspaceRevision: string,
 *     summary: array{verified: int, missing: int, mismatch: int, unsupported: int},
 *     entries: list<LibreFinanceNeutralAttachmentEntry>,
 *     writes: bool,
 * }
 *
 * @psalm-type LibreFinanceNeutralAttachmentLinkResult = array{
 *     recordId: string,
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 *     result: 'linked'|'refused',
 *     evidence?: LibreFinanceEvidence|LibreFinanceEvidenceRedacted,
 *     error?: string,
 * }
 *
 * @psalm-type LibreFinanceNeutralAttachmentsLinked = array{
 *     format: string,
 *     digest: string,
 *     linked: int,
 *     skipped: int,
 *     results: list<LibreFinanceNeutralAttachmentLinkResult>,
 * }
 *
 * @psalm-type LibreFinanceStatementClosingEffect = array{
 *     sourceId: string,
 *     accountSourceId: string,
 *     periodFrom: ?string,
 *     periodThrough: string,
 *     closingMinor: int,
 *     currency: string,
 *     reconciled: bool,
 *     sourceDeletedAt: ?string,
 * }
 *
 * @psalm-type LibreFinanceStatementClosing = array{
 *     id: int,
 *     periodFrom: ?string,
 *     periodThrough: string,
 *     closingMinor: int,
 *     currency: string,
 *     reconciled: bool,
 *     archived: bool,
 *     sourceDeletedAt: ?string,
 *     ledgerMinor: ?int,
 *     differenceMinor: ?int,
 *     status: 'matched'|'difference'|'unknown',
 * }
 *
 * @psalm-type LibreFinanceMemberCapitalEffect = array{
 *     sourceId: string,
 *     contactSourceId: string,
 *     asOf: string,
 *     subscribedMinor: int,
 *     paidInMinor: int,
 *     currency: string,
 *     subscribedAccountCode: string,
 *     unpaidAccountCode: string,
 *     counterAccountCode: string,
 * }
 *
 * @psalm-type LibreFinanceMemberCapitalPosition = array{
 *     id: int,
 *     contactId: int,
 *     contactName: ?string,
 *     asOf: string,
 *     subscribedMinor: string,
 *     paidInMinor: string,
 *     unpaidMinor: string,
 *     currency: string,
 *     journalId: int,
 *     sourceSystem: string,
 * }
 *
 * @psalm-type LibreFinanceMemberCapitalPositionList = array{
 *     currency: string,
 *     currencyPrecision: ?int,
 *     positions: list<LibreFinanceMemberCapitalPosition>,
 *     hasMore: bool,
 *     nextCursor: ?int,
 *     totals: array{count: int, subscribedMinor: string, paidInMinor: string, unpaidMinor: string},
 * }
 *
 * @psalm-type LibreFinanceStatementClosingList = array{
 *     accountId: int,
 *     currency: string,
 *     currencyPrecision: int,
 *     closings: list<LibreFinanceStatementClosing>,
 *     truncated: bool,
 * }
 *
 * @psalm-type LibreFinanceStagedEffectsReview = array{
 *     format: string,
 *     captureId: string,
 *     resource: string,
 *     after: int,
 *     nextAfter: int|null,
 *     verified: int,
 *     mapped: int,
 *     withheld: int,
 *     diagnostics: list<LibreFinanceNeutralImportDiagnostic>,
 *     mappingHash: string,
 *     evidenceDigest: string,
 *     cutoffDay: string,
 *     effects: array{
 *         movements: list<array{sourceId: string, accountSourceId: string, type: string, bookingDate: string, amountMinor: int, currency: string, description: string, categorySourceId?: string, counterAccountCode?: string}>,
 *         transfers: list<array{sourceId: string, fromAccountSourceId: string, toAccountSourceId: string, bookingDate: string, amountMinor: int, currency: string, description: string}>,
 *         unresolved: list<LibreFinanceNeutralEffectUnresolved>,
 *         closings?: list<LibreFinanceStatementClosingEffect>,
 *         memberCapital?: list<LibreFinanceMemberCapitalEffect>,
 *     },
 *     counts: array{movements: int, transfers: int, unresolved: int, closings?: int, memberCapital?: int},
 *     sourceAttested: bool,
 *     writes: bool,
 *     applyAuthorized: bool,
 * }
 *
 * @psalm-type LibreFinanceStagedEffectsPlan = array{
 *     format: string,
 *     captureId: string,
 *     resource: string,
 *     after: int,
 *     nextAfter: int|null,
 *     verified: int,
 *     mapped: int,
 *     withheld: int,
 *     diagnostics: list<LibreFinanceNeutralImportDiagnostic>,
 *     mappingHash: string,
 *     evidenceDigest: string,
 *     cutoffDay: string,
 *     effects: array{
 *         movements: list<array{sourceId: string, accountSourceId: string, type: string, bookingDate: string, amountMinor: int, currency: string, description: string, categorySourceId?: string, counterAccountCode?: string}>,
 *         transfers: list<array{sourceId: string, fromAccountSourceId: string, toAccountSourceId: string, bookingDate: string, amountMinor: int, currency: string, description: string}>,
 *         unresolved: list<LibreFinanceNeutralEffectUnresolved>,
 *         closings?: list<LibreFinanceStatementClosingEffect>,
 *         memberCapital?: list<LibreFinanceMemberCapitalEffect>,
 *     },
 *     counts: array{movements: int, transfers: int, unresolved: int, closings?: int, memberCapital?: int},
 *     sourceAttested: bool,
 *     writes: bool,
 *     applyAuthorized: bool,
 *     plan: array{effectsHash: string, movements: int, transfers: int, unresolved: int, ready: bool, closings?: int, memberCapital?: int},
 * }
 *
 * @psalm-type LibreFinanceStagedEffectsApplied = array{
 *     format: string,
 *     captureId: string,
 *     resource: string,
 *     after: int,
 *     nextAfter: int|null,
 *     verified: int,
 *     mapped: int,
 *     withheld: int,
 *     diagnostics: list<LibreFinanceNeutralImportDiagnostic>,
 *     mappingHash: string,
 *     evidenceDigest: string,
 *     cutoffDay: string,
 *     effects: array{
 *         movements: list<array{sourceId: string, accountSourceId: string, type: string, bookingDate: string, amountMinor: int, currency: string, description: string, categorySourceId?: string, counterAccountCode?: string}>,
 *         transfers: list<array{sourceId: string, fromAccountSourceId: string, toAccountSourceId: string, bookingDate: string, amountMinor: int, currency: string, description: string}>,
 *         unresolved: list<LibreFinanceNeutralEffectUnresolved>,
 *         closings?: list<LibreFinanceStatementClosingEffect>,
 *         memberCapital?: list<LibreFinanceMemberCapitalEffect>,
 *     },
 *     counts: array{movements: int, transfers: int, unresolved: int, closings?: int, memberCapital?: int},
 *     sourceAttested: bool,
 *     writes: bool,
 *     applyAuthorized: bool,
 *     result: array{
 *         movements: array{created: int, skipped: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         transfers: array{created: int, skipped: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         ledger: array{posted: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         closings?: array{created: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *         memberCapital?: array{created: int, replayed: int, unresolved: list<array{sourceId: string, reason: string}>},
 *     },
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
 *     functional_balance_minor: int,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 *     kind: string,
 *     parent_id: ?int,
 *     nature: string,
 *     nature_override: ?string,
 *     rollup_minor: ?int,
 *     rollup_minor_exact: string,
 * }
 *
 * @psalm-type LibreFinanceAccountScheme = array{
 *     id: string,
 *     label: string,
 *     appId: string,
 * }
 *
 * @psalm-type LibreFinanceAccountSchemeList = array{
 *     schemes: list<LibreFinanceAccountScheme>,
 * }
 *
 * @psalm-type LibreFinanceAccountMapping = array{
 *     id: int,
 *     accountId: int,
 *     scheme: string,
 *     schemeInstalled: bool,
 *     code: string,
 *     codeLabel: ?string,
 *     validFrom: string,
 *     validThrough: ?string,
 * }
 *
 * @psalm-type LibreFinanceAccountMappingList = array{
 *     mappings: list<LibreFinanceAccountMapping>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceAccountMappingDeleted = array{
 *     deleted: bool,
 *     id: int,
 * }
 *
 * @psalm-type LibreFinanceAccountMappingGap = array{
 *     id: int,
 *     code: string,
 *     name: string,
 * }
 *
 * @psalm-type LibreFinanceAccountMappingCompleteness = array{
 *     scheme: string,
 *     date: string,
 *     leafAccounts: int,
 *     mapped: int,
 *     unmapped: list<LibreFinanceAccountMappingGap>,
 * }
 *
 * @psalm-type LibreFinanceAccountNature = array{
 *     id: int,
 *     nature: string,
 *     natureOverride: ?string,
 * }
 *
 * @psalm-type LibreFinanceFiscalDocumentSource = array{
 *     id: string,
 *     label: string,
 *     appId: string,
 * }
 *
 * @psalm-type LibreFinanceFiscalDocumentSourceList = array{
 *     sources: list<LibreFinanceFiscalDocumentSource>,
 * }
 *
 * @psalm-type LibreFinanceFiscalDocumentTax = array{
 *     tax: string,
 *     baseMinor: int,
 *     amountMinor: int,
 *     rate: ?string,
 *     withheld: bool,
 *     situation: ?string,
 *     classification: ?string,
 * }
 *
 * @psalm-type LibreFinanceFiscalDocument = array{
 *     key: string,
 *     model: string,
 *     direction: 'outbound'|'inbound',
 *     status: 'authorized'|'cancelled'|'replaced',
 *     number: string,
 *     issuedAt: int,
 *     competence: string,
 *     issuerTaxId: string,
 *     counterpartyTaxId: ?string,
 *     totalMinor: int,
 *     currency: string,
 *     invoiceId: ?int,
 *     taxes: list<LibreFinanceFiscalDocumentTax>,
 * }
 *
 * @psalm-type LibreFinanceFiscalDocumentPage = array{
 *     source: string,
 *     from: string,
 *     to: string,
 *     documents: list<LibreFinanceFiscalDocument>,
 *     nextAfterKey: ?string,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingLine = array{
 *     accountId: int,
 *     code: string,
 *     name: string,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingShare = array{
 *     accountId: int,
 *     code: string,
 *     name: string,
 *     amountMinor: int,
 *     basisPoints: int,
 *     targetMinor: int,
 *     postedMinor: int,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingUnresolved = array{
 *     accountId: int,
 *     code: string,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingBlocker = array{
 *     kind: string,
 *     id: int,
 *     reference: string,
 *     date: string,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingPreview = array{
 *     yearId: int,
 *     yearLabel: string,
 *     endsOn: string,
 *     currency: string,
 *     netResultMinor: int,
 *     lines: list<LibreFinanceYearEndClosingLine>,
 *     shares: list<LibreFinanceYearEndClosingShare>,
 *     remainder: LibreFinanceYearEndClosingLine,
 *     remainingAccounts: int,
 *     finalStep: bool,
 *     unresolved: list<LibreFinanceYearEndClosingUnresolved>,
 *     blockers: list<LibreFinanceYearEndClosingBlocker>,
 *     blockerCount: int,
 *     canConfirm: bool,
 *     previewHash: string,
 * }
 *
 * @psalm-type LibreFinanceYearEndClosingResult = array{
 *     journalId: int,
 *     replayed: bool,
 *     previewHash: string,
 * }
 *
 * @psalm-type LibreFinanceAccrualSettings = array{
 *     enabled: bool,
 *     startOn: ?string,
 *     receivableAccountId: ?int,
 *     payableAccountId: ?int,
 *     salesTaxAccountId: ?int,
 *     withheldAssetAccountId: ?int,
 *     withheldDebtAccountId: ?int,
 *     openingAccountId: ?int,
 *     version: int,
 *     pending: int,
 * }
 *
 * @psalm-type LibreFinanceAccrualPending = array{
 *     invoiceId: int,
 *     number: string,
 *     kind: string,
 *     status: string,
 *     issueOn: string,
 *     totalMinor: int,
 *     currency: string,
 *     contactName: ?string,
 *     categoryId: ?int,
 *     reason: string,
 * }
 *
 * @psalm-type LibreFinanceAccrualPendingPage = array{
 *     items: list<LibreFinanceAccrualPending>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceAccrualPosting = array{
 *     posted: int,
 *     failed: list<array{invoiceId: int, reason: string}>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceBalanceSheetAccount = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     kind: string,
 *     parentId: ?int,
 *     depth: int,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinanceBalanceSheetSection = array{
 *     totalMinor: int,
 *     accounts: list<LibreFinanceBalanceSheetAccount>,
 * }
 *
 * @psalm-type LibreFinanceBalanceSheet = array{
 *     currency: string,
 *     currencyPrecision: int,
 *     date: string,
 *     sections: array{asset: LibreFinanceBalanceSheetSection, liability: LibreFinanceBalanceSheetSection, equity: LibreFinanceBalanceSheetSection, memorandum: LibreFinanceBalanceSheetSection, other: LibreFinanceBalanceSheetSection},
 *     unclosedResultMinor: int,
 *     liabilitiesAndEquityMinor: int,
 *     differenceMinor: int,
 *     balanced: bool,
 * }
 *
 * @psalm-type LibreFinanceIncomeStatement = array{
 *     currency: string,
 *     currencyPrecision: int,
 *     from: string,
 *     to: string,
 *     sections: array{revenue: LibreFinanceBalanceSheetSection, expense: LibreFinanceBalanceSheetSection},
 *     netResultMinor: int,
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
 *     kind: string,
 *     parent_id: ?int,
 *     institution_name?: string|null,
 *     institution_code?: string|null,
 *     branch_number?: string|null,
 *     account_number?: string|null,
 *     account_type?: string|null,
 *     iban?: string|null,
 *     swift_bic?: string|null,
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
 *     kind: string,
 *     parent_id: ?int,
 *     institution_name?: string|null,
 *     institution_code?: string|null,
 *     branch_number?: string|null,
 *     account_number?: string|null,
 *     account_type?: string|null,
 *     iban?: string|null,
 *     swift_bic?: string|null,
 * }
 *
 * @psalm-type LibreFinanceAccountKindChanged = array{
 *     id: int,
 *     kind: string,
 * }
 *
 * @psalm-type LibreFinanceAccountMoved = array{
 *     id: int,
 *     parent_id: ?int,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplateSummary = array{
 *     id: string,
 *     version: int,
 *     appId: string,
 *     label: ?string,
 *     accountCount: int,
 *     groupCount: int,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplateList = array{
 *     templates: list<LibreFinanceAccountTemplateSummary>,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplateMapping = array{
 *     scheme: string,
 *     code: string,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplateAccount = array{
 *     code: string,
 *     name: string,
 *     class: string,
 *     kind: string,
 *     parent: ?string,
 *     is_bank: bool,
 *     space_id: ?int,
 *     nature: ?string,
 *     mappings: list<LibreFinanceAccountTemplateMapping>,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplatePreview = array{
 *     template_id: string,
 *     version: int,
 *     create: list<LibreFinanceAccountTemplateAccount>,
 *     unchanged: list<string>,
 *     requires_confirmation: bool,
 *     digest: string,
 * }
 *
 * @psalm-type LibreFinanceAccountTemplateApplied = array{
 *     templateId: string,
 *     version: int,
 *     created: list<string>,
 *     unchanged: list<string>,
 *     mapped: int,
 * }
 *
 * @psalm-type LibreFinanceOpeningBalanceLine = array{
 *     accountId: int,
 *     code: string,
 *     name: string,
 *     class: string,
 *     amountMinor: ?int,
 *     postingMinor: ?int,
 *     status: string,
 *     reason: ?string,
 * }
 *
 * @psalm-type LibreFinanceOpeningBalancePreview = array{
 *     currency: string,
 *     cutoffDate: string,
 *     counterpartAccountId: int,
 *     counterpartCode: string,
 *     counterpartName: string,
 *     counterpartPostingMinor: int,
 *     totalDebitMinor: int,
 *     totalCreditMinor: int,
 *     lines: list<LibreFinanceOpeningBalanceLine>,
 *     unresolvedCount: int,
 *     canConfirm: bool,
 *     previewHash: string,
 * }
 *
 * @psalm-type LibreFinanceOpeningBalanceConfirmed = array{
 *     journalId: int,
 *     replayed: bool,
 *     cutoffDate: string,
 *     previewHash: string,
 *     auditAction: string,
 *     auditEntityId: int,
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
 *     legKind?: string,
 *     originalCurrency?: string,
 *     originalScale?: int,
 *     originalMinor?: int,
 *     fxRateId?: int,
 *     fxRate?: string,
 *     fxEffectiveOn?: string,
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
 *     custom_fields: array<string, LibreFinanceNullableString|int|float|bool>|list<string>,
 *     postings: list<LibreFinanceJournalPosting>,
 * }
 *
 * @psalm-type LibreFinanceJournalCategoryUpdated = array{
 *     id: int,
 *     category_id: ?int,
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
 *     occurredAt: ?int,
 *     description: string,
 *     amountMinor: int,
 *     totalMinor?: int,
 *     paidMinor?: int,
 *     kind: string,
 *     state: string,
 *     counterparty: ?string,
 *     countsAsCash: bool,
 *     accountId: ?int,
 *     obligationId: ?int,
 *     invoiceId: ?int,
 *     categoryId: ?int,
 *     fromAccountId?: int,
 *     toAccountId?: int,
 *     customFields: LibreFinanceCustomFieldValues,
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
 * Payment destination of a contact. pixKey, account, accountDigit and holderTaxId are null without
 * payees.read; masked and holderTaxIdMasked never show them in full.
 *
 * @psalm-type LibreFinancePayeeVerification = array{
 *     verifiedAt: int,
 *     holderName: ?string,
 *     provider: ?string,
 *     taxIdMatch: ?bool,
 * }
 *
 * @psalm-type LibreFinancePayeeDestination = array{
 *     id: int,
 *     contactId: int,
 *     method: string,
 *     keyType: ?string,
 *     pixKey: ?string,
 *     ispb: ?string,
 *     bankCode: ?string,
 *     branch: ?string,
 *     account: ?string,
 *     accountDigit: ?string,
 *     accountType: ?string,
 *     holderName: ?string,
 *     holderTaxId: ?string,
 *     holderTaxIdMasked: ?string,
 *     masked: string,
 *     preferred: bool,
 *     verification: ?LibreFinancePayeeVerification,
 *     source: string,
 *     status: string,
 *     confirmedAt: ?int,
 *     confirmedBy: ?string,
 *     rejectedBy: ?string,
 *     rejectionReason: ?string,
 *     preferenceRequested: bool,
 *     createdBy: string,
 *     createdAt: int,
 *     updatedAt: int,
 *     archivedAt: ?int,
 * }
 *
 * @psalm-type LibreFinancePayeeDestinationList = array{
 *     destinations: list<LibreFinancePayeeDestination>,
 *     full: bool,
 *     canManage: bool,
 * }
 *
 * @psalm-type LibreFinancePayeeDestinationPending = array{
 *     contactName: string,
 *     destination: LibreFinancePayeeDestination,
 * }
 *
 * @psalm-type LibreFinancePayeeDestinationPendingList = array{
 *     destinations: list<LibreFinancePayeeDestinationPending>,
 *     canManage: bool,
 * }
 *
 * Portal form of a payment destination: masked values only.
 * @psalm-type LibreFinancePortalPayeeDestination = array{
 *     id: int,
 *     method: string,
 *     keyType: ?string,
 *     bankCode: ?string,
 *     ispb: ?string,
 *     branch: ?string,
 *     accountType: ?string,
 *     holderName: ?string,
 *     holderTaxIdMasked: ?string,
 *     masked: string,
 *     preferred: bool,
 *     preferenceRequested: bool,
 *     status: string,
 *     sentByMember: bool,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinancePortalPayeeDestinationList = array{
 *     destinations: list<LibreFinancePortalPayeeDestination>,
 *     maxPending: int,
 * }
 *
 * Workspace and environment authority, catalogue and related endpoints (#187).
 * Custom-field values are keyed by the custom-field identifier (as a string).
 * PHP encodes an empty map as `[]`; clients must accept an empty list there.
 *
 * @psalm-type LibreFinanceNullableString = ?string
  *
  * @psalm-type LibreFinanceCustomValues = array<string, LibreFinanceNullableString|bool|int>|list<string>
  *
  * Request-only form: a map keyed by field identifier, never a list.
  * @psalm-type LibreFinanceCustomValuesInput = array<string, LibreFinanceNullableString|bool|int>
 *
 * @psalm-type LibreFinanceCategory = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     kind: string,
 *     parent_id: ?int,
 *     account_id: ?int,
 *     effective_account_id: ?int,
 *     active: bool,
 *     color: string,
 * }
 *
 * @psalm-type LibreFinanceCategoryList = array{
 *     categories: list<LibreFinanceCategory>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCategoryUpdated = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     kind: string,
 *     parent_id: ?int,
 *     account_id: ?int,
 *     effective_account_id: ?int,
 *     color: string,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinanceCategoryDeleted = array{
 *     id: int,
 *     deleted: bool,
 * }
 *
 * @psalm-type LibreFinanceDimensionDefinition = array{
 *     id: string,
 *     code: string,
 *     label: string,
 *     status: string,
 *     revision: int,
 * }
 *
 * @psalm-type LibreFinanceDimensionDefinitionPage = array{
 *     definitions: list<LibreFinanceDimensionDefinition>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceDimensionValue = array{
 *     id: string,
 *     code: string,
 *     label: string,
 *     parentId: ?string,
 *     status: string,
 *     revision: int,
 *     effectiveFrom: ?string,
 *     effectiveTo: ?string,
 *     definitionId?: string,
 *     selectable?: bool,
 * }
 *
 * @psalm-type LibreFinanceDimensionValueEntry = array{
 *     id: string,
 *     code: string,
 *     label: string,
 *     parentId: ?string,
 *     status: string,
 *     revision: int,
 *     effectiveFrom: ?string,
 *     effectiveTo: ?string,
 *     definitionId?: string,
 *     selectable: bool,
 * }
 *
 * @psalm-type LibreFinanceDimensionValuePage = array{
 *     values: list<LibreFinanceDimensionValueEntry>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinancePostingAllocationInput = array{
 *     legIndex: int,
 *     definitionId: int,
 *     valueId: int,
 *     amountMinor: int,
 * }
 *
 * @psalm-type LibreFinancePostingAllocation = array{
 *     id: int,
 *     journalId: int,
 *     postingId: int,
 *     definitionId: string,
 *     definitionCode: string,
 *     valueId: string,
 *     valueCode: string,
 *     valueLabel: string,
 *     valueRevision: int,
 *     amountMinor: int,
 *     reversalOfId: ?int,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinancePostingAllocationPage = array{
 *     allocations: list<LibreFinancePostingAllocation>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCompany = array{
 *     id: int,
 *     legal_name: string,
 *     trade_name: ?string,
 *     country: string,
 *     tax_id: ?string,
 *     municipal_registration: ?string,
 *     state_registration: ?string,
 *     logo_version: ?int,
 *     active: bool,
 *     created_at: int,
 *     updated_at: int,
 *     contact_email: ?string,
 *     contact_phone: ?string,
 *     website: ?string,
 *     address_line1: ?string,
 *     address_line2: ?string,
 *     city: ?string,
 *     region: ?string,
 *     postal_code: ?string,
 *     brand_color: ?string,
 *     custom_fields: LibreFinanceCustomValues,
 * }
 *
 * @psalm-type LibreFinanceCompanyList = array{
 *     companies: list<LibreFinanceCompany>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCompanyCreated = array{
 *     id: int,
 *     legal_name: string,
 *     trade_name: ?string,
 *     country: string,
 *     tax_id: ?string,
 *     municipal_registration: ?string,
 *     state_registration: ?string,
 *     brand_color: string,
 *     contact_email?: string|null,
 *     contact_phone?: string|null,
 *     website?: string|null,
 *     address_line1?: string|null,
 *     address_line2?: string|null,
 *     city?: string|null,
 *     region?: string|null,
 *     postal_code?: string|null,
 *     active: bool,
 *     custom_fields: LibreFinanceCustomValues,
 *     logo_version: ?int,
 *     created_at: int,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinanceCompanyUpdated = array{
 *     id: int,
 *     legal_name: string,
 *     trade_name: ?string,
 *     country: string,
 *     tax_id: ?string,
 *     municipal_registration: ?string,
 *     state_registration: ?string,
 *     contact_email?: string|null,
 *     contact_phone?: string|null,
 *     website?: string|null,
 *     address_line1?: string|null,
 *     address_line2?: string|null,
 *     city?: string|null,
 *     region?: string|null,
 *     postal_code?: string|null,
 *     brand_color?: string,
 *     active: bool,
 *     custom_fields: LibreFinanceCustomValues,
 *     updated_at: int,
 * }
 *
 * @psalm-type LibreFinanceCompanyLogo = array{
 *     companyId: int,
 *     logoVersion: ?int,
 * }
 *
 * @psalm-type LibreFinanceEvidence = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     evidenceId: string,
 *     subjectType: string,
 *     subjectId: string,
 *     fileId: int,
 *     versionId: string,
 *     sha256: string,
 *     kind: 'original'|'derivative',
 *     derivativeId: ?string,
 *     state: 'active',
 *     status: 'available'|'unavailable'|'unverified',
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceEvidenceRedacted = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     evidenceId: string,
 *     state: 'active'|'revoked',
 *     status: 'unavailable',
 * }
 *
 * @psalm-type LibreFinanceEvidenceRevoked = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     evidenceId: string,
 *     state: 'revoked',
 *     status: 'unavailable',
 * }
 *
 * @psalm-type LibreFinanceEvidencePreviewItem = array{
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 * }
 *
 * @psalm-type LibreFinanceEvidenceConfirmItem = array{
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 *     expectedRevision: string,
 * }
 *
 * @psalm-type LibreFinanceEvidencePreviewEntry = array{
 *     index: int,
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 *     status: 'ok'|'missing'|'ambiguous'|'unavailable',
 *     versionId: ?string,
 *     sha256: ?string,
 *     expectedRevision: ?string,
 * }
 *
 * @psalm-type LibreFinanceEvidencePreviewSummary = array{
 *     ok: int,
 *     missing: int,
 *     ambiguous: int,
 *     unavailable: int,
 * }
 *
 * @psalm-type LibreFinanceEvidencePreview = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     workspaceRevision: string,
 *     summary: LibreFinanceEvidencePreviewSummary,
 *     entries: list<LibreFinanceEvidencePreviewEntry>,
 * }
 *
 * @psalm-type LibreFinanceEvidenceConfirmLinked = array{
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 *     result: 'linked',
 *     evidence: LibreFinanceEvidence|LibreFinanceEvidenceRedacted,
 * }
 *
 * @psalm-type LibreFinanceEvidenceConfirmRefused = array{
 *     fileId: int,
 *     subjectType: string,
 *     subjectId: string,
 *     result: 'refused',
 *     error: string,
 * }
 *
 * @psalm-type LibreFinanceEvidenceConfirmResult = LibreFinanceEvidenceConfirmLinked|LibreFinanceEvidenceConfirmRefused
 *
 * @psalm-type LibreFinanceEvidenceList = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     evidence: list<LibreFinanceEvidence|LibreFinanceEvidenceRedacted>,
 *     hasMore: bool,
 *     nextCursor: ?int,
 * }
 *
 * @psalm-type LibreFinanceEvidenceConfirm = array{
 *     contractVersion: int,
 *     spaceId: int,
 *     results: list<LibreFinanceEvidenceConfirmResult>,
 * }
 *
 * @psalm-type LibreFinanceBankAccountLogo = array{
 *     accountId: int,
 *     logoVersion: ?int,
 * }
 *
 * @psalm-type LibreFinanceContactAddress = array{
 *     line1: ?string,
 *     line2: ?string,
 *     city: ?string,
 *     region: ?string,
 *     postalCode: ?string,
 *     country: ?string,
 * }
 *
 * @psalm-type LibreFinanceContactProfile = array{
 *     contactPerson: ?string,
 *     phone: ?string,
 *     website: ?string,
 *     billingAddress: LibreFinanceContactAddress,
 *     shippingAddress: LibreFinanceContactAddress,
 * }
 *
 * @psalm-type LibreFinanceContact = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     email: ?string,
 *     tax_id: ?string,
 *     active: bool,
 *     logo_version: ?int,
 *     user_id: ?string,
 *     profile: LibreFinanceContactProfile,
 *     custom_fields: LibreFinanceCustomValues,
 * }
 *
 * @psalm-type LibreFinanceContactMerge = array{
 *     contact: LibreFinanceContact,
 *     mergedIds: list<int>,
 * }
 *
 * @psalm-type LibreFinanceContactLogo = array{
 *     contactId: int,
 *     logoVersion: ?int,
 * }
 *
 * @psalm-type LibreFinanceContactListEntry = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     email: ?string,
 *     tax_id: ?string,
 *     active: bool,
 *     logo_version: ?int,
 *     user_id: ?string,
 *     created_at: int|string,
 *     last_used_on: ?string,
 *     has_planned: bool,
 *     profile: LibreFinanceContactProfile,
 *     custom_fields: LibreFinanceCustomValues,
 * }
 *
 * @psalm-type LibreFinanceContactList = array{
 *     contacts: list<LibreFinanceContactListEntry>,
 *     nextAfterId: ?int,
 *     nextAfterKey: ?string,
 * }
 *
 * @psalm-type LibreFinanceItem = array{
 *     id: int,
 *     sku: string,
 *     name: string,
 *     kind: string,
 *     description: ?string,
 *     unit_price_minor: int,
 *     currency: string,
 *     active: bool,
 *     unit_code: ?string,
 *     unit_label: ?string,
 *     sale_price_minor: ?int,
 *     purchase_price_minor: ?int,
 *     pricing_mapping: string,
 *     custom_fields: LibreFinanceCustomValues,
 * }
 *
 * @psalm-type LibreFinanceItemList = array{
 *     items: list<LibreFinanceItem>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCustomField = array{
 *     id: int,
 *     entityKind: string,
 *     key: string,
 *     label: string,
 *     type: string,
 *     required: bool,
 *     active: bool,
 *     visible: bool,
 *     apiVisible: bool,
 *     help: ?string,
 *     sortOrder: int,
 *     columnSpan: int,
 *     options: list<string>,
 *     ownerApp: ?string,
 *     sectionLabel: ?string,
 *     appliesTo: string,
 *     defaultFrom: ?LibreFinanceCustomFieldDefault,
 * }
 *
 * @psalm-type LibreFinanceCustomFieldDefault = array{
 *     entity: string,
 *     key: string,
 *     fieldId?: ?int,
 * }
 *
 * @psalm-type LibreFinanceCustomFieldValuesUpdated = array{
 *     entityKind: string,
 *     entityId: int,
 *     customFields: LibreFinanceCustomFieldValues,
 * }
 *
 * @psalm-type LibreFinanceCustomFieldList = array{
 *     fields: list<LibreFinanceCustomField>,
 *     entityKind: string,
 *     supportedEntities: list<string>,
 *     supportedTypes: list<string>,
 * }
 *
 * @psalm-type LibreFinanceDashboardWidget = array{
 *     id: string,
 *     width: int,
 *     visible: bool,
 * }
 *
 * @psalm-type LibreFinanceListColumn = array{
 *     key: string,
 *     visible: bool,
 * }
 *
 * @psalm-type LibreFinanceListPreference = array{
 *     columns: list<LibreFinanceListColumn>,
 *     sortKey: string,
 *     sortDirection: string,
 *     filters: array<string, string>,
 * }
 *
 * @psalm-type LibreFinanceListPreferences = array{
 *     lists: array<string, LibreFinanceListPreference>,
 * }
 *
 * @psalm-type LibreFinanceDashboardLayout = array{
 *     widgets: list<LibreFinanceDashboardWidget>,
 * }
 *
 * @psalm-type LibreFinanceDashboardProfile = array{
 *     profile: string,
 *     widgets: list<LibreFinanceDashboardWidget>,
 *     isDefault: bool,
 * }
 *
 * @psalm-type LibreFinanceDashboardProfiles = array{
 *     profiles: list<LibreFinanceDashboardProfile>,
 * }
 *
 * @psalm-type LibreFinanceModule = array{
 *     id: string,
 *     name: string,
 *     description: string,
 *     requiredRole: string,
 *     contractVersion: int,
 *     enabled: bool,
 *     blockedByPolicy: bool,
 *     url: string,
 * }
 *
 * @psalm-type LibreFinanceModuleList = array{
 *     modules: list<LibreFinanceModule>,
 * }
 *
 * @psalm-type LibreFinanceModuleToggled = array{
 *     id: string,
 *     enabled: bool,
 *     blockedByPolicy: bool,
 * }
 *
 * @psalm-type LibreFinanceSearchContact = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinanceSearchCategory = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     kind: string,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinanceSearchItem = array{
 *     id: int,
 *     sku: string,
 *     name: string,
 *     kind: string,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinanceSearchResults = array{
 *     query: string,
 *     type: string,
 *     results: array{
 *         contacts?: list<LibreFinanceSearchContact>,
 *         categories?: list<LibreFinanceSearchCategory>,
 *         items?: list<LibreFinanceSearchItem>,
 *     },
 *     limitPerType: int,
 * }
 *
 * @psalm-type LibreFinanceSpace = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     role: string,
 *     accent_color: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 *     timezone: string,
 *     timezoneSource: 'space'|'owner'|'instance',
 *     timezoneSetting: ?string,
 *     contactRecentYears: int,
 * }
 *
 * @psalm-type LibreFinanceSpaceContactRecency = array{
 *     id: int,
 *     contactRecentYears: int,
 * }
 *
 * @psalm-type LibreFinanceSpaceTimeZone = array{
 *     id: int,
 *     timezone: string,
 *     timezoneSource: 'space'|'owner'|'instance',
 *     timezoneSetting: ?string,
 * }
 *
 * @psalm-type LibreFinanceCreatableCurrency = array{
 *     code: string,
 *     precision: int,
 * }
 *
 * @psalm-type LibreFinanceSpaceList = array{
 *     spaces: list<LibreFinanceSpace>,
 *     creatableCurrencies: list<LibreFinanceCreatableCurrency>,
 * }
 *
 * @psalm-type LibreFinanceArchivedSpace = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     role: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 * }
 *
 * @psalm-type LibreFinanceArchivedSpaceList = array{
 *     spaces: list<LibreFinanceArchivedSpace>,
 * }
 *
 * @psalm-type LibreFinanceSpaceCreated = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     currency: string,
 *     accent_color: string,
 *     role: string,
 * }
 *
 * @psalm-type LibreFinanceSpaceRenamed = array{
 *     id: int,
 *     name: string,
 *     accent_color: ?string,
 *     archived: bool,
 * }
 *
 * @psalm-type LibreFinanceSpaceArchiveState = array{
 *     id: int,
 *     name: string,
 *     archived: bool,
 * }
 *
 * @psalm-type LibreFinanceSpaceMember = array{
 *     uid: string,
 *     role: string,
 *     displayName: string,
 * }
 *
 * @psalm-type LibreFinanceSpaceMemberList = array{
 *     members: list<LibreFinanceSpaceMember>,
 *     grantRevision: ?int,
 *     canManageMembers: bool,
 * }
 *
 * @psalm-type LibreFinanceSpaceGroupGrant = array{
 *     group_gid: string,
 *     role: string,
 * }
 *
 * @psalm-type LibreFinanceSpaceGroupGrantList = array{
 *     groups: list<LibreFinanceSpaceGroupGrant>,
 * }
 *
 * @psalm-type LibreFinanceOk = array{
 *     ok: bool,
 * }
 *
 * @psalm-type LibreFinanceGovernanceCapabilities = array{
 *     managed: bool,
 *     canCreate: bool,
 * }
 *
 * @psalm-type LibreFinanceGovernanceScoped = array{
 *     governanceGroup: ?string,
 *     groupGoverned: bool,
 *     canChangeGroupGrants: bool,
 *     canGrantManager: bool,
 * }
 *
 * @psalm-type LibreFinanceGovernanceSettings = array{
 *     managed: bool,
 * }
 *
 * @psalm-type LibreFinanceGovernanceGroup = array{
 *     id: string,
 *     name: string,
 * }
 *
 * @psalm-type LibreFinanceGovernanceGroupList = array{
 *     groups: list<LibreFinanceGovernanceGroup>,
 *     nextOffset: ?int,
 * }
 *
 * @psalm-type LibreFinanceGovernanceDelegate = array{
 *     uid: string,
 *     group: string,
 * }
 *
 * @psalm-type LibreFinanceGovernanceDelegateList = array{
 *     delegates: list<LibreFinanceGovernanceDelegate>,
 * }
 *
 * @psalm-type LibreFinanceGovernanceRevoked = array{
 *     revoked: bool,
 * }
 *
 * @psalm-type LibreFinanceGovernanceContext = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     governanceGroup: ?string,
 *     archived: bool,
 *     legacyReviewState: string,
 * }
 *
 * @psalm-type LibreFinanceGovernanceContextList = array{
 *     contexts: list<LibreFinanceGovernanceContext>,
 * }
 *
 * @psalm-type LibreFinanceGovernanceBound = array{
 *     spaceId: int,
 *     governanceGroup: string,
 * }
 *
 * @psalm-type LibreFinanceEnvironment = array{
 *     id: string,
 *     name: string,
 *     state: string,
 *     canManage: bool,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentList = array{
 *     contractVersion: int,
 *     environments: list<LibreFinanceEnvironment>,
 *     nextCursor: ?string,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentState = array{
 *     contractVersion: int,
 *     environment: LibreFinanceEnvironment,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentAdminGroup = array{
 *     id: string,
 *     name: string,
 *     state: string,
 *     environmentId: ?string,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentAdminGroupList = array{
 *     groups: list<LibreFinanceEnvironmentAdminGroup>,
 *     nextOffset: ?int,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentAuditEvent = array{
 *     id: int,
 *     actorUid: string,
 *     action: string,
 *     subjectType: string,
 *     subjectId: string,
 *     occurredAt: int,
 * }
 *
 * @psalm-type LibreFinanceEnvironmentAudit = array{
 *     contractVersion: int,
 *     environmentId: string,
 *     events: list<LibreFinanceEnvironmentAuditEvent>,
 *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceSaasWorkspace = array{
 *     id: int,
 *     name: string,
 *     kind: string,
 *     currency: string,
 *     ownerUid: string,
 *     environmentId: string,
 * }
 *
 * @psalm-type LibreFinanceSaasWorkspaceEntry = array{
 *     id: int,
 *     name: string,
 *     ownerUid: string,
 *     kind: string,
 *     currency: string,
 *     currencyPrecision: ?int,
 *     currencyMetadataVersion: int,
 * }
 *
 * @psalm-type LibreFinanceSaasWorkspaceList = array{
 *     workspaces: list<LibreFinanceSaasWorkspaceEntry>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceInvitation = array{
 *     id: int,
 *     spaceId: int,
 *     recipientUid: string,
 *     role: string,
 *     status: string,
 *     expiresAt: int,
 *     revision: int,
 *     createdAt: int,
 *     acceptedAt: ?int,
 *     revokedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceInvitationList = array{
 *     invitations: list<LibreFinanceInvitation>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceInvitationEvent = array{
 *     id: int,
 *     grantId: int,
 *     actorUid: string,
 *     action: string,
 *     previousStatus: ?string,
 *     newStatus: string,
 *     occurredAt: int,
 * }
 *
 * @psalm-type LibreFinanceInvitationHistory = array{
 *     events: list<LibreFinanceInvitationEvent>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinancePolicy = array{
 *     key: string,
 *     type: string,
 *     contractVersion: int,
 *     supportedScopes: list<string>,
 *     allowChildOverride: bool,
 *     effectiveValue: bool|int|list<string>,
 *     sourceScope: string,
 *     sourceIdentifier: ?string,
 *     blockedBy: ?string,
 *     allowedValues: ?list<bool|string>,
 *     maxAllowed: ?int,
 *     editableByCurrentActor: bool,
 *     revision: int,
 *     inherited: bool,
 * }
 *
 * @psalm-type LibreFinancePolicyList = array{
 *     policies: list<LibreFinancePolicy>,
 * }
 *
 * @psalm-type LibreFinancePolicyAuditEvent = array{
 *     id: int,
 *     policyKey: string,
 *     actorUid: string,
 *     action: string,
 *     oldValueJson: ?string,
 *     newValueJson: ?string,
 *     previousRevision: int,
 *     newRevision: int,
 *     occurredAt: int,
 * }
 *
 * @psalm-type LibreFinancePolicyAudit = array{
 *     events: list<LibreFinancePolicyAuditEvent>,
 *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCustomFieldValues = list<string>|array<string, LibreFinanceNullableString|bool|int>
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
 * @psalm-type LibreFinanceNullableTaxRule = array{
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
 * }|null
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
 * @psalm-type LibreFinanceHistoricalWithholdingComponent = array{
 *     source_id: string,
 *     tax_id: string,
 *     label: string,
 *     rate_bps: int,
 *     amount_minor: int,
 * }
 *
 * @psalm-type LibreFinanceHistoricalWithholdingSnapshot = array{
 *     contractVersion: string,
 *     isFiscalDocument: bool,
 *     grossMinor: int,
 *     discountMinor: int,
 *     recordedWithholdings: list<LibreFinanceHistoricalWithholdingComponent>,
 * }
 *
 * @psalm-type LibreFinanceHistoricalAdjustmentSnapshot = array{
 *     contractVersion: string,
 *     isFiscalDocument: bool,
 *     grossMinor: int,
 *     discountMinor: int,
 *     components: list<LibreFinanceTaxComponent>,
 * }
 *
 * @psalm-type LibreFinanceInvoiceLineInput = array{
 *     description: string,
 *     quantity: int,
 *     unitPriceMinor: int,
 *     taxRuleId?: ?int,
 *     taxRuleIds?: list<int>,
 *     discountMinor?: int,
 *     id?: int,
 *     customFields?: LibreFinanceCustomValuesInput,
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
 *     category_id: ?int,
 *     custom_fields: LibreFinanceCustomFieldValues,
 *     origin: array{status: string, identities: list<LibreFinanceOriginIdentity>},
 * }
 *
 * @psalm-type LibreFinanceInvoiceList = array{
 *     invoices: list<LibreFinanceInvoiceSummary>,
 *     nextAfterId: ?int,
 *     nextAfterDue: ?string,
 *     nextAfterKey: ?string,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceRule = array{
 *     frequency: string,
 *     interval: int,
 *     limitBy: string,
 *     count: ?int,
 *     untilOn: ?string,
 *     endOfMonth: string,
 *     leadDays: int,
 *     rrule: string,
 * }
 *
 * @psalm-type LibreFinanceRecurringInvoiceOccurrencePreview = array{
 *     index: int,
 *     issueOn: string,
 *     dueOn: string,
 *     generateOn: string,
 *     baseMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceRecurringInvoicePreview = array{
 *     kind: string,
 *     currency: string,
 *     rule: LibreFinanceRecurrenceRule,
 *     autoIssue: bool,
 *     complete: bool,
 *     occurrences: list<LibreFinanceRecurringInvoiceOccurrencePreview>,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceRecurringInvoiceOccurrence = array{
 *     index: int,
 *     issueOn: string,
 *     dueOn: string,
 *     status: string,
 *     invoiceId: ?int,
 *     blockedReason: ?string,
 *     expectedTotalMinor: int,
 *     generateOn: string,
 *     autoIssueState: ?string,
 *     issueError: ?string,
 * }
 *
 * @psalm-type LibreFinanceRecurringInvoiceTemplate = array{
 *     id: int,
 *     kind: string,
 *     contactId: int,
 *     currency: string,
 *     country: string,
 *     region: ?string,
 *     lines: list<LibreFinanceInvoiceLineInput>,
 *     numberPrefix: string,
 *     startOn: string,
 *     count: int,
 *     stepMonths: int,
 *     endOfMonth: string,
 *     dueDays: int,
 *     rule: LibreFinanceRecurrenceRule,
 *     autoIssue: bool,
 *     scheduledThrough: ?string,
 *     extendError: ?string,
 *     status: string,
 *     approvedBy: string,
 *     approvedAt: int,
 *     version: int,
 *     occurrences: list<LibreFinanceRecurringInvoiceOccurrence>,
 * }
 *
 * @psalm-type LibreFinanceRecurringInvoiceTemplateList = array{
 *     templates: list<LibreFinanceRecurringInvoiceTemplate>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceNullableInvoiceTimestamp = int|null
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
 *     category_id: ?int,
 *     created_by: string,
 *     created_at: int|string,
 *     issued_at: LibreFinanceNullableInvoiceTimestamp|string,
 *     custom_fields: LibreFinanceCustomFieldValues,
 *     origin: array{status: string, identities: list<LibreFinanceOriginIdentity>},
 *     historical_paid_minor?: int,
 *     remaining_minor?: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceLine = array{
 *     id: int,
 *     line_no: int,
 *     description: string,
 *     quantity: int,
 *     unit_price_minor: int,
 *     tax_rule_id: ?int,
 *     tax_snapshot: LibreFinanceNullableTaxRule|LibreFinanceTaxSnapshot|LibreFinanceHistoricalWithholdingSnapshot|LibreFinanceHistoricalAdjustmentSnapshot,
 *     base_minor: int,
 *     tax_minor: int,
 *     withheld_minor: int,
 *     total_minor: int,
 *     custom_fields: LibreFinanceCustomFieldValues,
 * }
 *
 * @psalm-type LibreFinanceInvoiceAllocation = array{
 *     id: int,
 *     bank_account_id: int,
 *     journal_id: int,
 *     amount_minor: int,
 *     created_at: int,
 *     paid_on: ?string,
 * }
 *
 * @psalm-type LibreFinanceInvoicePaymentReversal = array{
 *     id: int,
 *     allocation_id: int,
 *     bank_account_id: int,
 *     journal_id: int,
 *     reversal_journal_id: int,
 *     amount_minor: int,
 *     reason: string,
 *     created_by: string,
 *     created_at: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDetail = array{
 *     invoice: LibreFinanceInvoiceHeader,
 *     lines: list<LibreFinanceInvoiceLine>,
 *     allocations: list<LibreFinanceInvoiceAllocation>,
 *     paymentReversals: list<LibreFinanceInvoicePaymentReversal>,
 *     obligationId: ?int,
 *     cancellation: ?array{reason: string, cancelledBy: string, cancelledAt: int, fiscalCancellation: bool},
 *     accrual: ?array{journalId: ?int, reason: ?string, opening: bool},
 *     sourceEvidence: ?array{number: ?string, notes: ?string, orderReference: ?string, status: string, reference: ?string, deletedAt?: string},
 *     historicalPayments?: ?array{source: string, live: bool, totalMinor: int, payments: list<array{sourceId: string, bookingDate: string, direction: string, amountMinor: int, currency: string, scale: int, accountId: int}>},
 * }
 *
 * @psalm-type LibreFinanceInvoiceCancelled = array{
 *     id: int,
 *     number: string,
 *     kind: string,
 *     status: 'cancelled',
 *     version: int,
 *     obligationId: int,
 *     obligationStatus: 'cancelled',
 *     obligationVersion: int,
 *     reason: string,
 *     fiscalCancellation: bool,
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
 *     classification: 'possible_duplicate',
 *     origin: LibreFinanceInvoiceOriginState,
 * }
 *
 * @psalm-type LibreFinanceInvoiceOriginState = array{
 *     status: 'verified'|'unknown',
 *     identities: list<LibreFinanceOriginIdentity>,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDuplicateCandidates = array{
 *     contractVersion: int,
 *     knownDocumentId: ?int,
 *     originIdentityStatus: 'verified_exact'|'not_found'|'not_supplied'|'verified'|'unknown',
 *     originMatch: ?array{invoiceId: int, identity: LibreFinanceOriginIdentity},
 *     knownDocumentOrigin: ?array{status: 'verified'|'unknown', identities: list<LibreFinanceOriginIdentity>},
 *     evidence: LibreFinanceInvoiceDuplicateEvidence,
 *     status: 'candidates'|'no_candidate'|'incomplete_evidence',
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
 *     status: 'issued',
 *     isFiscalDocument: bool,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDraftUpdated = array{
 *     id: int,
 *     number: string,
 *     status: 'draft',
 *     version: int,
 *     currency: string,
 *     country: string,
 *     region: ?string,
 *     subtotalMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceCategoryUpdated = array{
 *     id: int,
 *     category_id: ?int,
 *     version: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDraftRemoved = array{
 *     id: int,
 *     number: string,
 *     status: 'removed',
 *     version: int,
 *     disposition: string,
 * }
 *
 * @psalm-type LibreFinanceInvoiceAllocated = array{
 *     id: int,
 *     invoiceId: int,
 *     status: string,
 *     paidMinor: int,
 *     ledgerJournalId: int,
 *     replayed: bool,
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
 *     index: int,
 *     issuedOn: string,
 *     dueOn: string,
 *     generateOn: string,
 * }
 *
 * @psalm-type LibreFinanceObligationRecurrencePreview = array{
 *     templateId: int,
 *     kind: string,
 *     description: string,
 *     amountMinor: int,
 *     currency: string,
 *     contactId: ?int,
 *     rule: LibreFinanceRecurrenceRule,
 *     complete: bool,
 *     occurrences: list<LibreFinanceObligationOccurrence>,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceCounts = array{
 *     pending: int,
 *     created: int,
 *     blocked: int,
 *     cancelled: int,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceTemplate = array{
 *     id: int,
 *     sourceObligationId: int,
 *     version: int,
 *     count: int,
 *     stepMonths: int,
 *     endOfMonth: string,
 *     effectiveStart: string,
 *     stopOn: ?string,
 *     paused: bool,
 *     status: string,
 *     kind: string,
 *     description: string,
 *     amountMinor: int,
 *     currency: string,
 *     contactId: ?int,
 *     lastRunAt: ?int,
 *     lastRunCreated: int,
 *     rule: LibreFinanceRecurrenceRule,
 *     scheduledThrough: ?string,
 *     extendError: ?string,
 *     createdBy: string,
 *     updatedBy: string,
 *     counts: LibreFinanceRecurrenceCounts,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceTemplateDetail = array{
 *     template: LibreFinanceRecurrenceTemplate,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceTemplateList = array{
  *     templates: list<LibreFinanceRecurrenceTemplate>,
  *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceOccurrence = array{
 *     id: int,
 *     templateId: int,
 *     templateVersion: int,
 *     index: int,
 *     issuedOn: string,
 *     dueOn: string,
 *     generateOn: string,
 *     status: string,
 *     obligationId: ?int,
 *     blockedReason: ?string,
 * }
 *
 * @psalm-type LibreFinanceRecurrenceOccurrenceList = array{
 *     occurrences: list<LibreFinanceRecurrenceOccurrence>,
 *     nextAfterId: ?int,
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
 *     receiptNumber: ?string,
 * }
 *
 * @psalm-type LibreFinancePaymentReversed = array{
 *     replayed: bool,
 *     invoiceId: int,
 *     allocationId: int,
 *     journalId: int,
 *     reversalJournalId: int,
 *     amountMinor: int,
 *     status: string,
 *     paidMinor: int,
 * }
 *
 * @psalm-type LibreFinancePaymentUnlinked = array{
 *     replayed: bool,
 *     invoiceId: int,
 *     allocationId: int,
 *     journalId: int,
 *     amountMinor: int,
 *     status: string,
 *     paidMinor: int,
 * }
 *
 * @psalm-type LibreFinanceReceiptNumberSettings = array{
 *     format: string,
 *     yearlyReset: bool,
 *     inUse: bool,
 * }
 *
 * @psalm-type LibreFinanceReceiptNumber = array{
 *     journalId: int,
 *     number: string,
 *     seq: int,
 *     period: string,
 *     origin: string,
 * }
 *
 * @psalm-type LibreFinanceFileLayout = array{
 *     kind: string,
 *     template: string,
 *     isDefault: bool,
 *     rootFileId: ?int,
 *     rootPath: ?string,
 * }
 *
 * @psalm-type LibreFinanceFileLayouts = array{
 *     layouts: list<LibreFinanceFileLayout>,
 * }
 *
 * @psalm-type LibreFinanceFilePathPreview = array{
 *     kind: string,
 *     template: string,
 *     segments: list<string>,
 *     path: string,
 *     example: bool,
 * }
 *
 * @psalm-type LibreFinanceStoredFile = array{
 *     path: string,
 *     evidence: LibreFinanceEvidence|LibreFinanceEvidenceRedacted,
 * }
 *
 * @psalm-type LibreFinanceAiCapabilities = array{
 *     available: bool,
 *     taskType: string,
 *     explicitConsentRequired: true,
 *     readOnly: true,
 *     providerMayProcessDataOutsideInstance: true,
 *     dataPolicy: 'aggregated_totals_only',
 *     automaticFinancialWrites: false,
 * }
 *
 * @psalm-type LibreFinanceAiPreview = array{
 *     periodStart: string,
 *     periodEnd: string,
 *     currency: string,
 *     revenueMinor: int,
 *     expenseMinor: int,
 *     resultMinor: int,
 *     previewHash: string,
 * }
 *
 * @psalm-type LibreFinanceAiTaskQueued = array{
 *     taskId: positive-int,
 *     status: 'scheduled',
 *     scope: 'aggregated_totals_only',
 * }
 *
 * @psalm-type LibreFinanceAiTaskStatus = array{
 *     taskId: positive-int,
 *     status: 'scheduled'|'running'|'successful'|'failed'|'cancelled'|'unknown',
 *     output?: ?string,
 * }
 *
 * @psalm-type LibreFinanceReconciliationEvidence = array{
 *     accountId: positive-int,
 *     amountMinor: int,
 *     currency: string,
 *     bookingDate: string,
 *     sourceReference: string,
 *     sourceReferenceComparison: 'unavailable',
 *     windowDays: int<0, 30>,
 *     from: string,
 *     through: string,
 * }
 *
 * @psalm-type LibreFinanceReconciliationCandidate = array{
 *     journalId: positive-int,
 *     effectiveOn: string,
 *     description: string,
 *     accountId: positive-int,
 *     amountMinor: int,
 *     currency: string,
 *     reasons: list<'same_account'|'exact_signed_amount'|'same_booking_date'|'within_date_window'>,
 * }
 *
 * @psalm-type LibreFinanceReconciliationCandidatePage = array{
 *     contractVersion: 1,
 *     transactionId: positive-int,
 *     evidence: LibreFinanceReconciliationEvidence,
 *     status: 'unique'|'ambiguous'|'no_candidate'|'incomplete_lookup',
 *     candidateStatus: 'unique'|'ambiguous'|'no_candidate'|'unconfirmed',
 *     candidates: list<LibreFinanceReconciliationCandidate>,
 *     nextAfterId: ?positive-int,
 * }
 *
 * @psalm-type LibreFinanceReconciliationBatchPair = array{
 *     transactionId: positive-int,
 *     journalId: positive-int,
 * }
 *
 * @psalm-type LibreFinanceReconciliationBatchRow = array{
 *     transactionId: positive-int,
 *     journalId: positive-int,
 *     outcome: 'matched'|'already_matched_by_this_request'|'stale'|'ambiguous'|'no_candidate'|'wrong_account'|'wrong_currency'|'wrong_amount'|'foreign_workspace'|'reversed'|'closed_period'|'denied'|'competing_claim'|'unknown_commit'|'not_attempted',
 * }
 *
 * @psalm-type LibreFinanceReconciliationBatchSummary = array{
 *     requested: int,
 *     matched: int,
 *     alreadyMatched: int,
 *     failed: int,
 *     unverified: int,
 * }
 *
 * @psalm-type LibreFinanceReconciliationBatchResult = array{
 *     contractVersion: 1,
 *     windowDays: int<0, 30>,
 *     results: list<LibreFinanceReconciliationBatchRow>,
 *     summary: LibreFinanceReconciliationBatchSummary,
 * }
 *
 * @psalm-type LibreFinanceMcpErrorObject = array{
 *     code: int,
 *     message: string,
 * }
 *
 * JSON-RPC identifiers are strings or integers; null is returned by ordinary
 * error responses (for example invalid request identifiers). The null is
 * attached to the integer alternative so each oneOf branch is typed.
 *
 * @psalm-type LibreFinanceMcpNullableIntegerId = int|null
 *
 * A JSON-RPC response carries exactly one of result or error.
 *
 * @psalm-type LibreFinanceMcpResultMessage = array{
 *     jsonrpc: '2.0',
 *     id: string|LibreFinanceMcpNullableIntegerId,
 *     result: object,
 * }
 *
 * @psalm-type LibreFinanceMcpErrorMessage = array{
 *     jsonrpc: '2.0',
 *     id: string|LibreFinanceMcpNullableIntegerId,
 *     error: LibreFinanceMcpErrorObject,
 * }
 *
 * HTTP 400/403/413 transport errors carry a null identifier because no
 * request identifier could be read.
 *
 * @psalm-type LibreFinanceMcpTransportError = array{
 *     jsonrpc: '2.0',
 *     id: null,
 *     error: LibreFinanceMcpErrorObject,
 * }
 *
 * @psalm-type LibreFinanceFiscalPeriod = array{
 *     id: int,
 *     spaceId: int,
 *     yearId: int,
 *     key: string,
 *     label: string,
 *     startsOn: string,
 *     endsOn: string,
 *     status: string,
 *     revision: int,
 *     closedAt: ?int,
 *     closedBy: ?string,
 *     reason: ?string,
 *     closeRevision: ?int,
 *     cutoff: ?string,
 *     createdBy: string,
 *     createdAt: int,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceFiscalYear = array{
 *     id: int,
 *     spaceId: int,
 *     key: string,
 *     label: string,
 *     startsOn: string,
 *     endsOn: string,
 *     status: string,
 *     revision: int,
 *     createdBy: string,
 *     createdAt: int,
 *     updatedBy: string,
 *     updatedAt: int,
 *     contiguous?: bool,
 *     periods?: list<LibreFinanceFiscalPeriod>,
 * }
 *
 * @psalm-type LibreFinanceFiscalYearList = array{
 *     contractVersion: int,
 *     postingEnforcement: string,
 *     years: list<LibreFinanceFiscalYear>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceFiscalYearResult = array{
 *     year: LibreFinanceFiscalYear,
 * }
 *
 * @psalm-type LibreFinanceFiscalPeriodResult = array{
 *     year: LibreFinanceFiscalYear,
 *     period: LibreFinanceFiscalPeriod,
 * }
 *
 * @psalm-type LibreFinanceFiscalLookup = array{
 *     contractVersion: int,
 *     date: string,
 *     year: ?array{id: int, spaceId: int, key: string, label: string, startsOn: string, endsOn: string, status: string, revision: int, createdBy: string, createdAt: int, updatedBy: string, updatedAt: int},
 *     period: ?array{id: int, spaceId: int, yearId: int, key: string, label: string, startsOn: string, endsOn: string, status: string, revision: int, closedAt: ?int, closedBy: ?string, reason: ?string, closeRevision: ?int, cutoff: ?string, createdBy: string, createdAt: int, updatedBy: string, updatedAt: int},
 *     postingEnforcement: string,
 * }
 *
 * @psalm-type LibreFinanceFiscalYearDeleted = array{
 *     deleted: bool,
 *     id: int,
 * }
 *
 * @psalm-type LibreFinancePortalGrant = array{
 *     id: int,
 *     uid: string,
 *     displayName: string,
 *     accountEnabled: bool,
 *     contactId: int,
 *     contactName: string,
 *     contactKind: string,
 *     contactActive: bool,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinancePortalGrants = array{
 *     grants: list<LibreFinancePortalGrant>,
 * }
 *
 * @psalm-type LibreFinancePortalAccess = array{
 *     spaceId: int,
 *     spaceName: string,
 *     contactId: int,
 *     contactName: string,
 * }
 *
 * @psalm-type LibreFinancePortalAccessList = array{
 *     grants: list<LibreFinancePortalAccess>,
 * }
 *
 * @psalm-type LibreFinancePortalDocument = array{
 *     id: int,
 *     kind: string,
 *     number: string,
 *     status: string,
 *     currency: string,
 *     issueOn: string,
 *     dueOn: string,
 *     totalMinor: int,
 *     paidMinor: int,
 *     remainingMinor: int,
 *     currencyPrecision: ?int,
 * }
 *
 * @psalm-type LibreFinanceQuoteLine = array{
 *     description: string,
 *     quantity: int,
 *     unitPriceMinor: int,
 *     taxRuleId?: ?int,
 *     taxRuleIds?: ?list<int>,
 *     discountMinor?: ?int,
 * }
 *
 * @psalm-type LibreFinanceQuoteInput = array{
 *     contactId?: ?int,
 *     issueOn: string,
 *     validUntil: string,
 *     country: string,
 *     region?: ?string,
 *     terms?: ?string,
 *     lines: list<LibreFinanceQuoteLine>,
 * }
 *
 * @psalm-type LibreFinanceQuoteDetail = array{
 *     description: string,
 *     quantity: int,
 *     unitPriceMinor: int,
 *     baseMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceQuoteSummary = array{
 *     id: int,
 *     number: string,
 *     isTemplate: bool,
 *     contactId: ?int,
 *     contactName: ?string,
 *     state: 'draft'|'sent'|'accepted'|'declined'|'expired'|'cancelled',
 *     actions: list<string>,
 *     version: int,
 *     revision: int,
 *     validUntil: string,
 *     currency: string,
 *     totalMinor: int,
 *     invoiceId: ?int,
 *     orderId: ?int,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceQuoteList = array{
 *     quotes: list<LibreFinanceQuoteSummary>,
 *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceQuoteAnswer = array{
 *     answer: 'accepted'|'declined',
 *     origin: 'link'|'user',
 *     actorUid: ?string,
 *     person: ?string,
 *     note: ?string,
 *     answeredAt: int,
 * }
 *
 * @psalm-type LibreFinanceQuoteVersion = array{
 *     version: int,
 *     validUntil: string,
 *     sentAt: ?int,
 *     sentBy: ?string,
 *     answer: ?LibreFinanceQuoteAnswer,
 * }
 *
 * @psalm-type LibreFinanceQuoteLink = array{
 *     id: int,
 *     version: int,
 *     expiresOn: string,
 *     revokedAt: ?int,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceQuote = array{
 *     id: int,
 *     number: string,
 *     isTemplate: bool,
 *     contactId: ?int,
 *     contactName: ?string,
 *     state: 'draft'|'sent'|'accepted'|'declined'|'expired'|'cancelled',
 *     actions: list<string>,
 *     version: int,
 *     revision: int,
 *     validUntil: string,
 *     currency: string,
 *     totalMinor: int,
 *     invoiceId: ?int,
 *     orderId: ?int,
 *     createdAt: int,
 *     issueOn: string,
 *     country: string,
 *     region: ?string,
 *     terms: ?string,
 *     lines: list<LibreFinanceQuoteLine>,
 *     details: list<LibreFinanceQuoteDetail>,
 *     subtotalMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     shownVersion: int,
 *     versions: list<LibreFinanceQuoteVersion>,
 *     links: list<LibreFinanceQuoteLink>,
 * }
 *
 * @psalm-type LibreFinanceQuoteLinkCreated = array{
 *     id: int,
 *     url: string,
 *     expiresOn: string,
 * }
 *
 * @psalm-type LibreFinanceQuoteConversion = array{
 *     invoiceId: int,
 *     created: bool,
 *     totalMinor: int,
 *     quoteTotalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderLineInput = array{
 *     description: string,
 *     quantity: int,
 *     unitPriceMinor: int,
 *     taxRuleId?: ?int,
 *     taxRuleIds?: ?list<int>,
 *     discountMinor?: ?int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderInput = array{
 *     contactId: int,
 *     orderedOn: string,
 *     deliverBy?: ?string,
 *     country: string,
 *     region?: ?string,
 *     note?: ?string,
 *     lines: list<LibreFinanceSalesOrderLineInput>,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderPart = array{
 *     lineId: int,
 *     quantity: int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderLineContent = array{
 *     description: string,
 *     unitPriceMinor: int,
 *     taxRuleId?: ?int,
 *     taxRuleIds?: ?list<int>,
 *     discountMinor?: ?int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderLine = array{
 *     id: int,
 *     description: string,
 *     quantity: int,
 *     totalMinor: int,
 *     delivered: int,
 *     invoiced: int,
 *     discountUsed: int,
 *     content: LibreFinanceSalesOrderLineContent,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderEvent = array{
 *     id: int,
 *     kind: 'delivery'|'invoice',
 *     on: string,
 *     note: ?string,
 *     invoiceId: ?int,
 *     invoiceNumber: ?string,
 *     invoiceStatus: ?string,
 *     counts: bool,
 *     excessReason: ?string,
 *     excessBy: ?string,
 *     undoneBy: ?string,
 *     actorUid: string,
 *     createdAt: int,
 *     parts: list<LibreFinanceSalesOrderPart>,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderSummary = array{
 *     id: int,
 *     number: string,
 *     contactId: int,
 *     contactName: string,
 *     quoteId: ?int,
 *     status: 'open'|'closed'|'cancelled',
 *     revision: int,
 *     orderedOn: string,
 *     deliverBy: ?string,
 *     currency: string,
 *     totalMinor: int,
 *     note: ?string,
 *     closeReason: ?string,
 *     toDeliver: int,
 *     toInvoice: int,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderList = array{
 *     orders: list<LibreFinanceSalesOrderSummary>,
 *     nextBeforeId: ?int,
 * }
 *
 * @psalm-type LibreFinanceSalesOrder = array{
 *     id: int,
 *     number: string,
 *     contactId: int,
 *     contactName: string,
 *     quoteId: ?int,
 *     status: 'open'|'closed'|'cancelled',
 *     revision: int,
 *     orderedOn: string,
 *     deliverBy: ?string,
 *     currency: string,
 *     totalMinor: int,
 *     note: ?string,
 *     closeReason: ?string,
 *     toDeliver: int,
 *     toInvoice: int,
 *     createdBy: string,
 *     createdAt: int,
 *     country: string,
 *     region: ?string,
 *     lines: list<LibreFinanceSalesOrderLine>,
 *     events: list<LibreFinanceSalesOrderEvent>,
 * }
 *
 * @psalm-type LibreFinanceSalesOrderInvoice = array{
 *     invoiceId: int,
 *     created: bool,
 *     order: LibreFinanceSalesOrder,
 * }
 *
 * @psalm-type LibreFinancePortalDocuments = array{
 *     documents: list<LibreFinancePortalDocument>,
 * }
 *
 * @psalm-type LibreFinancePortalFile = array{
 *     evidenceId: string,
 *     name: ?string,
 *     createdAt: int,
 *     review: ?string,
 * }
 *
 * @psalm-type LibreFinancePortalUploaded = array{
 *     upload: array{id: int, evidenceId: string, status: string, createdAt: int},
 * }
 *
 * @psalm-type LibreFinancePortalUpload = array{
 *     id: int,
 *     documentId: int,
 *     documentNumber: string,
 *     contactId: int,
 *     contactName: string,
 *     evidenceId: string,
 *     uid: string,
 *     displayName: string,
 *     status: string,
 *     createdAt: int,
 *     reviewedBy: ?string,
 *     reviewedAt: ?int,
 * }
 *
 * @psalm-type LibreFinancePortalUploads = array{
 *     uploads: list<LibreFinancePortalUpload>,
 * }
 *
 * @psalm-type LibreFinancePortalFiles = array{
 *     downloadable: bool,
 *     files: list<LibreFinancePortalFile>,
 * }
 */
final class ResponseDefinitions {
}
