<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Domains and external integrations — v0.18 (development)

The original six optional finance apps were consolidated into **one core
Nextcloud app plus one independent NFS-e integration**. These boundaries are determined
by who owns financial data and by independent compliance/release requirements.

| Runtime owner | Functions | Physical data |
| --- | --- | --- |
| LibreFinance core | Ledger, workspaces, catalog, accounts and permissions | `lf_*` |
| LibreFinance core | Bank CSV/OFX import, pending statements, transfers, reconciliation | `lfb_*` |
| LibreFinance core | Payables, receivables, partial settlements | `lfob_*` |
| LibreFinance core | Commercial invoices, generic tax rules and allocations | `lfi_*` |
| LibreFinance core | Accounting reports and saved report templates | `lfr_saved_reports` |
| LibreFinance core | Manager-approved import/migration, source mapping and connector read previews | `lfm_*` |
| Independent NFS-e app | Brazilian NFS-e preparation only, not live fiscal issuance | `lfn_drafts` |

The former module names remain *logical feature keys* used by
`FinanceApi::requireModule()`, the access flags in `lf_module_flags` and
the single canonical Vue shell. They are **not** required as separate
Nextcloud installations. The retired separate banking, invoicing, obligations and reporting
repositories are not runtime dependencies. Legacy Import data is covered by a pinned synthetic historical-schema fixture
in core CI; installing the old Import app is not required for new installs.

## Built-in normalized data imports

The three lfm_* tables belong to the core and remain non-destructive on upgrade.
The manager-only import engine accepts explicitly supplied normalized JSON for
companies, contacts, categories, accounts, pending bank movements, transfers
and read-only inventory reconciliation. Existing source IDs, hashes, bank
references and audit history are retained. Source balances are snapshots,
not posted ledger transactions.

This normalized import engine does not accept remote credentials or API
endpoints. Direct source connectors, provider discovery, pagination and
complete financial mapping are not supported by this engine.

Before upgrading an installation with the independent Import app, make and
verify a complete database backup. Disable but NEVER UNINSTALL the old app:
uninstall hooks could delete historical data. Upgrade the core, verify record
counts and references, and only then remove old app code from the runtime.
Keep a verified archive for rollback. Tests cover historical table preservation
on SQLite, MariaDB and PostgreSQL in disposable fixtures. Third-party data
completeness and financial equivalence remain unverified.

The bounded, read-only source discovery contract is described in
[SOURCE-DISCOVERY.md](SOURCE-DISCOVERY.md). It is not a live source connector
or a replacement for the destination inventory comparison.

The core contains no vendor-specific provider, discovery source or converter.
Vendor adapters are optional apps that register through `RegisterImportSourcesEvent`.
To keep the Akaunting source (ID `akaunting`, format
`akaunting-3.3.2-public-rest-json`) after upgrading, install and enable the
optional `librefinance_akaunting` app; without it the registry lists no Akaunting
provider (other installed providers may still register), and neutral and manual
imports keep working. Existing source IDs and
`source_system` values are unchanged: there is no data migration and no
production activation.

## Server-side module contract

Only NFS-e registers an independent `ModuleDescriptor` instance
through `RegisterModulesEvent` and OCP event listeners. Their PHP endpoints
check the current user, permissions and per-space feature flag. The five
trusted built-in domain IDs are registered by `ModuleService` directly and
their controller routes belong to `librefinance`. An external app cannot
claim a built-in feature ID, inject HTML/JavaScript into the main app, or
bypass authorization by hiding navigation links.

The banking provider contract `Domain/Banking/Providers/BankProviderInterface`
is experimental and independent of importing CSV/OFX statements. It receives only
a credential *reference*. Automatic bank synchronization, secure bank tokens
and live institution transports are NOT implemented. Historical institution-specific sample code is not loaded as a production
integration.

### Bank connection lifecycle and the future worker boundary (#332)

`Domain/Banking/BankConnectionService` stores a workspace/account/provider
connection with only a validated secret *reference* (see `docs/API.md`). It
requires the registered provider's owning app to be enabled, uses
`FinanceApi::requireModuleCapability` (`bank.read`, `bank.manage`) and writes an
actor audit event per transition. This slice makes no remote bank request.

A future scheduled worker must follow this boundary:

- It runs as its own dedicated **service actor** (a reserved non-user identity
  recorded in audit rows); it never impersonates or reuses a workspace member's
  session.
- It obtains work only through `BankConnectionService::executionContext()`, which
  returns `null` (no execution) when the connection is paused or revoked, the
  owning app is disabled or no longer registers the provider, or the account or
  currency no longer matches.
- The provider transport resolves the credential server-side, from the
  reference, in a vault. The credential is never placed in
  `BankConnectionContext`, an HTTP response, a log or the browser.
- `BankConnectionContext::$providerAccountRef` (#387) is an optional, non-secret
  provider account identifier (1-20 digits) that a `bank.manage` operator
  authorized when creating the connection. It is an authorization, NOT proof of
  account ownership, and is immutable (revoke and create a new connection). It is
  `null` for legacy connections; a provider that needs a confirmed account must
  compare it with the account it is provisioned to read and fail closed when it
  is `null` or different. Providers that do not need it are unaffected. Only a
  masked form is ever exposed; audit events, errors and logs never carry it.
- Provider `fetch()` is never callable with caller-chosen arguments from HTTP. The
  only route (`POST .../connections/{id}/sync`, `bank.manage`, #361) runs
  `BankSynchronizationService::run()`, which derives the window itself.
- Progress is persisted only through `BankSyncCheckpointService` (#352): a worker
  acquires an expiring lease with a fencing token, renews it, completes
  half-open `[start, end)` windows (never incomplete or backwards) and releases
  it. A stale holder is rejected; audit rows use the reserved service actor
  `BankSyncCheckpointService::SERVICE_ACTOR`. History survives revocation. There
   is no transport or payment execution; the only scheduler is the opt-in
   `BankSynchronizationJob` (see Scheduled catch-up (#372)).

### Scheduled catch-up (#372)

`BankSynchronizationJob` is a native `TimedJob` (300 s by default, overridable by the
`bank_sync_interval` app value clamped to 60–3600 s; time sensitive, no parallel runs).
After a connection's closed-day windows are caught up, the same pass calls
`BankSynchronizationService::refreshRecent()`, which re-reads the previous and the
current UTC day (bank dates are local, so the previous UTC day is re-read until it is
closed at the bank) through the same gate, lease and verified staging, without moving
the checkpoint: a new bank movement appears as pending evidence within one interval
(each pass handles at most `CATCHUP_CONNECTIONS` connections, so more connections or a
delayed system cron add passes); a successful refresh clears a previous failure status,
already staged entries replay idempotently and a changed entry is `sync_evidence_conflict`. Upgrades register it through migration
`Version004100Date20261211052325` in `postSchemaChange()` (proved by
`tests/ci/upgrade-saas-snapshot.php`, which asserts `IJobList::has` after upgrade).
Clean installs skip `postSchemaChange()`, so there `BankConnectionService::setAutoSync`
registers the job when a connection is first enabled. The installed integration
assertion on `IJobList::has(BankSynchronizationJob::class, null)` runs after
`setAutoSync`, so it proves that fallback and does not establish migration
registration on a clean install. The job is
**opt-in per connection**: `lfb_connections.auto_sync` defaults to 0 and is
changed only by `POST .../connections/{id}/auto-sync` (`bank.manage`, optimistic
`expectedVersion`, audited as `auto_sync_on`/`auto_sync_off`). The job runs with
no user session as `BankSyncCheckpointService::SERVICE_ACTOR`, stores no
credential and only calls `BankSynchronizationService::run()`, so eligibility
(`requireExecutionContext`: active, enabled app, read-only, matching account and
currency, plus a session-free workspace lifecycle gate: non-archived workspace
and, for SaaS scopes, environments enabled, managed mode on, confirmed binding,
active environment and group; for a legacy governance-bound workspace, managed mode
on and the bound Nextcloud group still existing; an unbound workspace only while managed
mode is off, with no instance-admin override; this lifecycle gate applies only to the
scheduled path via `requireScheduledExecutionContext`, manual `POST .../sync` keeps its
previous access rules),
the fenced lease, the durable checkpoint and pending-evidence staging
are unchanged. Per execution it scans at most 10 opted-in active connections by
ascending id across workspaces (`BankConnectionService::scanAutoSync`), runs at
most 3 windows per connection (so at most 30 windows per execution), skips
archived or suspended scopes without consuming the page, and stores the keyset cursor in the app value
`bank_sync_scan_cursor`, wrapping at the end, so connections beyond one page are
eventually reached. A failure or `sync_lease_held` (overlap with a manual run)
skips that connection only; a failed or contended window never advances its
checkpoint, but windows that already completed earlier in the same execution
keep their advance, and a failure after `complete()` has committed (for example
the final checkpoint read) leaves the checkpoint advanced. The scan also bounds
rows examined (not only returned) and resumes after the last examined row. The
opt-in is rechecked before each scheduled window, so disabling stops further
scheduled fetches (manual runs are unaffected). Only codes and
counters are logged. Nothing is posted, matched or paid. Remaining provider
prerequisite: an installed provider app that registers a transport and resolves
credentials server-side; without one the job finds no eligible connection.

### Provider failure-code contract (#373)

`BankSynchronizationService::providerFailureCode()` is a closed allowlist applied
at the provider boundary (`fetch()` and result collection); core and staging
failures keep their previous identifiers through `failureCode()`. Provider
codes (documented in `BankProviderInterface`): `sync_rate_limited` (HTTP 429),
`sync_access_rejected` (422), `sync_provider_unavailable` (503),
`sync_binding_mismatch` (422), `sync_review_required` (422) and
`sync_reader_unavailable` (503). Core codes keep their behavior. Any unknown,
malformed, overlong or free-text code and any non-`DomainException` becomes
`sync_provider_failed`; the provider exception is never chained, stored, logged
or returned. Failure audit, pending evidence, checkpoint and lease semantics are
unchanged: a failed or rate-limited window never advances the checkpoint, is
never an empty window, and a retry of the same window can succeed. The Sicoob
provider does not adopt the codes yet (separate follow-up).

### Bounded synchronization lifecycle (#361)

`BankSynchronizationService::run(spaceId, connectionId, holder?, historyDays?)`
composes the existing services and adds no parallel facility:

1. `BankConnectionService::requireExecutionContext` (active, read-only, enabled
   app, authorized account and workspace). Nothing is written before it passes.
2. `BankSyncCheckpointService::acquire` (fenced lease, TTL 300 s).
3. The window is derived from the durable checkpoint: incremental from the
   stored `window_end`, initial from `historyDays` (default 90, max 366) back.
   Windows are whole UTC days, at most 31 days, ending at the last completed UTC
   day. `hasMore` tells the caller to run again to catch up.
4. The registered provider returns at most 1000 entries per window
   (`MAX_WINDOW_ENTRIES`); more (`sync_result_too_large`), a duplicate entry
   identity, an entry outside the half-open window, a non-entry value or any
   exception is a failure.
5. `BankSyncBatchPlanner` orders the entries by (date, provider entry identity)
   and splits them into chunks of at most 100 (`MAX_ENTRIES`).
   `ProviderStatementIngestionService::accept` stages each chunk as PENDING
   evidence under the batch key `sync-c{connection}-{start}-{end}-{fingerprint}`;
   identities come only from the provider entry id, so a replay is idempotent
   even when a late entry changes the chunk boundaries. The lease is renewed
   before and after every chunk; a stale worker fails with `sync_lease_stale`.
6. `BankSyncCheckpointService::complete` advances the checkpoint and writes the
   safe status only after staging was verified. The lease is renewed before each
   step and released in `finally`.

Restart, interruption and an expired lease need no recovery step: the next run
resumes from the durable checkpoint and replays the same window idempotently.
Pending evidence staged by a run that failed before `complete` is kept. Revoked,
paused, disabled or expired connections are rejected before any write and their
records are preserved.

Reconnect, identity and overlap: the `lfm:` identity of a staged entry is derived
from provider id, bank account id and provider entry id, never from the
connection id. The checkpoint, by contrast, is per connection. Revoking a
connection and creating a new one for the same account therefore starts with an
empty checkpoint (the revoked connection's checkpoint stays readable and
untouched), re-reads the initial window, and deduplicates against earlier
synchronizations and pending rows already stored under the same identifier:
identical entries are skipped (same transaction ids, no new `lfb_transactions`,
audit, journal or balance change); the same window replayed is idempotent. An
entry whose amount, date or description differs from the stored evidence is a
conflict (`bank_import_conflict` from the ingestion, surfaced by the run as
`sync_evidence_conflict`) that rejects the whole batch and leaves the new
checkpoint unadvanced. CSV/OFX statement rows and provider rows share the
`lfb_transactions.external_id` space and its database identifier equality: a
statement row whose id is the provider's `lfm:` identifier is the same evidence
(replay when identical, `bank_import_conflict` when it differs), in either order.
Otherwise the provider derivation (`bank_provider`, provider, account, entry id)
never collides with the movement-import identity of
`MovementImportService::externalId`.

Operational limits: one window per call; one run per connection at a time
(`sync_lease_held`); 100 entries per batch, 1000 entries and 31 days per window; a failure in any
batch records only the safe code, keeps the pending evidence already staged and does not advance the
checkpoint (the retry re-ingests idempotently, creating no accounting entries or balance changes); an empty result is
treated as a complete empty window; periodic execution exists only through the
opt-in `BankSynchronizationJob` (Scheduled catch-up (#372)); no live bank request, payment, Pix, posting
or reconciliation. Tests use a synthetic injected provider only.

### Provider statement staging

`ProviderStatementIngestionService::accept(spaceId, connectionId, batchKey,
entries, currency?)` accepts one bounded batch (1–100 `BankStatementEntry`) from
a registered provider as **pending evidence only**:

- Authority is `BankConnectionService::executionContext()` (a `null` context
  rejects the batch with `connection_unavailable`) plus the workspace
  `imports.enabled` policy (`module_disabled`). A supplied currency must match
  the connection and account currency (`import_currency_mismatch`).
- Rows and audit events use the reserved core-owned service actor
  `librefinance:bank-provider`. It is a constant, never a provider value or the
  session user; a Nextcloud user id can never contain `:`.
- External IDs are derived in the manual-import `lfm:` space per account, and
  deduplication/conflict rules are the manual ones, including the database's own
  identifier equality. Identical rows are skipped; any conflicting row rejects
  the whole batch (`bank_import_conflict`) in one transaction.
- `lfb_provider_batches` makes replays idempotent and concurrent submissions
  safe (`provider_batch_conflict` for the same key with another payload).
- Cutoff: the transaction's first write locks the connection row, then the
  account is reserved, before any read. A concurrent pause or revoke waits until
  the batch commits, so a stop that has returned success is ordered after every
  batch it did not wait for; later batches get `connection_unavailable`.
- An archived workspace is rejected with `space_not_found`, like manual import.
- It writes no journal, match or payment, calls no bank and never reconciles.
  Manual CSV/OFX imports keep their session actor.

## Import source registration

Optional apps that provide migration adapters register through
`RegisterImportSourcesEvent` with an `ImportSourceInterface` descriptor (source
ID, contract version, owning app ID, formats, module capabilities and a factory
returning the existing `DiscoverySource`). The registry marks each provider
`available`, `disabled`, `incompatible`, `unauthorized`, `duplicate` or `invalid`
and only `available` ones can start a bounded read-only preview. This is
independent of `RegisterModulesEvent`/`ModuleDescriptor`: a descriptor has no
write-grant field, and destination permissions and writes stay in core. Contract
and handoff: `docs/SOURCE-DISCOVERY.md`.

## Fiscal document sources

An app that stores authorized fiscal documents (for example NFS-e) offers them
to reports and accounting modules without exposing its tables. It implements
`OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface` and registers it when
core dispatches `RegisterFiscalDocumentSourcesEvent`.

Register the listener in the app's `Application::register()`:

```php
$context->registerEventListener(RegisterFiscalDocumentSourcesEvent::class, RegisterSource::class);
```

The listener offers the source:

```php
/** @template-implements IEventListener<Event> */
class RegisterSource implements IEventListener {
    public function __construct(private ExampleSource $source) {}

    public function handle(Event $event): void {
        if ($event instanceof RegisterFiscalDocumentSourcesEvent) {
            $event->register($this->source);
        }
    }
}
```

The source reads what the app already stored (`ExampleMapper` is the app's own
table mapper):

```php
class ExampleSource implements FiscalDocumentSourceInterface {
    public function __construct(private ExampleMapper $mapper) {}

    public function id(): string {
        return 'example';
    }

    public function appId(): string {
        return 'example_app';
    }

    public function label(): string {
        return 'Example documents';
    }

    public function documents(int $spaceId, string $from, string $to, string $afterKey, int $limit): array {
        // WHERE space_id = :spaceId AND competence BETWEEN :from AND :to
        //   AND document_key > :afterKey ORDER BY document_key LIMIT :limit
        $rows = $this->mapper->findPage($spaceId, $from, $to, $afterKey, $limit);
        return array_map(static fn (ExampleRow $row): FiscalDocument => new FiscalDocument(
            key: $row->documentKey,
            model: 'nfse',
            direction: 'outbound',
            status: $row->cancelled ? 'cancelled' : 'authorized',
            number: $row->number,
            issuedAt: $row->issuedAt,
            competence: $row->competence,
            issuerTaxId: $row->issuerTaxId,
            counterpartyTaxId: $row->takerTaxId,
            totalMinor: $row->totalMinor,
            currency: 'BRL',
            taxes: [new FiscalDocumentTax('ISS', $row->totalMinor, $row->issMinor, '5.00', withheld: false)],
            invoiceId: $row->invoiceId,
        ), $rows);
    }
}
```

- Core checks `reports.read` in the workspace before it calls `documents()`. The
  source must return only documents of `$spaceId`: core cannot detect one of
  another workspace.
- Order by key as bytes (`strcmp`), strictly ascending. A database collation that
  ignores case can break this order.
- Core asks for one document more than the page of 200 to know whether another
  page exists, so honor `$limit` instead of a fixed page size.
- Keep cancelled and replaced documents in the list, with their `status`.
- Amounts are integers in minor units, and `rate` is a decimal string.
- Do not call a government service, write anything or return credentials.
- A page out of order, out of the range or too long returns 502
  `fiscal_source_invalid`; an exception returns 503 `fiscal_source_unavailable`,
  and its message goes only to the server log.

Consumers use `GET /spaces/{spaceId}/fiscal-documents` (see `docs/API.md`) or, in
a module, `FinanceApi::fiscalDocuments()`. The integration suite covers this
contract with the synthetic app in
`tests/integration/fixtures/librefinance_fieldtest`.

## Atomic financial model

An internally issued commercial invoice creates one linked financial
obligation, with a unique relationship in `lf_invoice_obligation_links`.
A validated ledger allocation is the **only** permitted path to pay that
linked obligation. Updating the invoice payment projection and creating its
obligation settlement happen in the **same SQL transaction**. The obligation
settlement retains the journal reference. Direct settlement or cancellation
of an invoice-linked obligation returns 409, preserving the accounting audit
trail and blocking duplicate payment paths.

Invoices issued **before** this version are not auto-linked by number or
contact: their identity and pre-existing payments need a reconciliation
procedure, not a guessed data migration. A new commercial invoice is not
a government-issued fiscal document.

## Upgrade from the former four separate finance modules

Before upgrading an existing development installation, record the exact
revisions of every installed finance app and take a **verified, restorable** database snapshot.
Temporarily stop financial writes. Disable, **do not uninstall**, the former
Banking, Invoicing, Obligations and Reports apps; uninstall handlers may remove
historic financial tables. Upgrade core while keeping the former Import app disabled, run
`occ upgrade` and compare row counts, per-space balances, foreign references
and the installed route contract with the snapshot. The core retains historic
table names and does not infer or recreate old invoice payment relationships.
If an upgrade check fails, restore the matched database and original app
versions, not a partial schema. The disposable restoration rehearsal is
described in [testing](TESTING.md); it is a qualification runbook with an
disposable script in `tests/ci/upgrade-import.sh`: it runs explicitly with
`LF_UPGRADE_SCENARIO=restore` and is chained after the `saas` scenario (opt out
with `LF_UPGRADE_RESTORE=no`) on SQLite, PostgreSQL and MariaDB. An
unsupported prerequisite fails by default (exit 3); only the explicit opt-out
`LF_UPGRADE_RESTORE=optional` prints `UNSUPPORTED` and exits 0. An engine
counts as verified for restore only when its recorded run shows
`RESTORE-EVIDENCE` (job log and step summary); any other engine is an explicit
`UNSUPPORTED` combination. Import-mapping records appear only as statement
matches in the saas seed. No execution is claimed before a run exists. It is not a production backup procedure, a
certification or an activation.
An issued invoice without a verified
obligation link must be reconciled before payment allocation.

For schema ownership and testing details, see [schema](SCHEMA.md) and
[testing](TESTING.md).

## Extension development requirements

Keep migration a manager-only built-in feature and fiscal integrations separately
installed, secure, reviewable and enabled deliberately by administrators. A workspace manager
may toggle availability **for that workspace** but cannot install arbitrary
PHP code. Data writes must use a transaction-scoped bank account reservation
`FinanceApi::reserveBankAccountsForWrite()`, and must not import
Nextcloud-private APIs from `OC\` classes as a compatibility contract.

The UI still uses a fixed map of approved screens. Versioned safe third-party
UI extension points, l10n (including English), multi-currency conversion,
live banking, fiscal homologation and accounting certification are **future
work**, not delivered by the consolidation.


### Named operation authorization

Existing optional apps may continue to call `FinanceApi::requireModule()`
with a valid minimum role. New core operations use
`requireModuleCapability(spaceId, moduleId, capability)`, which checks
financial authority, installed module minimum, per-space enablement and
effective policy. Report and import operations additionally require their
own canonical domain to be enabled, independently of the caller module.
No unknown role or capability is implicitly a viewer.

### Read-only financial data for modules

Extension modules that compute over realized money (for example a cooperative
production calculation) read it through PHP, never through `lf*`/`lfi*` tables.
Every method is read-only, scoped to one space, starts with
`requireModuleCapability` and returns money as integer minor units of the book
currency with `currency`, `currencyPrecision` (`null` = unknown) and
`currencyMetadataVersion`. The caller converts at its own boundary (no float).

- `cashEvents(spaceId, moduleId, from, through, ?cursor, limit = 200)`
  (`ledger.read` + `invoice.read`): every realized receipt or payment whose
  booking date is in `[from, through]`, each economic event exactly once:
  `allocation` (native document allocation, dated by its journal, key
  `alloc:<id>`), `historical_payment` (an imported document's source payment,
  `hist:<id>`, reported even when no journal was posted for it; the cash-basis
  `hctx:` journal of that payment is its `journalId` and is never reported
  again) and `journal` (any other posted journal with a non-zero net on
  bank/cash accounts, `journal:<id>`). When that `hctx:` journal is also
  allocated to a native document, the money is reported once, as the
  `allocation`, and the imported payment is not reported. Historical transfers
  (`hctr:`), historical openings (`hcop:`), native opening balances (`opening:`,
  confirmed opening balances), reversals of any of those and bank-to-bank
  journals are excluded, also when a document allocation claims the journal
  (such an allocation is not an event). `reversed` marks a journal
  that has a posted reversal; the reversal itself is a `journal` event with
  `reversalOfJournalId`. `direction` is `in`/`out` and `amountMinor` is the
  magnitude. The cursor is opaque and bound to the window (`invalid_cursor`
  otherwise); `nextCursor: null` means the walk is complete. Every event is in
  the book currency: an imported source payment recorded in another currency
  (legitimate, for example a USD bank account in a BRL book) is never
  converted or mixed in. It is skipped, and each page reports
  `skippedForeignCurrency` (how many such rows that page walked past; summed
  over the whole walk each row counts exactly once) and
  `skippedForeignCurrencyKeys` (their `hist:<id>` keys in walk order, at most
  50 per page). Skipped rows advance the cursor, so a window holding only such
  rows ends normally. A module that must not compute over a partial window
  refuses or warns when the total is non-zero. Errors: `invalid_date`,
  `invalid_period`, `invalid_limit` (1..200).
  Paging is **not a snapshot**: every page reads the current state, so a
  posting, allocation, reversal or import committed mid-walk may be missed or
  change an event already returned (for example its `reversed` flag). When a
  consistent total matters and a write may have happened during the walk,
  re-walk the window from the start.
  Known overlap: an imported document payment without a posted cash-basis
  journal is a `historical_payment` with `journalId: null`; if the same cash
  was also imported as a separate bank movement (its own journal, not linked
  to the document), that journal is also a `journal` event and the money is
  counted twice. The core cannot tell them apart; the module reconciles them.
- `documents(spaceId, moduleId, ids = [], ?kind, ?dueFrom, ?dueThrough, ?statuses, afterId = 0)`
  (`invoice.read`; also `obligations.read` unless `kind = 'invoice'`): sales
  invoices and bills with lines, by up to 500 ids (foreign or unknown ids are
  absent) or by due-date window (50 per page, `nextAfterId`). `paidMinor` is
  the native allocated amount. An imported document keeps its source paid
  amount as evidence only: `historical`, `sourceStatus`, `evidencePaidMinor`
  (`source_paid_minor`) and `historicalPaymentsMinor` (dated source payments
  in the document's direction). An imported fully paid document is `paid` with
  `paidMinor = 0`; use the evidence fields. `createdByModule` (`{moduleId, reference}` or `null`) marks
  a bill created through `createModuleBills()`. `notes` is the free text of the
  document (several lines, up to 10000 characters): the source document's notes
  of an imported document, else the notes a module wrote with `createModuleBills()`,
  else `null`. `archived` (deleted in the source
  system) is returned with `archived: true`; `removed` draft tombstones never.
  Each line has its `id` (the stored line id, which keys the values of
  `invoice_line`/`bill_line` module fields; a draft edit gives its lines new ids)
  and `lineNo`. Each line has `taxRuleId` (single-rule lines) and `taxComponents`: empty for
  single-rule and untaxed lines; for a multi-component line (`taxRuleIds`,
  `taxRuleId: null`) one entry per component read from the stored snapshot,
  `{taxRuleId, code, sourceTaxId, kind, rateBps, inclusive, taxMinor,
  withheldMinor, baseMinor, recorded}`, plus the line `discountMinor`.
  Historical recorded withholdings come with `recorded: true`,
  `taxRuleId: null`, the source label as `code` and the source tax id as
  `sourceTaxId`: evidence, never a core rule. A snapshot that does not
  reconcile with the stored amounts yields no components, so a reader that
  needs them must fail closed on the line's non-zero `taxMinor`/`withheldMinor`.
- `categoryTree(spaceId, moduleId, afterId = 0)` (`categories.read`): every
  category with `parentId` and `active`, parents and inactive imported
  categories included (100 per page).
- `taxRules(spaceId, moduleId, afterId = 0)` (`invoice.read`): every dated
  tax-rule revision of the space with `id`, `code`, `label`, `kind`, `rateBps`,
  `inclusive`, `validFrom` and `validThrough` (`null` when open-ended), by id
  (200 per page).
- `fiscalDocuments(spaceId, moduleId, sourceId, from, to, afterKey = '')`
  (`reports.read`): the documents of one registered fiscal document source
  (`RegisterFiscalDocumentSourcesEvent`) with competence in `[from, to]`
  (at most 366 days), as the REST listing returns them (`key`, `model`,
  `direction`, `status`, `number`, `competence`, tax ids, `totalMinor`,
  `invoiceId`, `taxes`), 200 per page by key; pass `nextAfterKey` back as
  `afterKey`. A misbehaving source fails closed.
- `contactsByIds(spaceId, moduleId, ids)` (`contacts.read`): up to 500 contacts
  as a list ordered by `id` (foreign or unknown ids are absent), each with `id`,
  `name`, `kind`, `taxId` and `active`.
- `contactsByTaxIds(spaceId, moduleId, taxIds)` (`contacts.read`): up to 500
  normalized tax ids (1..40 digits or upper-case letters: a CPF, a numeric or
  alphanumeric CNPJ); returns, as a list ordered by `id`, every contact of the
  space whose stored tax id with `.`, `/` and `-` removed and upper-cased
  equals one of them (`normalizedTaxId`), inactive contacts included. Several
  contacts may share a tax id: the module decides.
- `payeeDestinationStatus(spaceId, moduleId, ids)` (`contacts.read`): for up to
  500 contacts of the space (foreign or unknown ids are absent), `activeCount`
  of active payment destinations and `preferred`, the one payments would use
  (`null` when none): `id`, `method`, `masked`, `verified` and `destination`,
  the full Pix key or bank account only for a caller with `payees.read`
  (otherwise `null`). Lets a module list, for example, the members who still
  lack a Pix key or account before paying them. Read-only.
- `customFieldValues(spaceId, moduleId, entityKind, entityIds, fieldKeys)`
  (`custom_fields.read`, plus `invoice.read` for `invoice`, `invoice.read` and
  `obligations.read` for `bill`, `ledger.read` for `journal`): custom field
  values of up to 500 sales invoices, bills or journals, for up to 30 field
  keys, as `{entityId: {fieldKey: value}}` with the stored type (text, number
  string, boolean, select option label). Only active, API-visible workspace
  definitions are read (module fields go through `moduleFieldValues`), so the answer does not depend on the caller's role; unknown keys or
  ids, other spaces and cleared values are absent. This is how a module reads
  entry adjustments that an import keeps in core custom fields (for example the
  legacy `transaction_of_month`, `discount_percentage`, `production_treatment`
  and `customer_cnpj`).

The caller module's own minimum role, enablement and policy apply. The owning
domains (`librefinance_invoicing`, `librefinance_obligations`) are not yet
required to be enabled for these reads; that mapping is a separate decision.

### Module fields

A module app adds its own fields to core records without core knowing them:
it listens to `OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent` and
registers one `ModuleFieldDescriptor` per field (contract v1). Core keeps
each field as a custom field of the workspace owned by the app
(`lf_custom_fields.owner_app`), so the generic custom field screens, lists,
filters and APIs carry it. Core has no condition on any module: a field
exists only because an enabled app declared it.

```php
// lib/AppInfo/Application.php of the module
$context->registerEventListener(RegisterModuleFieldsEvent::class, ModuleFieldsListener::class);

// lib/Listener/ModuleFieldsListener.php
public function handle(Event $event): void {
    if (!$event instanceof RegisterModuleFieldsEvent) {
        return;
    }
    $event->register(new ModuleFieldDescriptor(
        appId: 'librefinance_example', key: 'default_sector', entityKinds: ['contact'],
        type: 'contact', label: 'Default sector',
        help: 'New bills of this supplier start with this sector.',
        sectionLabel: 'Example production'));
    $event->register(new ModuleFieldDescriptor(
        appId: 'librefinance_example', key: 'sector', entityKinds: ['bill', 'bill_line', 'journal'],
        type: 'contact', label: 'Sector',
        help: 'Who this cost belongs to in the production report.',
        sectionLabel: 'Example production', appliesTo: ['journal' => 'outflow'],
        defaultFrom: ['entity' => 'contact', 'key' => 'default_sector']));
}
```

- Kinds: `company`, `contact`, `item`, `journal`, `invoice`, `bill`, and the
  items of a document, `invoice_line` and `bill_line`. Types: the custom field
  types plus `contact` (the id of a contact of the same workspace; a merge
  repoints it). A key is unique per app (one descriptor may cover several kinds) and
  never changes type.
- `label`, `help` (shown behind a "(?)" beside the field) and `sectionLabel`
  (the heading of the module's fields in forms and details) are plain text.
- `appliesTo` on `journal`: `any` (default), `outflow` or `inflow`. A movement
  is an outflow when the sum of its postings on bank accounts is negative, an
  inflow when positive; a transfer between own accounts (bank legs netting to
  zero) and a journal without bank legs are neither. The screens offer the
  field only there and the server refuses a value elsewhere (422
  `custom_field_not_applicable`).
- `defaultFrom: {entity: contact, key}` on `invoice`/`bill`: a new document
  takes the value of that field of the same app on its contact, unless the
  request gives the field. A contact value that names an archived contact is
  not carried. Core checks only that a contact value names a contact of the
  workspace: rules such as "another contact than the document's own" belong to
  the module.
- Synchronisation is lazy: the first read of the workspace's field definitions
  in a request dispatches the event (once per request) and inserts or updates
  the app's rows under the workspace lock. A field the app no longer declares
  is deactivated, a key used by a workspace field or another app is skipped,
  and the 30 fields per kind limit applies; a skipped field is logged as a
  warning (workspace, kind, key and app). A listener that throws is logged and
  ignored, and a descriptor refused by the registration (a key declared twice,
  a key of the same module declared by another app, over 100 fields) is logged
  as an error of its app. A partial registration deactivates nothing: no field
  is deactivated in a request where a listener threw, nor a field of an app
  with refused descriptors. Inside a transaction (a module calling FinanceApi
  from its own), the synchronisation joins that transaction.
- Owned fields are locked: renaming, changing or deactivating them through the
  REST API answers 409 `module_field_locked`; Field Studio shows them as added
  by the app. They are listed (and their values returned) only while the app is
  enabled for the user; values are kept when it is disabled.
- Item fields (`invoice_line`, `bill_line`) are keyed by the stored line id.
  A draft update replaces its lines (new ids), so the request may send each
  line's former `id`: its values follow it, and the line's `customFields` (by
  field id, `null` clears) override them. Without any `id`, values follow lines
  by position. Each stored line gives its values once. A value of an inactive
  field, or of a field whose app is disabled, sent back by a form is ignored:
  the stored value is carried. The screens offer item fields in a "Fields per
  item" mode of the items table; turning it off clears them.
- Values beside a record that is no longer a draft (a posted movement, an
  issued document, its items, a contact) are written with
  `PUT /api/spaces/{spaceId}/custom-fields/{entityKind}/values/{entityId}`
  `{values: {fieldId: value}}` (module fields only; the capability that
  changes the record, for example `ledger.post` for a journal and
  `invoice.manage` for documents and their items). A removed draft and its
  items are not found (404), archived history and its items are refused (422
  `invoice_archived`).
- Lists show custom fields as optional columns (hidden by default, kept in the
  user's list preferences) and filter by them: see `customField[]` in
  docs/API.md.
- `FinanceApi::moduleFieldValues(spaceId, moduleId, key, entityKind, entityIds)`
  returns the values of one of the module's own fields by entity id (at most
  500; `custom_fields.read` plus the record's read capability) and
  `FinanceApi::setModuleFieldValues(spaceId, moduleId, key, entityKind, values)`
  writes them (`custom_fields.submit` plus the record's write capability), with
  the same validation, in one transaction, returning how many records were
  written. Both accept a field whose declaring app is `moduleId` or that was
  declared for `moduleId` (below); otherwise `custom_field_not_found`.
- `moduleId` (optional, same pattern as `appId`, default `appId`): the
  LibreFinance module whose identity reads and writes the values through
  FinanceApi. An app that serves another module, such as a provider plugin of
  a module, declares the fields with that module's id, and the module handles
  their values with its own capabilities. The field still belongs to the
  declaring app (`owner_app`; `lf_custom_fields.module_id` keeps the module):
  it is listed and locked only while the declaring app is enabled. A key is
  unique per module too: a second app declaring the same key for the same
  `moduleId` is refused and logged, so a module and key name one field.

  ```php
  $event->register(new ModuleFieldDescriptor(
      appId: 'librefinance_example_provider', key: 'sector', entityKinds: ['bill'],
      type: 'contact', label: 'Sector', sectionLabel: 'Example production',
      moduleId: 'librefinance_example'));
  // later, in librefinance_example:
  $api->moduleFieldValues($spaceId, 'librefinance_example', 'sector', 'bill', $billIds);
  ```

### Payable documents (bills) created by modules

An extension module that must publish payables (for example an approved cooperative production run: one
net-production bill per member, reserve bills and the withheld-tax bills due to the tax authority) creates
them through PHP, never by writing `lfi_*`/`lfob_*` tables. Both methods require `invoice.issue`
(manager or owner) on the calling module, plus its own minimum role, enablement and policy; the native
`librefinance_invoicing` rules then apply as for a person: `createModuleBills` needs `invoice.issue` and
`voidModuleBills` needs `invoice.manage` of `librefinance_invoicing`.

- `createModuleBills(spaceId, moduleId, idempotencyKey, bills)` creates 1..200 bills in **one
  transaction, all or nothing**. Each becomes a normal native bill, issued and unpaid, with its payable
  obligation and party snapshot: it is listed, paid, allocated and reported like any other bill and creates
  no journal. Each bill is
  `{contactId, number, issueOn, dueOn, categoryId, country, currency?, lines, reference?, notes?}`:
  an active contact; the native number rule (`[A-Z0-9_./: -]{2,80}` after upper-casing, unique per space,
  so a module prefix such as `PDC_2026-03_<member>` or `FRRA_…` is allowed; duplicates inside one request
  are `duplicate_bill_number`); `issueOn` not inside a closed fiscal period (`fiscal_period_closed`); an
  active **leaf** expense category (`category_not_leaf`, `category_not_found`, `category_kind_mismatch`);
  an ISO country; `currency`, when given, must be the book currency (`bill_currency_mismatch`). Lines
  (1..100) are `{description, amountMinor, withholdings?}` in integer minor units. A positive line is one
  unit at that amount; a negative line is an adjustment (for example an advance already paid) without tax.
  `withholdings` (at most 10 per line, each `{code, label, amountMinor, rateBps?}`) are the amounts the
  module computed (for example INSS and IRPF withheld from a member): they are recorded exactly, never
  recalculated from a rate, and subtracted from the payable (`withheldMinor`). The bill total must stay
  positive. `reference` (≤ 80, for example the run id) and `notes` (≤ 2000) are kept for traceability.
  A required active custom field for bills refuses the request, as for an import.
- The key (`[A-Za-z0-9_.:-]{12,64}`) is namespaced by the module id. An exact retry returns the same
  documents with `replayed: true` and writes nothing, even after the period was closed or a bill was paid
  or cancelled (the current status is returned); another payload under the same key is
  `idempotency_conflict`. Two concurrent identical requests produce the documents once. Call it outside
  an open database transaction (the module records its own state afterwards): inside a caller's
  transaction a failure is not re-read for a concurrent replay, and the key makes the caller's retry safe.
- The result is `{replayed, currency, bills}`; each bill has `id, number, status, contactId, categoryId,
  subtotalMinor, withheldMinor, totalMinor, paidMinor, obligationId, reference`, in request order.
- `voidModuleBills(spaceId, moduleId, idempotencyKey, reason)` commercially cancels, all or nothing, every
  bill this module created under the key (a superseded run) through the native cancellation: each must
  still be issued and unpaid with no allocation, journal claim or settlement (`invoice_not_cancellable`,
  `invoice_has_dependents`, and nothing changes). Already cancelled bills are kept, so a retry is a no-op;
  a key the module never used is `module_bills_not_found`. Documents of another module or key, and native
  documents, are never touched. It is not a fiscal cancellation, and cancelled numbers stay reserved: a
  superseding run uses new numbers (for example a revision suffix) under a new key.
- Each document carries a marker: `documents()` returns `createdByModule: {moduleId, reference}` (`null`
  for other documents), and the audit row `invoice.module_bill_created` names the module and reference;
  `voidModuleBills` writes `invoice.module_bill_voided` naming the module and key for each bill it cancels.
  The core UI and REST API show module bills as ordinary bills; people with the native permissions may
  still pay or cancel them there.

Known limits: the native document has no notes field, so `notes` are stored with the module mapping
(`lfi_module_docs`) only; categories classify the whole bill (lines have no category); withholdings are
evidence of amounts, not tax rules, and the separate tax bills to the government are the module's own
bills.

### Journals posted by modules

An extension module that must record a non-cash accounting fact (for example the capital retained from
each member's production in a payroll closing, to be regularized later) posts it through PHP, never by
writing `lf_*` tables. Both methods require `ledger.post` and `ledger.reverse` (manager or owner) on the
calling module, plus its own minimum role, enablement and policy.

- `postModuleJournals(spaceId, moduleId, idempotencyKey, journals)` posts 1..200 balanced journals in
  **one transaction, all or nothing**, through the normal ledger boundary. Each journal is
  `{date, description, reference?, lines}`: `date` `YYYY-MM-DD` outside a closed fiscal period
  (`fiscal_period_closed`); `description` 1..255 characters (the journal memo); `reference` ≤ 80 for
  traceability (for example a run id); `lines` 2..50, each `{accountId, debitMinor | creditMinor,
  memberContactId?}` with exactly one side, a positive integer of minor units of the book currency;
  debits must equal credits (`unbalanced_journal`). Every account must be an active leaf account of the
  space in the book currency (`account_not_found`, `account_not_postable`, `account_currency_mismatch`)
  and **never a bank account** (`bank_account_not_allowed`): module journals change no bank balance and
  are never cash events (`cashEvents()`). `memberContactId` must be a contact of the space
  (`contact_not_found`). A required active journal custom field refuses the request, as for any journal.
- Member attribution: each line with `memberContactId` **on an equity-class account** (the member's
  capital leg, the same rule as the imported capital positions) is attributed to that contact in
  `lf_member_equity` with the classification `retained_pending` (origin `production`, competence = the
  journal's month, evidence `module-journal:<ledger key>`). It means "capital retained, still to be
  regularized": the member equity report neither counts it as capital or reserve nor lists its posting as
  unattributed, and the imported capital positions (`lf_member_capital_positions`, the cota parte position
  report) are not read or changed. Use accounts distinct from the subscribed and unpaid capital accounts
  of the positions; a line without a member on an equity account is reported as unattributed like any
  other equity posting. `memberContactId` on a non-equity leg (for example the liability debited by a
  retention) is validated but not attributed, so summing a member's attributions gives the retention
  (credit on the equity account) instead of zero. Repair migration `Version006500Date20261219060000`
  removes the attributions an earlier version wrote on non-equity legs of module journals.
- The key (`[A-Za-z0-9_.:-]{12,64}`) is namespaced by the module id (`lf_module_journals`). Each journal's
  ledger key is derived from the module, the key and its position (`mj:` and 48 hex digits); the core
  reserves the `mj:` prefix for other module writes (`reserved_journal_key`), and a journal that already
  holds a derived key is never adopted (`idempotency_conflict`). An exact retry returns the same journals
  with `replayed: true` and writes nothing, even after the period was closed; another payload under the
  same key is `idempotency_conflict`. Call it outside an open database transaction (the module records its
  own state afterwards); inside a caller's transaction a failure is surfaced as is and the caller retries.
- The result is `{replayed, currency, journals}`; each journal has `seq, journalId, reference,
  reversalJournalId, postings` (`id, accountId, amountMinor` debit positive, `memberContactId`), in
  request order.
- `voidModuleJournals(spaceId, moduleId, idempotencyKey, reason)` reverses every journal of the key
  through the native reversal (dated today, so the current period must be open) and carries each member
  attribution to the reversal posting, so the member's pending retention nets to zero. It is convergent
  rather than atomic: each journal is reversed in its own ledger transaction and recorded, journals
  already reversed are kept, so a retry completes an interrupted void and a repeated void changes
  nothing. `reason` 1..255 is stored; a key the module never used is `module_journals_not_found`.

Known limits: module journals carry no category, custom field or dimension allocation; a person with
`ledger.reverse` may still reverse a module journal in the core UI (the module's record then keeps
`reversalJournalId: null`).

### Module descriptor version negotiation

The existing constructor of ModuleDescriptor defaults to contract version 1.
An extension may pass an explicit contractVersion as the final constructor
argument. Versions must be positive integers within the supported descriptor
range (1–65535). A descriptor targeting a newer contract can be registered,
but is excluded from discovery and all module authorization until the core
supports that contract. The core currently supports version 1 only.

The authorized module list includes contractVersion. This additive field
does not change module roles, workspace flags, restrictive policies or native
route ownership. Incompatible extensions cannot provide navigation URLs or
gain authorization. Existing NFS-e draft registrations remain compatible.
This is the module descriptor negotiation boundary, not a promise of
compatibility for future public service or event versions.

### Module states and conformance coverage

A registered descriptor is usable only when all of the following hold, checked
server-side by `ModuleService` on every request:

| State | Behavior |
| --- | --- |
| Compatible and app enabled for the user | Discovered; still subject to role floor, per-space flag and policy. |
| Disabled in the workspace | Listed with `enabled: false`; data requests return `module_disabled` (403). |
| App unavailable (not installed or not enabled for the user) | Not discovered; `requireEnabled`, `requireEnabledForCapability` and `toggle` return `module_not_found`, even for a finance owner. |
| Incompatible `contractVersion` | Not discovered; same `module_not_found` result. |
| Built-in ID claimed by an extension | Ignored; the built-in role floor and version stay. |

Tests added in `tests/integration/modules.php` (synthetic descriptors
registered through the real OCP event dispatcher; the listener is deactivated
afterwards and the session is restored) cover the unavailable-app, future-version
and built-in-shadowing rows. The existing NFS-e cases cover the real enabled,
disabled and policy-blocked paths. Unit tests for version rules live in
`tests/php/Unit/PublicAPI/ModuleDescriptorTest.php`. Run the
installed-Nextcloud integration suite and PHPUnit to verify them.

Known limits: the integration fixture cannot register an *enabled* app with a
future version without installing an app, so the incompatible case there also
has an unavailable app; the version-only rule is covered by the unit test and
by the `isCompatible()` filter in discovery.

### NFS-e screen

The NFS-e screen comes from the `librefinance_nfse` app through the module screens extension point (`docs/MODULE_SCREENS.md`); core keeps no NFS-e view. `librefinance_nfse` stays in the `financeApi` allow-list.

### Cooperative production screens (`librefinance_coop_production`)

The cooperative production screens come from the `librefinance_coop_production`
app through the module screens extension point (`docs/MODULE_SCREENS.md`); core
keeps no production view. The screen calls its routes, and those of the
`librefinance_kimai` and `librefinance_coop_librecode` apps it declares, through
the context the core passes, so the three apps stay in the `financeApi`
allow-list. The static menu entry `cooperativeProduction` stays: the app's screen
takes its place. The menu entry "Produção cooperativista"
is shown only when the server lists the module as enabled for the workspace;
the module descriptor requires the manager role, so the core does not list it
for other roles, and the entry is also manager-only. The PHP gate of the module
stays authoritative on every route. The module's page route redirects to
`?view=cooperativeProduction`.

| Section | Module routes | Legacy report it replaces |
| --- | --- | --- |
| Closings | `GET /runs`, `POST /competences/{m}/runs`, `POST /runs/{id}/approve` (`supersede`), `POST /runs/{id}/publish`, `POST /runs/{id}/unpublish`, `GET /runs/{id}/publication` | Fechamento mensal (`acoes/make_producao`) |
| Calculation memory | `GET /runs/{id}`: blockers, warnings, indicators with formulas, members (CSV export), input lines counted or excluded with their reason (document lines open the documents screen), publication bills | Memória de cálculo, Produção por cooperado, Entradas e saídas, Faturas para conferência (excluded `draft`/`unpaid` lines) |
| Statement | `GET /runs/{id}/members/{memberId}`, printable, CSV | Demonstrativo do cooperado |
| Hours | `GET /hours/{m}`, CSV and Kimai imports, manual contracted hours, customer mappings | Horas por cooperado, Apontamentos detalhados (per member and customer, not per timesheet entry) |
| Members | `GET`/`POST /members`, versions, Kimai links | Configuração do cooperado |
| Overrides | `GET`/`PUT`/`DELETE /overrides`; imported entry custom fields read as defaults | Legacy custom fields of entries |
| Historical closings | `POST /closings/import` (CSV or JSON file read in the browser), result per competence or row errors | — |
| Settings | production settings and category roles, publication settings, Kimai connection | Configuração, Categorias |

Error codes are mapped to closed messages; an unknown `422` code is shown as
the code, never the response body. CSV exports are built in the browser with
formula-neutralized text cells and exact cents.

### Optional-app qualification and handoff

Delivered, as test source (execution is done by CI, not claimed here):

- Reusable conformance closures in `tests/integration/modules.php`
  (`$assertModuleConformance`, `$assertWorkspaceDisabled`) that take a module ID
  and check: not-enabled and incompatible descriptors are not discovered and
  answer `module_not_found`; a built-in ID claimed by an extension is ignored;
  a workspace-disabled module answers `module_disabled`; an app-owned route
  outside the app namespace is rejected at construction. Listeners are always
  removed in `finally`.
- Scoped denial and revocation in the same file: a synthetic Nextcloud group
  administrator without financial capability is denied by listing,
  `requireEnabled`, `requireEnabledForCapability` and `toggle`; disabling the
  module or revoking a member denies later requests; re-enabling restores
  access; ledger and audit row IDs are identical before and after.
- Descriptor version boundaries (0, 1, 2, 65535, 65536), route ownership and
  injection cases in `tests/php/Unit/PublicAPI/ModuleDescriptorTest.php`.
- Real-browser navigation in `tests/e2e/saas-module-policy.spec.mjs`: the link
  stays inside `/apps/librefinance`, no script or inline handler is rendered,
  disabled or policy-blocked modules have no link, and incompatible or absent
  descriptors are never listed.

#### Compatibility and upgrade handoff for optional apps

1. Declare `contractVersion` 1 (the default). Only version 1 is supported; a
   newer descriptor is registrable but never discovered or authorized.
2. Keep `appId` and `routeName` stable across releases. `routeName` must belong
   to the app (`<appId>.…`, lowercase `[a-z0-9_.]`); only the five built-in
   domains may use `librefinance.page.index`.
3. Core builds the navigation URL with `IURLGenerator::linkToRoute()`; an app
   cannot supply a URL, script or HTML.
4. Authorize every endpoint through the documented `FinanceApi` and
   `ModuleService` gates (`requireEnabled`, `requireEnabledForCapability`).
   Never write core `lf_*`, `lfb_*`, `lfob_*`, `lfi_*` or `lfm_*` tables.
5. Raise `contractVersion` only together with a core release that supports it;
   until then the app is invisible and denied, and its history is preserved.

Assumption: these rules describe current `AccessService` semantics and must be
requalified against the final integrated governance contract before publication.
The Playwright check uses a mocked module list for presentation states; real
discovery and authorization are covered by the integration suite.

## Pix received and refunds (banking)

A bank provider may also implement `PixProviderInterface` (standard Pix API):
the Banking screen then shows, per active connection, the Pix received in a
window of up to 7 days, read live from the bank, and a manager (`bank.manage`)
can refund part or all of one. Refunds move money: each request is recorded in
`lfb_pix_refunds` before the provider is called, carries an idempotency key and
a bank-side refund id, and never exceeds what is still refundable. An unknown
outcome stays `processing` until it is checked again with the bank.

### Bank sync over imported history

When a bank connection starts syncing an account whose statement lines were already imported another way (a statement file or migrated history), a bank entry with the same account, booking date and amount as a line not created by a provider adopts that line instead of inserting a duplicate (one adoption per line; a second movement with the same date and amount is still inserted). Lines staged before this existed are listed by `occ librefinance:bank:fold-duplicates <space> <account>` and folded with `--apply`: only untouched provider lines (pending, never matched, no received Pix, release or adoption) are removed, and their identity adopts the imported line.

### Received Pix seen live

Banks show a received Pix in the Pix API at once but in the account statement
only later, and a Pix paid straight to a key triggers no webhook. For every
auto-sync connection whose provider implements `PixProviderInterface`,
`PixLiveJob` (each system cron pass, at most once a minute) and
`occ librefinance:bank:pix-poll` (to schedule every minute when the system cron
runs less often) read the last two days of received Pix and record each new one
once in `lfb_pix_received`. These rows are provisional information only: no
statement line, journal or match is created, so balances never count a Pix
twice. Each poll then ties provisional Pix to credit statement lines staged
later by the normal synchronization, per amount: same Brasília date and as many
Pix as unlinked lines are paired in order; otherwise a Pix whose only candidate
line (same or next day) no other Pix claims. Lines mentioning Pix are preferred.
Anything ambiguous stays provisional and, after 3 days, is flagged overdue. The
Banking screen shows the provisional Pix and their total per connection, and
the statement list shows who paid next to a linked line.

### Current bank balance

A provider may also implement `BalanceProviderInterface`: the statement balance
review then offers "Compare with the bank balance now", which reads the
account's balance live from the bank (read-only, never posted), fills the
review with it for today (coverage from the first day of the month unless set)
and runs the usual read-only comparison with the ledger. The note next to it
shows the received Pix that are not in the statement yet (already in the
bank's balance) and any amount the bank holds blocked.

## Outbound payments contract (banking providers)

A bank provider app may also implement `OutboundPaymentProviderInterface` to
send money from the connection's account. Core calls it only for payment
batches (lotes) that people approved, from the scheduled `PaymentBatchJob`; see
[PAYMENT-BATCHES.md](PAYMENT-BATCHES.md). An extension module can prepare such a
batch for its payables with `FinanceApi::createPaymentBatchFromPayables()`
(capability `payments.prepare` on the module; the batch is only a draft and
still needs a person to submit and approvers to approve it).

- `outboundCapabilities(context)`: any of `pix_key`, `pix_account` (Pix by bank
  data), `ted`, `internal` (same-bank transfer), `bank_scheduling` (the bank
  itself accepts a future payment date), `pix_key_lookup` (`lookupPixKey()`
  works) and `bank_receipt` (`receipt()` can return the bank's receipts).
- `lookupPixKey(context, keyType, key)`: DICT lookup returning `PixKeyOwner`
  (holder name, masked tax id, ISPB). Core compares the masked tax id with the
  expected payee (`matchesTaxId()`) before paying a key. Without
  `pix_key_lookup` it throws `payment_capability_unsupported`; many bank
  payment APIs offer no DICT lookup.
- `sendPayment(context, OutboundPayment)`: MOVES MONEY. Returns an
  `OutboundPaymentResult` (`sent`, `processing`, `awaiting_bank_signature`,
  `paid`, `failed`, `cancelled`). `awaiting_bank_signature` is not final: the
  bank accepted the payment, but a person must still sign it in the bank's own
  channel (app or internet banking) before it runs; core keeps polling
  `paymentStatus()` and shows it as waiting for that signature.
- `paymentStatus(context, requestKey, bankReference?)` and
  `receipt(context, bankReference)` (`PaymentReceipt`, at most 2 MiB; always
  `null` without `bank_receipt`).

**Bank scheduling is by date.** `bank_scheduling` means the bank accepts a
future payment date, not a time. The provider receives `scheduledFor` and uses
only its calendar date in the bank's own timezone (`America/Sao_Paulo` for
Brazilian banks), ignoring the time of day. Core only hands a payment to bank
scheduling when the scheduled local time does not matter; a payment due at a
specific time is kept by core and sent at that time. A date that is today or
earlier in the bank's timezone is sent as an immediate payment (banks refuse a
schedule that is not in the future).

**Payee tax id.** `OutboundPayment::$payeeTaxId` is optional in the contract,
but some banks require it for a Pix by key (Sicoob's Pix Pagamentos asks for
the payee's CPF/CNPJ and offers no DICT lookup); core passes it whenever it
knows it. A provider whose bank needs data the payment lacks throws
`payment_rejected` without calling the bank.

Value objects validate themselves and throw `InvalidArgumentException` with a
stable code (`invalid_payment_destination`, `invalid_pix_key`,
`invalid_outbound_payment`, `invalid_outbound_payment_result`,
`invalid_pix_key_owner`, `invalid_payment_receipt`). `PaymentDestination` holds
either a Pix key (CPF and CNPJ keys with check digits, lowercase e-mail and EVP,
`+55` phone) or bank data (ISPB, COMPE code, branch, account, account type,
holder name and tax id); `masked()` is the only form meant for screens and
logs, `toArray()` is the canonical form for storage and hashing, and
`OutboundPayment::fingerprint()` identifies the payment apart from its key.

**Idempotency.** `OutboundPayment::$requestKey` (1-35 alphanumerics) is chosen
and recorded by core before the call. The provider must send it as the bank's
idempotency id (or derive the bank id only from it): sending the same key again
returns the existing payment and never pays twice. A bank without idempotency
support must be asked for the key with `paymentStatus()` before every send.
The request key is the only identity of a payment. When the bank wants ids of
its own shape, such as client-generated UUIDs for a payment and for the batch
that carries it, the provider derives them deterministically from the request
key, never at random, so a retry reaches the bank with the same id.
`OutboundPayment::deterministicUuid(requestKey, namespace)` returns a lowercase
RFC 4122 UUID shaped as version 4 (version nibble `4`, variant `10xx`) from the
SHA-256 of the namespace and the key; use a different namespace for each kind
of id (for example `batch` and `item`).

**Rate limits.** When the bank answers HTTP 429 (or otherwise asks to slow
down) the provider throws `payment_rate_limited`; core backs off and retries
later with the same request key. Providers do not sleep or retry on their own.

**One payment per call.** Core sends payments one by one, also for a batch
(lote) of hundreds of payments; the interface has no batch call. A provider
whose bank API takes several items per request may group them internally
later, keeping each item's idempotency by its request key.

**Failures and recovery.** Throw `OutboundPaymentException` with one of its
codes; the message is the code and never carries provider text:

| Code | Meaning | What the caller does |
| --- | --- | --- |
| `payment_not_sent` | the request never reached the bank | may retry with the SAME request key |
| `payment_unknown` | the request may have reached the bank (timeout, transport failure) | must call `paymentStatus()` first; never send again blindly |
| `payment_rejected` | the bank refused it; nothing moved | fix the data; a new attempt uses a new key |
| `payment_access_rejected` | credentials, scope or consent refuse payments | fix the connection |
| `payment_rate_limited` | the bank asked to slow down (HTTP 429); nothing moved | core backs off, then retries with the same key |
| `payment_capability_unsupported` | method or bank scheduling not offered | the bank is not called |
| `pix_key_not_found` | the DICT has no such key | nothing moved |
| `payment_provider_unavailable` | a read (status, lookup, receipt) failed | try the read again later |

Any other throwable from `sendPayment()` counts as `payment_unknown`, and from
the read methods as `payment_provider_unavailable`
(`OutboundPaymentException::normalize()`, which also turns a
`payment_provider_unavailable` thrown by `sendPayment()` into
`payment_unknown`). `paymentStatus()` throws
`payment_not_sent` only when the bank definitively answers that it has no
payment with that key; only then is another send with the same key safe.
`tests/php/Unit/Domain/Banking/Providers/FakeOutboundPaymentProvider.php` is a
deterministic in-memory implementation for tests, including the
"reached the bank, then timed out" case.

## Charges by Pix or boleto (invoicing + banking)

A bank provider may also implement `ChargeProviderInterface`: an issued sales
invoice can then be charged by Pix (immediate, or with a due date) or by
boleto through an active connection. The charge is recorded in `lfb_charges`
before the provider is called, with ids that stay the same on every retry, so a
lost answer is checked at the bank before anything is sent again. When the
bank reports the charge paid (manual check, a webhook hint from the provider
app, or the 5-minute `ChargeRefreshJob`), the invoice is settled once through
the regular cash payment workflow in the name of the user who issued the
charge. When that workflow refuses (taxed invoice, closed period, different
amount paid), the charge stays paid with settlement `manual` for a person to
record. Issuing a charge never takes money out of the account.

### Refunds and disputes

A charge provider may also implement `ChargeRefundProviderInterface`. A person with
`bank.manage` can then return a paid charge, in full or in part. The request is
recorded before the provider is called, and concurrent requests together never pass
the amount paid. Once a day, and on "Check with the bank", the core reads the refunds
and disputes of charges paid in the last 180 days, including refunds made in the
provider's own panel.

LibreFinance never undoes a receipt by itself. The charge answers `needsReview`
while the receipt is in the books and the money was returned or is disputed; a
person checks the statement and reverses the receipt. A partial refund keeps
`needsReview` until then, because the receipt is for the whole amount.

## Screens

A module app brings its own screens in its own script: see [MODULE_SCREENS.md](MODULE_SCREENS.md).
