<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankBalanceService;
use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Domain\Banking\BankSyncCheckpointService;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\ReconciliationCandidateService;
use OCA\LibreFinance\Domain\Banking\StatementClosingService;
use OCA\LibreFinance\PublicAPI\BankTransferApi;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankProviderList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankConnection from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankConnectionList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankConnectionDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankSyncStatus from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankSyncRun from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankLiveBalance from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankTransactionList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankTransfer from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankTransferList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankImportPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankImportResult from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankMatch from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankMatchRelease from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankStatementBalance from ResponseDefinitions
 * @psalm-import-type LibreFinanceStatementClosingList from ResponseDefinitions
 */
final class BankingController extends Controller {
    public function __construct(string $appName, IRequest $request, private BankingService $service,
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private BankTransferApi $transfers,
        private BankSyncCheckpointService $checkpoints,
        private BankSynchronizationService $synchronization,
        private StatementClosingService $closings,
        private BankBalanceService $balances,
        private ReconciliationCandidateService $reconciliation) {
        parent::__construct($appName, $request);
    }

    /**
     * List the bank import providers of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankProviderList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Manual CSV provider and any enabled automatic providers
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/providers')]
    public function providers(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->providers->list($spaceId));
    }

    /**
     * List imported bank transactions, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Optional bank account filter (0 means all)
     * @param string $status Status filter: all, pending or matched
     * @param int $afterId Cursor: only transactions with a greater identifier
     * @param string $from Optional inclusive booking date (YYYY-MM-DD), empty for no bound
     * @param string $through Optional inclusive booking date (YYYY-MM-DD), empty for no bound
     * @param string $search Optional text found in the description (at most 120 characters)
     * @param string $direction Direction filter: all, in (credits) or out (debits)
     * @param int $amountMin Optional minimum amount magnitude in minor units; 0 for no minimum
     * @param int $amountMax Optional maximum amount magnitude in minor units; 0 for no maximum
     * @param string $exclude Comma-separated filters to invert (not between, different from): amount
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankTransactionList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of transactions
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor, status, date, period or filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transactions')]
    public function index(int $spaceId, int $bankAccountId = 0, string $status = 'all',
        int $afterId = 0, string $from = '', string $through = '', string $search = '',
        string $direction = 'all', int $amountMin = 0, int $amountMax = 0, string $exclude = ''): JSONResponse {
        return $this->respond(fn() => $this->service->list($spaceId, $bankAccountId, $status, $afterId, $from, $through,
            $search, $direction, $amountMin, $amountMax, $exclude));
    }

    /**
     * List the imported statement closings (reconciliation history) of one bank account (read-only)
     *
     * Each closing carries its period, the closing balance recorded by the source, whether the source marked
     * it reconciled and the ledger balance of the account on the closing date. Closings deleted at the source
     * are archived history. Nothing is posted, matched or certified.
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Bank account identifier (active or inactive)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStatementClosingList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closings, oldest period first (at most 500)
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or bank account not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/bank-accounts/{accountId}/statement-closings')]
    public function statementClosings(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->closings->listForAccount($spaceId, $accountId));
    }

    /**
     * List recorded bank transfers, 50 per page (read-only, nothing is posted)
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only transfers with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankTransferList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of transfers
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transfers')]
    public function transfers(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->transfers->listForSpace($spaceId, $afterId));
    }

    /**
     * Record a confirmed internal transfer between two liquid accounts (local record only, no bank initiation)
     *
     * Posts one balanced journal (destination debited, source credited) and a distinct transfer
     * record with an audit row, atomically. It never moves money at a bank, creates no statement
     * leg and does not reconcile anything: the transfer stays posted_unreconciled. An exact retry
     * with the same idempotencyKey returns the original event (replayed=true); a different payload
     * under the same key is a conflict. Mixed currencies are not supported.
     *
     * @param int $spaceId Workspace identifier
     * @param mixed $fromAccountId Source liquid account identifier
     * @psalm-param int $fromAccountId
     * @param mixed $toAccountId Destination liquid account identifier
     * @psalm-param int $toAccountId
     * @param mixed $bookingDate Effective date (YYYY-MM-DD)
     * @psalm-param string $bookingDate
     * @param mixed $amountMinor Positive exact amount in minor units of the shared account currency (integers only)
     * @psalm-param int $amountMinor
     * @param mixed $description Description (1-255 characters, no control characters, no surrounding space)
     * @psalm-param string $description
     * @param mixed $idempotencyKey Client key (12-64 characters of A-Z a-z 0-9 _ . : -) that makes retries safe
     * @psalm-param string $idempotencyKey
     * @param mixed $confirmed Must be the boolean true: explicit operator confirmation
     * @psalm-param bool $confirmed
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceBankTransfer, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Transfer recorded (or an exact retry replayed; see replayed)
     * 401: Authentication required
     * 403: Capability bank.manage, bank.use or ledger.post denied, or module disabled
     * 404: Workspace or liquid account not found
     * 409: Idempotency key reused with a different payload, closed fiscal period or account busy
     * 422: Missing confirmation, invalid key, account, amount, date or description, or unsupported/mixed currency
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/transfers')]
    public function recordTransfer(int $spaceId, mixed $fromAccountId = null, mixed $toAccountId = null,
        mixed $bookingDate = null, mixed $amountMinor = null, mixed $description = null,
        mixed $idempotencyKey = null, mixed $confirmed = null): JSONResponse {
        return $this->respond(fn() => $this->transfers->recordNative($spaceId, $fromAccountId,
            $toAccountId, $bookingDate, $amountMinor, $description, $idempotencyKey, $confirmed), 201);
    }

    /**
     * Preview a CSV, OFX, CAMT.053 or MT940 bank statement import (nothing is stored or posted)
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank account receiving the statement
     * @param string $csv CSV statement text (format csv)
     * @param string $format Statement format: csv, ofx, camt053, mt940, or auto to detect camt053 or mt940 from the content
     * @param string $ofx OFX statement text (format ofx)
     * @param string $statementBase64 Exact bytes of the file in Base64 (formats camt053, mt940 and auto; at most 2 MiB decoded)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankImportPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Preview; a malformed or unsupported file is reported in fileError with ready=false
     * 401: Authentication required
     * 403: Capability bank.import_statement denied, imports disabled or format not allowed
     * 404: Workspace, module or bank account not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/imports/preview')]
    public function previewImport(int $spaceId, int $bankAccountId, string $csv = '',
        string $format = 'csv', string $ofx = '', string $statementBase64 = ''): JSONResponse {
        return $this->respond(
            fn() => $this->service->previewImport($spaceId, $bankAccountId, $csv, $format, $ofx, $statementBase64));
    }

    /**
     * Import a CSV, OFX, CAMT.053 or MT940 bank statement as pending transactions
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank account receiving the statement
     * @param string $csv CSV statement text (format csv)
     * @param string $format Statement format: csv, ofx, camt053, mt940, or auto to detect camt053 or mt940 from the content
     * @param string $ofx OFX statement text (format ofx)
     * @param ?string $previewHash Optional SHA-256 fingerprint of the reviewed preview
     * @param ?int $sourceFileId Optional Nextcloud Files ID of the exact submitted bytes; preserves them as immutable evidence (requires previewHash)
     * @param ?string $supersedesSourceId Optional earlier source this import corrects (requires sourceFileId)
     * @param string $statementBase64 Exact bytes of the file in Base64 (formats camt053, mt940 and auto; requires previewHash). Without sourceFileId the original is saved in the caller's own Files
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceBankImportResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Counts of created and replayed (skipped) rows and, when preserved, the source and its hash
     * 401: Authentication required
     * 403: Capability bank.import_statement or evidence.link denied, imports disabled or format not allowed
     * 404: Workspace, module, bank account, file or superseded source not found
     * 409: Conflicting rows, invalid or changed preview hash, or account reference busy
     * 422: Invalid statement or the file's hash differs from the submitted bytes
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/imports')]
    public function import(int $spaceId, int $bankAccountId, string $csv = '',
        string $format = 'csv', string $ofx = '', ?string $previewHash = null,
        ?int $sourceFileId = null, ?string $supersedesSourceId = null, string $statementBase64 = ''): JSONResponse {
        return $this->respond(
            fn() => $this->service->import($spaceId, $bankAccountId, $csv, $format, $ofx, $previewHash,
                $sourceFileId, $supersedesSourceId, $statementBase64), 201);
    }

    /**
     * Match a pending bank transaction to a posted journal
     *
     * When the journal is a transfer between own accounts and exactly one pending transaction of the
     * other account fits it, that one is matched too and returned as otherSideId.
     *
     * @param int $spaceId Workspace identifier
     * @param int $transactionId Bank transaction identifier
     * @param int $journalId Posted journal containing the bank posting
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankMatch, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Transaction matched
     * 401: Authentication required
     * 403: Capability bank.reconcile denied or module disabled
     * 404: Workspace, transaction or journal posting not found
     * 409: Transaction or journal already matched or claimed
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/transactions/{transactionId}/match')]
    public function match(int $spaceId, int $transactionId, int $journalId): JSONResponse {
        return $this->respond(fn() => $this->reconciliation->confirm($spaceId, $transactionId, $journalId));
    }

    /**
     * Release an incorrect bank match without changing any accounting entry
     *
     * @param int $spaceId Workspace identifier
     * @param int $transactionId Bank transaction identifier
     * @param ?string $reason Required non-empty explanation (up to 500 characters) of why the match is released; a missing or blank value is rejected with 422
     * @param ?int $expectedJournalId Journal entry the operator confirmed as the current match; a different current match is rejected with 409 not_matched and a missing value with 422
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankMatchRelease, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Claim released and the transaction is pending again
     * 401: Authentication required
     * 403: Capability bank.reconcile or ledger.post denied or module disabled
     * 404: Workspace or transaction not found
     * 409: Transaction not matched or already released, closed fiscal period, or claim owned by another module
     * 422: Missing or invalid reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/transactions/{transactionId}/release-match')]
    public function releaseMatch(int $spaceId, int $transactionId, ?string $reason = null, ?int $expectedJournalId = null): JSONResponse {
        // A missing or null reason reaches the domain rule: 422 invalid_release_reason.
        return $this->respond(fn() => $this->service->releaseMatch($spaceId, $transactionId, $reason ?? '', $expectedJournalId));
    }

    /**
     * Compare explicit statement balance evidence with the ledger at a cutoff (read-only, never certified)
     *
     * Supply either OFX text or an explicit statement balance with its date
     * and period. Missing or incomplete coverage is reported as unknown, never
     * zero. Nothing is stored, posted or adjusted.
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank account to review
     * @param string $cutoff Common cutoff and accounting effective date (YYYY-MM-DD)
     * @param string $ofx Optional OFX statement text (exclusive with the explicit fields)
     * @psalm-param int|null $statementBalanceMinor
     * @param mixed $statementBalanceMinor Optional explicit closing balance in minor units (schema: integer|null; canonical integer text is a tolerated compatibility input in any body type but is not declared in the generated schema, so generated clients should send integers; fractional, exponent, empty or non-numeric values are rejected with 422 invalid_statement_amount)
     * @param ?string $statementDate Date of the explicit balance (YYYY-MM-DD)
     * @param ?string $periodFrom Optional first covered statement date (YYYY-MM-DD)
     * @param ?string $periodThrough Optional last covered statement date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankStatementBalance, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Read-only diagnostic; status unknown, matched or difference
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or bank account not found
     * 422: Invalid cutoff, statement evidence or amount
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/statement-balance')]
    public function statementBalance(int $spaceId, int $bankAccountId, string $cutoff,
        string $ofx = '', $statementBalanceMinor = null, ?string $statementDate = null,
        ?string $periodFrom = null, ?string $periodThrough = null): JSONResponse {
        return $this->respond(fn() => $this->service->statementBalanceDiagnostic($spaceId, $bankAccountId,
            $cutoff, $ofx, self::exactMinor($statementBalanceMinor), $statementDate, $periodFrom, $periodThrough));
    }

    /**
     * The balance is deliberately untyped so the framework cannot truncate or
     * coerce it: only null, a JSON integer or canonical integer text is exact.
     */
    private static function exactMinor(mixed $value): ?int {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]{0,15})\z/', $value) === 1) {
            $value = (int)$value;
        }
        if (!is_int($value) || abs($value) > 9000000000000) {
            throw new DomainException('invalid_statement_amount');
        }
        return $value;
    }

    /**
     * Download a derived OFX export of the stored bank evidence (read-only)
     *
     * The file is generated from normalized evidence and is explicitly marked
     * as derived; it is never an original bank-issued statement.
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank account to export
     * @param string $from Inclusive booking date (YYYY-MM-DD)
     * @param string $through Inclusive booking date (YYYY-MM-DD)
     * @param ?string $correctionSourceId Optional preserved source (original or correction) whose version and original hash are carried
     * @param bool $requireVerified Reject the export when any row has no preserved original source
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/x-ofx', array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Derived OFX file (header X-LibreFinance-Derived: true)
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module, bank account or source not found
     * 422: Incomplete or unverified scope, too many rows or unrepresentable values
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transactions/export')]
    public function exportOfx(int $spaceId, int $bankAccountId = 0, string $from = '',
        string $through = '', ?string $correctionSourceId = null,
        bool $requireVerified = false): DataDownloadResponse|JSONResponse {
        try {
            $file = $this->service->exportStatement($spaceId, $bankAccountId, $from, $through,
                $correctionSourceId === '' ? null : $correctionSourceId, $requireVerified);
        } catch (DomainException $e) {
            // Reuse the single status mapping; no row data is ever in an error.
            return $this->respond(static function () use ($e): never {
                throw $e;
            });
        }
        $response = new DataDownloadResponse($file['content'], $file['filename'], 'application/x-ofx');
        $response->addHeader('X-LibreFinance-Derived', 'true');
        $response->addHeader('X-LibreFinance-Export', 'derived');
        $response->addHeader('X-LibreFinance-Export-SHA256', $file['sha256']);
        $response->addHeader('X-LibreFinance-Source-Status', $file['sourceStatus']);
        return $response;
    }

    /**
     * List the bank connections of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only connections with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnectionList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of connections (secret references only, never credentials)
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections')]
    public function connections(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->connections->list($spaceId, $afterId));
    }

    /**
     * Inspect one bank connection and its lifecycle audit events
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param int $afterEventId Cursor: only events with a greater identifier (send nextEventAfterId until it is null)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnectionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Connection and its audit events
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}')]
    public function connection(int $spaceId, int $connectionId, int $afterEventId = 0): JSONResponse {
        return $this->respond(fn() => $this->connections->get($spaceId, $connectionId, $afterEventId));
    }

    /**
     * Create an active bank connection bound to a secret reference (no remote request is made)
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank account of this workspace
     * @param string $providerId Registered provider whose owning app is enabled
     * @param string $currency Currency; must equal the account currency
      * @param string $credentialReference Validated secret reference, never a credential
      * @param ?string $providerAccountRef Optional non-secret provider account identifier (1-20 digits) the operator authorizes; immutable, an authorization and not proof of ownership
      * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceBankConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
      *
      * 201: Connection created
      * 401: Authentication required
      * 403: Capability bank.manage denied or module disabled
      * 404: Workspace, module or bank account not found
      * 409: An active or paused connection already exists for this account and provider
      * 422: Provider unavailable, currency mismatch, invalid reference or invalid provider account reference
      */
     #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
     #[NoAdminRequired]
     #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections')]
     public function createConnection(int $spaceId, int $bankAccountId, string $providerId,
         string $currency, string $credentialReference, ?string $providerAccountRef = null): JSONResponse {
         return $this->respond(fn() => $this->connections->create($spaceId, $bankAccountId,
             $providerId, $currency, $credentialReference, $providerAccountRef), 201);
    }

    /**
     * Pause an active bank connection (prevents new execution)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param int $expectedVersion Version the caller last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Connection paused
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Stale version or connection not active
     * 422: Invalid version
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/pause')]
    public function pauseConnection(int $spaceId, int $connectionId, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->connections->pause($spaceId, $connectionId, $expectedVersion));
    }

    /**
     * Resume a paused bank connection
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param int $expectedVersion Version the caller last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Connection resumed
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Stale version or connection not paused
     * 422: Invalid version or provider unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/resume')]
    public function resumeConnection(int $spaceId, int $connectionId, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->connections->resume($spaceId, $connectionId, $expectedVersion));
    }

    /**
     * Enable or disable the scheduled read-only statement catch-up of a connection (default disabled)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param bool $enabled Whether the background job may synchronize this connection
     * @param int $expectedVersion Version the caller last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Automatic synchronization policy stored
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Stale version
     * 422: Invalid version
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/auto-sync')]
    public function setConnectionAutoSync(int $spaceId, int $connectionId, bool $enabled, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->connections->setAutoSync($spaceId, $connectionId, $enabled, $expectedVersion));
    }

    /**
     * Permanently revoke a bank connection (terminal; prevents any execution)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param int $expectedVersion Version the caller last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Connection revoked
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Stale version or connection already revoked
     * 422: Invalid version
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/revoke')]
    public function revokeConnection(int $spaceId, int $connectionId, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->connections->revoke($spaceId, $connectionId, $expectedVersion));
    }

    /**
     * Safe synchronization status of one bank connection (no lease holder, payload or credential)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankSyncStatus, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Checkpoint window, lease flag, last status, actionable failure code and counters
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}/sync')]
    public function syncStatus(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(fn() => $this->checkpoints->status($spaceId, $connectionId));
    }

    /**
     * Run one bounded, read-only synchronization window of an active connection (stages pending evidence only)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankSyncRun, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Window completed or already up to date
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Lease held or stale, connection not active, or conflicting evidence (checkpoint not advanced)
     * 422: Incomplete, over-limit or invalid provider result, rejected access, binding mismatch or review required (checkpoint not advanced)
     * 429: Provider rate limited (checkpoint not advanced; the window is not empty)
     * 503: Provider or statement reader temporarily unavailable (checkpoint not advanced)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/sync')]
    public function runSync(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(function () use ($spaceId, $connectionId) {
            $this->connections->requireSyncTrigger($spaceId, $connectionId);
            return $this->synchronization->run($spaceId, $connectionId);
        });
    }

    /**
     * Current balance of the connection's account, read live from the bank (read-only, never posted)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankLiveBalance, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Bank balance now, with the received Pix not in the statement yet
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Connection not active
     * 422: Provider without balance support, rejected access or binding mismatch
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}/bank-balance')]
    public function bankBalance(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(fn() => $this->balances->current($spaceId, $connectionId));
    }

    private function respond(callable $operation, int $status = 200): JSONResponse {
        try {
            return new JSONResponse($operation(), $status);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'bank_account_not_found',
                'bank_transaction_not_found', 'journal_posting_not_found',
                'source_not_found', 'file_not_found', 'evidence_not_found',
                'connection_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'bank_import_conflict', 'bank_import_preview_changed', 'journal_already_matched', 'bank_transaction_matched',
                'journal_already_claimed', 'journal_not_available',
                'not_matched', 'journal_claim_owner_mismatch',
                'account_reference_busy', 'fiscal_period_closed', 'idempotency_conflict',
                'file_path_conflict', 'file_write_failed',
                'connection_duplicate_active', 'connection_version_conflict',
                'connection_state_conflict', 'sync_lease_held', 'sync_lease_stale',
                'sync_connection_inactive', 'sync_evidence_conflict' => 409,
                'authentication_required' => 401,
                'sync_rate_limited', 'balance_rate_limited' => 429,
                'sync_provider_unavailable', 'sync_reader_unavailable', 'balance_provider_unavailable' => 503,
                default => 422,
            });
        }
    }
}
