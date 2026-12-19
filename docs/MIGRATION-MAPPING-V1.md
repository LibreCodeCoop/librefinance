<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Neutral mapping vocabulary v1

Identifier: `librefinance.mapping.v1`. This is an exchange-level vocabulary,
not a public write API, destination adapter, grant of permissions or proof
of financial equivalence. It complements [ADR 0006](ADR-0006-neutral-financial-interchange.md)
and the [coverage matrix](FUNCTIONAL-COVERAGE.md). Ordinary imports do not
require a funding, personnel, fiscal or other optional domain.

## Stable source identity and explicit destination decisions

Boundary (issue #445): the issue-time customer or supplier identity snapshot of
native documents is not part of this vocabulary. Historical import mapping does
not create, infer or backfill a party snapshot; imported documents stay
`unknown`. Fiscal issuance and financial effects are likewise excluded.

Every mapping is bound to the source system, instance, workspace, resource,
record identity, version and verified content hash. A separately authorized
destination workspace and (where applicable) company are selected before a
write-capable mapping can exist. Display labels, currency names, tax IDs,
Nextcloud groups and coincident local numeric IDs are not mapping authority.

The versioned vocabulary below describes source records and relation roles.
An exporter must preserve source fields when their meaning is unknown. A
consumer must declare an explicit supported mapping version and state:
supported, preserve-only, unavailable, excluded, conflicting or denied. Only
a future verified destination planner may authorize a supported mapping;
every row here is non-mutating. Missing or ambiguous relations require a
diagnostic, not automatic creation of accounts, projects or counterparties.

| Resource | Source record semantics | Required relationships and destination owner |
| --- | --- | --- |
| companies, contacts, items, categories, accounts, bank_accounts, taxes | Scoped catalog identities and original state | Accounting/catalog core; bank identity and local chart require independent validation |
| items (`catalog-item-pricing.v1`) | Original SKU, kind, legacy `unit_price_minor`, optional `unit_code`/`unit_label` and separately defined `sale_price_minor`/`purchase_price_minor` (e.g. Akaunting sale/purchase price columns); archived items keep `active=false` | Catalog core; an absent sale or purchase price stays missing (`null`), `0` is an explicit free price, neither is inferred from the legacy price or from each other; amounts are exact minor-unit integers in the workspace currency; already issued document lines are never rewritten |
| currencies, exchange rates | Original amount, currency, scale, date, rate source and immutable version | #44; preserve exact strings and rate metadata, no implicit conversion |
| invoices, invoice_lines, bills, bill_lines | Original commercial document, taxes, discounts, state and lines | #46; parent document, party, items, tax rules; no issuance |
| obligations, settlements, payments | Planned amount, due date, explicit historical paid amount, outstanding balance and original status | #46; `obligation`, `settlement`, `reverses` references, linked accounting records and original payment identity; never execute a payment |
| account opening balances (cutover) | Source `opening_balance`/`current_balance` snapshot, diagnostic only | Never booked automatically. A person verifies the cut-off date and natural balances, previews them with `POST /spaces/{spaceId}/opening-balances/preview` (unresolved or duplicate entries block) and confirms with `.../confirm`, which posts one balanced journal against an explicit equity counterpart through the authoritative posting boundary; accounts with posted history are refused. Comparison fixture: source natural balances vs destination ledger balances (asset +, liability/equity sign-flipped) must show zero difference after confirmation; later corrections use reversal/adjustment (`tests/integration/fiscal-periods.php`) |
| journal_entries, journal_lines | Original posted fact, accounting period, debit/credit and reversal links | #45; account IDs, journal parent, dimensions and linked adjustment, immutable posted facts |
| bank_statements, bank_statement_lines, transfers, reconciliations | Source evidence, opening/closing amounts, paired transfers and reviewed relationships | #47; account, original evidence, linked journals/payments; not inferred postings |
| dimensions | Stable scoped definition, parent and revision | #45; project, unit, purpose, department, funding or other classification. The neutral mapping step only records the proposed operations below and reports unresolved parents as diagnostics; it issues no request. The following write sequence belongs to a separate apply phase that runs only when explicitly authorized: map each source definition to `POST /spaces/{spaceId}/dimensions` and each value to `POST /spaces/{spaceId}/dimensions/{definitionId}/values`, keeping the source code as the stable `code`, mapping the source validity bounds to `effectiveFrom` and `effectiveTo` in the create request (omit a bound only when the source has none; the revise endpoint cannot restore dates after creation, so an omitted `effectiveTo` would accept facts dated after the source value expired), and the parent resolved through the source-to-destination identity map as `parentId` (create parents first and send the destination value ID, never the source ID; if a definition create response is lost after the request may have committed, the retry returns `dimension_code_conflict` (the definition create path raises only that code): page through `GET /spaces/{spaceId}/dimensions` (keyset `afterId`) to find the existing definition, treat a row whose `code` and `label` match the intended source definition as a candidate only, comparing the label after the same trimming the create applies (the service stores the trimmed label, so a committed create of `" North "` is stored as `"North"`), and record its ID only when a verified source-to-destination binding or equivalent provenance (for example an identity-map entry or an audit record of this apply run) proves the apply created it, because an unrelated active definition can share both fields; without that proof report a conflict and keep all of that definition's values deferred (the candidate must also be active: an archived destination definition is never adopted during recovery, because value creation in it fails with `dimension_definition_archived`; report a conflict and keep its values deferred unless an explicitly authorized restore with its current `revision` is performed first, and archive it again afterwards with its fresh `revision`), and otherwise report a conflict, never adopt it by code alone, and keep all of that definition's values deferred; if a value create response is lost, the retry returns `dimension_code_conflict` or `dimension_duplicate_code` (hierarchy validation can reject the duplicate code before the database constraint does); treat both as recovery triggers: read the existing destination value and record its ID only when its definition, `code`, `label` (compared after the same trimming the create applies), resolved parent, effective bounds and an active `status` all match the intended source item, then release deferred children (a matching value that is archived is a conflict: do not adopt or restore it, and keep it and its children deferred); never adopt a row by code alone, and when ownership cannot be verified report a conflict and keep the children deferred; only source roots are created without `parentId`; when a parent does not resolve through the identity map the planner must report a diagnostic and defer that child's POST until the parent resolves, never omit `parentId` and send the child as a root); after the full hierarchy exists, apply `PUT /spaces/{spaceId}/dimension-values/{valueId}/archive` (and `PUT /spaces/{spaceId}/dimensions/{definitionId}/archive` for definitions) to every source-archived item. Before archiving each value, read it with `GET /spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}` and compare its `parentId` with the destination parent ID mapped through the identity map (null for source roots) and its `status` with the plan (active); archive it only when both match, sending the `revision` from that same read as `expectedRevision` so a later edit fails with `dimension_stale_revision`; otherwise report a conflict and do not archive it (never archive a value an editor reparented after import). Archive all source-archived values first, because archiving a definition first makes every later value archive in it fail with `dimension_definition_archived` (HTTP 409), and each value archive also bumps the definition `revision`. Only then archive each source-archived definition with a bracketed check: read the definition `revision` R1; read every value of the definition (including archived ones) and compare each status with the plan (source-archived values archived, all others active) and each value's `parentId` with the destination parent ID mapped through the identity map (null for source roots), so a child moved after import is detected even though its status still matches; re-read the `revision` R2; archive the definition with `expectedRevision` R2 only when R1 equals R2 and every status and parent link matches the plan, otherwise report a conflict and do not archive, auto-retry or re-archive a child (a restore also bumps the revision, so a single re-read cannot detect it; a revision read before the value archives fails with `dimension_stale_revision`). Creation always yields an active item, and `createValue` rejects a child under an archived parent with `dimension_parent_archived`; that is why archives run only after the full hierarchy exists; validate every migrated reference with `GET /spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}` (no `forNewFact`, so archived historical values resolve; the lookup always reads from the primary database, so a value created moments earlier is found even with a lagging read replica). Posting allocations are written with the posting itself and are never inferred from a dimension mapping alone. Ordering: every journal whose allocations reference a source-archived value, ancestor or definition must be created after the full hierarchy exists and before any of the archive steps above (see "Posting dimension allocation mapping", ordering rule) |
| funding_sources | Source identity, original currency and restricted/own/external classification | #48; versioned source metadata, not a bank account |
| budget_lines, budget_revisions | Original approved amount, effective dates, version, increase/decrease and reason | #48; `funding_source`, `project`, `revises`; distinguish approved budget from actual cash |
| commitments | Original reserved amount and status; release/consumption history | #48; `obligation`, budget line and settlement links; preserve history, not reserve again |
| funding_allocations | Original signed allocated amount and currency/scale per allocation record | #48; `settlement` or commitment, `budget_line`, `reverses`; never infer a split from a label |
| custom_fields | Definition/version, original value and subject | #45/#67; scoped subject identity and approved definition; no guessed schema |
| employees, departments | Authorized historical workforce metadata without credentials or privilege grants | #64; preserve-only until the personnel domain validates mappings |
| reports, dashboard_settings | Original report/filter configuration and source presentation | #48/#67; preserve semantics without pretending historical calculations are qualified |
| attachments, fiscal_authorizations, fiscal_artifacts | Exact bytes, hash, original authority metadata and artifact type | #49/#61; explicit owning workspace and scoped historical record; never issue, cancel, transmit or activate signing keys |
| extension.restricted_funding | Versioned agreement, eligibility, review/appeal and report context | #74/#76; optional preserve-only records and links to core-owned budget, commitment and evidence; no mandatory extension |
| other extensions | Source-only records including archived/deleted state | #49/#66; unknown versions/relationships remain explicit, no inferred write |

Akaunting 3.3.2 observed REST profile (see
[SOURCE-DISCOVERY](SOURCE-DISCOVERY.md)): identity is namespaced by source
instance and company (`<instance>:<company>:<resource>:<id>`) because native IDs
overlap. Observed `contacts`, `items`, `categories`, `accounts`, `transactions`,
`bills`/`bill_lines` and bill payments (expense transactions linked by
`document_id`) use the rows above with status `unresolved` until a destination
planner verifies them; `currencies`/`companies` are preserve-only. `invoices`,
`taxes`, `transfers` and `reconciliations` were observed empty (no layout
claim); `reports`, attachments, fiscal artifacts and extensions are unverified
(not `supported`). Amounts stay exact decimal strings, never floats. The
per-resource classification of this profile (using the vocabulary above, with
no new mapping authority) is recorded in
[SOURCE-DISCOVERY](SOURCE-DISCOVERY.md#classification-of-the-observed-332-profile).

For mixed-source allocations use one identity per allocation, one exact
signed amount and currency/scale, and explicit relation roles. A change in
content, relation or attachment hash is a conflict even if the source
version did not change. A reversal must link the original payment/allocation.
No currency conversion or accounting validation follows merely from a
complete transport. A later planner must reconcile original, functional
and outstanding amounts, including sign and rounding policy, against
authoritative source and destination controls.

## Destination mapping plan (catalog subset)

The native migration screen (`ImportView`) is the operator workflow for this
plan: validate, plan with the selected destination company and cutoff, review
mapping state, preserve-only fields and unsupported resources, confirm, apply
in resumable batches bound to `planHash`, then inspect per-record results and
the coverage report. Changing the file, destination, cutoff or workspace, or a
409 response, invalidates the confirmation and clears earlier results.

`POST /spaces/{spaceId}/mapping-plan` is the first non-mutating destination
planner. It covers only the kinds `ImportService` already supports (company,
contact, category, liquid account) for an explicitly selected, capability
checked workspace and optional destination company. Identity is the durable
(system, source company, kind, source id) mapping, never a label, code or
coincident numeric ID. Each record reports `mapped`, `create_candidate`,
`conflict`, `missing_relation` or `unavailable` with reasons; source balances
are `preserveOnly` snapshots; unsupported resources (journals, documents,
settlements, workforce, fiscal artifacts) are listed as `unavailable`, never
omitted. The plan is bound to the immutable source content hash, a destination
mapping revision (scoped to the workspace and the selected destination
company) and an optional cutoff; changed source, stale mapping,
duplicate identities and foreign destination references are rejected.

### Historical purchase bills (`bills`, record kind `bill`)

The neutral `commercial_document` resources `bills` and `bill_lines` map to the
optional `bills` list of `librefinance.normalized.v1` (one entry per bill, its
lines nested). Applied only in a confirmed, bounded, plan-bound batch (never as
an unbound whole batch), after the supplier (`contact`) and every referenced
tax rule (`taxRule`) are already mapped; a missing relation is
`missing_relation` (`bill_supplier_not_imported`, `bill_tax_rule_not_imported`).

| Source (neutral) | Destination |
| --- | --- |
| `bills.id` (+ source company, system) | durable `lfm_records` mapping and the verified origin identity (`OriginIdentityService`, resource `bill`) |
| number, issue/due dates, `reference` | `lfi_invoices` (`kind=bill`) through `InvoiceService::create`; reference kept as status evidence |
| supplier | the mapped contact, only through the durable mapping |
| lines: description, integer quantity, unit price, `discountMinor`, tax rules | `lfi_invoice_lines` with the native tax snapshot |
| `totalMinor` / `subtotalMinor` / `taxMinor` | must EQUAL the native calculation, otherwise `bill_total_mismatch`; nothing is rounded |
| `status` + `paidMinor` | `lfi_bill_origins` (original status and exact amounts, evidence only) |

Status rules (never inferred): `open` with `paidMinor = 0` becomes an issued
(commercial, never fiscal) bill with an open payable for the full total;
`partial` with `0 < paidMinor < total` becomes an issued bill whose payable
keeps the document total as `amount_minor` and records `paid_minor = paidMinor`
as historical evidence with no settlement row (status `partial`, remaining
payable `total - paidMinor`); payable ageing therefore reports it as
 `evidence_unavailable` instead of a verified historical balance. A `paid` bill with
explicit `paidMinor = total > 0` becomes a paid document and a settled payable
by evidence only, with no outstanding balance and no settlement row. A `draft`
with explicit `paidMinor = 0` stays a native draft with no payable; a `cancelled`
document with explicit `paidMinor = 0` is issued and then cancelled through the
native cancellation (payable `cancelled`, audit reason "Cancelled in the source
system before import"). Both keep the origin identity and `lfi_bill_origins`
evidence (`outstanding_minor = 0`; no obligation for a draft). Unknown
status, missing `paidMinor` and contradictory evidence are `unavailable` with
`bill_status_unknown`,
`bill_payment_evidence_missing` or `bill_payment_inconsistent` and block the
plan until the operator corrects the export. No payment, allocation,
settlement, journal entry or fiscal document is ever created. A non-integer
quantity is `bill_quantity_unsupported`. The neutral bridge withholds, with its
own per-bill diagnostic, a bill whose `due_on` is before `issue_on`
(`unqualified_field` `due_on`, `due_before_issue`) and a bill whose exact line
sum (`quantity * unit_price - discount`, no rounding) differs from `total`, from an
explicit `subtotal`, or from an explicit non-zero `tax`
(`incompatible_bill_layout` `total`, `total_mismatch_lines`), so valid peer
bills stay ready. Further per-record withholding mirrors native planner rules so
one record never blocks its batch: a line discount above `quantity * unit_price`
(`discount_exceeds_line_gross`), a quantity above 100000, an item or bill amount
whose scale differs from the currency's registered precision
(`currency_scale_mismatch`), a category whose bundled parent has a different kind
(`incompatible_parent_kind`) and a category chain beyond 47 ancestors (48 with an
account code, `category_depth_exceeded`); descendants are withheld too. A bill
or invoice may carry one optional `category` reference (role `category`, resource
`categories`). It is carried as `categorySourceId` only when the bundle maps that
category and its kind matches the document (expense for bills, income for
invoices). A historical document keeps the category the source gave it, a parent
category included; only native classification is restricted to leaves. Otherwise
the document is still mapped without a category and the reason stays visible per
record (`unresolved_reference` `category` with `target_unavailable_or_withheld` or
`category_kind_mismatch`); a classification never withholds financial evidence. The
canonical `accounts` and `items` layouts require an explicit boolean `enabled`
(`true` or `false`); it is never derived from `state`. The review counts every hash-verified record delivered for a
supported resource as `verified`, including those of an unavailable collection
(mapped 0, withheld equal to verified). Fields the exporter could not map are
listed per bill in `unmappedFields` and shown in the plan; the unsupported
source fields (`attachments`, `customFields`, `recurrence`,
`history`, `paymentTransactions`, `fiscalDocument`) are reported by `coverage`.

Later payment: a partial bill is settled only through the native invoice
allocation, which caps the payable amount at the evidenced outstanding amount
(`total - paidMinor`); the historical paid evidence is never paid twice
(`invoice_overpayment`), and the invoice and its payable end `paid`/`settled`
together.

Replay: an identical bill is `replayed` (no duplicate, no write); a changed
source row, a number or origin identity already owned by another document is a
conflict (409). Bill, lines, payable, origin identity, status evidence and the
`lfm_records` mapping commit in one transaction or not at all.

Original document evidence (#435, bills and sales invoices): optional neutral
fields `source_number`, `notes`, `order_reference` and `order_reference_verified`
(normalized: `sourceNumber`, `notes`, `orderReference`) are kept as exact
canonical text (no trimming or case-folding; `source_number` and `order_reference`
up to 80 and `notes` up to 1000 characters; control characters rejected) in
`lfi_bill_origins.source_number`, `source_notes` and `source_order_reference`. The
order reference is stored only when the source marks it verified
(`order_reference_verified = true`); otherwise it is dropped, never guessed. The
native `number` is never rewritten from `source_number`. Legacy payloads without
these fields keep their exact row shape and payload hash, so existing mappings
replay unchanged; a replay with different evidence is a changed source row
(`source_record_changed`, conflict 409) and writes nothing. Totals, dates,
outstanding balances, statuses and journals are unchanged and no posting is
created. The evidence is shown read-only in the authorized invoice detail
(`sourceEvidence`) as escaped text.

Rounding residue (bills and sales invoices): when the source recorded a total
that differs from its line subtotal (minus recorded withholdings) by exactly one
minor unit, the optional neutral fields `rounding_adjustment_minor` (`-1` or `1`)
and `rounding_adjustment_description` (required with it, up to 255 characters,
no control characters) add one explicit sourceless line of that amount (a negative
one is a historical adjustment: no tax, no discount). The neutral `subtotal`
includes that line and every total check still applies exactly. A value outside
`-1..1` or an empty or invalid description fails layout validation first
(`layout_unqualified`, `field_invalid:rounding_adjustment_*`); `0`, a value without
its description (or the reverse), or a document that already has 20 lines withholds
the document (`invalid_rounding_adjustment`). The generated line is not a source
record, so it is not counted in `bill_lines`/`invoice_lines` totals. Nothing is
rounded silently.

Archived history (bills and sales invoices): a document deleted in the source
system is not live data, but its history is kept. It arrives with `state`
`archived` (its lines too: a line whose state differs from its document's
withholds the document, `line_state_mismatch`) and the exact UTC instant of the
deletion in `source_deleted_at` (`YYYY-MM-DDTHH:MM:SSZ`; required for an archived
document, refused on a live one). Lines, totals, tax and withholding evidence and
the source status/paid matrix are validated exactly as for a live document. It is
written as a native document with `status` `archived`: never issued, cancelled or
settled here, so it has no obligation, allocation, journal, bank or report effect,
it is listed only on request (`status=archived`) and it is read-only. A settlement
naming it stays unresolved (`document_archived`). Live rows keep their exact
previous shape and payload hash.

### Custom-field definitions and values (`customFieldDefinitions`, `customFieldValues`)

Two OPTIONAL neutral layouts (`custom_field_definitions`, `custom_field_values`,
layouts `librefinance.neutral.custom_field_definition.v1` and
`...custom_field_value.v1`) travel through the same confirmed review, plan and
apply batches. A bundle without them keeps its mapping hash, coverage and
batches unchanged. They are mapped after every entity they reference, in two
batches of their own: definitions first, then values (a value resolves its
entity and its definition only through already applied durable mappings).

| Source (neutral) | Normalized row / destination |
| --- | --- |
| definition `key`, `label`, `field_type`, `entity_kind`, `required`, `options` | `customFieldDefinitions[]` (`sourceId` = record id) -> `lf_custom_fields` through `CustomFieldService::create` (native key, type, options and the 30-per-entity limit) |
| value `entity_kind`, `entity_id`, `definition_key`, `value` | `customFieldValues[]` (`entitySourceId`, `definitionSourceId`, `type`, `value`) -> `lf_custom_values` |
| source identity | `lfm_records` kinds `customField` / `customValue` (the existing table and unique key; no new table and no new column; the additive migration `Version005100Date20261214025251` only widens an existing `record_kind` shorter than 16 characters, never narrows it and does no backfill, rewrite or delete) |

Exactness: a value is an exact string (a `number`/`integer` keeps its decimal
text, e.g. `10.50`; a `boolean` is exactly `true` or `false` and becomes a
boolean). It is never trimmed, rounded, coerced or defaulted; a value the native
validator would change is withheld (`unqualified_field`). The definition
fingerprint is the `lfm_records.payload_hash` of the normalized row.

Supported entity kinds are the ones with a durable source mapping: `contact`,
`item`, `bill` and `invoice`. Distinct review diagnostics (each withholds only
its record): `custom_field_type_unsupported`, `custom_field_entity_unsupported`
(`company`, `journal`), `custom_field_entity_unmapped`,
`custom_field_definition_unmapped`, `custom_field_required_interaction` (a
required definition while entities of that kind are imported without a value),
`custom_field_limit` (more than 30 definitions of one entity kind),
`duplicate_destination_key` and `layout_unqualified` (`layout_missing`).

Plan reasons: `custom_field_definition_conflict` (same entity kind and key with a
different type, options or required flag, or an inactive definition),
`custom_field_value_conflict` (the entity already holds a different value),
`custom_field_limit`, `required_custom_field_existing_entities`,
`custom_field_entity_not_imported` and `custom_field_definition_not_imported`
(`missing_relation`), `custom_field_value_type_mismatch`,
`invalid_custom_field_value`. Conflicts are reported and NEVER overwritten: an
identical existing definition or value is adopted (mapped, not changed), a
different one blocks the plan (`import_conflict`, 409). An already mapped definition or
value that no longer matches its live target is also a conflict (`custom_field_definition_drifted`,
`custom_field_value_drifted`); only exact unchanged replays are no-ops. Replay is idempotent and
an interrupted run resumes at `nextOffset`. Permissions: preview needs
`imports.read` plus `custom_fields.manage`, apply needs `imports.apply` plus `imports.read` (the apply
re-runs the read-side plan) plus `custom_fields.manage`. No new native field type and no financial posting.

### Historical sales invoices (`salesInvoices`, record kind `salesInvoice`)

The optional `salesInvoices` list of `librefinance.normalized.v1` reuses the
purchase-bill contract above with the customer in place of the supplier
(`customerSourceId`, an already mapped `contact`; a purchase-shaped row with
`supplierSourceId` is rejected as `invalid_import_sales_invoice`). It counts
toward the same `MAX_RECORDS` and bounded `limit` of the batch and is applied
only in a confirmed, plan-bound batch.

| Source (neutral) | Destination |
| --- | --- |
| `invoices.id` (+ source company, system) | durable `lfm_records` mapping (`salesInvoice`) and the verified origin identity (`OriginIdentityService`, resource `invoice`) |
| number, issue/due dates, `reference` | `lfi_invoices` (`kind=invoice`) through `InvoiceService::create`; the number is unique per kind |
| customer, lines, discounts, taxes | the mapped contact and tax rules through the durable mapping; native tax snapshot |
| `totalMinor` / `subtotalMinor` / `taxMinor` | must EQUAL the native calculation, otherwise `invoice_total_mismatch` |
| `status` + `paidMinor` | `lfi_bill_origins` (same additive evidence table; original status and exact amounts, evidence only) and a receivable carrying only `total - paidMinor` |

Reasons use the `invoice_` prefix: `invoice_customer_not_imported`,
`invoice_tax_rule_not_imported`, `invoice_number_in_use`,
`invoice_status_unknown`,
`invoice_payment_evidence_missing`, `invoice_payment_inconsistent` (also for
`paidMinor` above the total or a `paid` status whose evidence is not the full
total), `invoice_quantity_unsupported`, plus the shared `currency_mismatch`,
`currency_scale_mismatch` and `required_custom_field` (invoice custom fields).
No payment, allocation, settlement, journal entry, fiscal re-issuance or outbound
collection is created; the native detail shows the evidence as imported history
and the outstanding balance from `remaining_minor`. A later collection goes only
through the native allocation, capped at the evidenced outstanding amount.

Paid evidence: a sales invoice with `status=paid` and `paidMinor = total` is
recorded by evidence only: invoice status `paid` with `paid_minor = 0`, a
receivable `settled` with `paid_minor = total` and no settlement row (ageing
reports `evidence_unavailable`), `remaining_minor = 0`, no allocation, payment
or journal; it cannot be allocated again. `paid` with any other `paidMinor` is
`invoice_payment_inconsistent`. Purchase bills use the same paid-evidence rule.

Unresolved evidence: fractional quantities, attachments, custom
fields, recurrence, history, payment transactions, fiscal documents and
collection actions are not carried (`coverage` reports them). The Akaunting REST
bundle converter and source adapter still declare `invoices` as empty-only; a
sales export reaches this importer through the neutral `salesInvoices` list,
not through the Akaunting REST bundle. The control-total comparator accepts
separate `receivable_outstanding` and `payable_outstanding` controls.

Handoff: review the plan, then run the confirmed
`POST /spaces/{spaceId}/import` with the same `previewHash`, the exact
`planHash`, `destinationCompanyId` and `cutoff`, and a bounded `limit`/`offset`.
The plan is recomputed inside every batch transaction; a mismatched plan,
source hash or mapping revision (409 `import_preview_changed` /
`import_mapping_stale`) or any `conflict`, `missing_relation` or `unavailable`
record (409 `import_conflict`) writes nothing.

Apply semantics: only company, liquid account, contact and category are
written, through the existing `FinanceApi` import operations, in a
deterministic order (parents before children). The durable source mapping
(`lfm_records`), the original `enabled` state and the category parent relation
are kept; source balances remain `lfm_liquid_origins` snapshots; no implicit
account, journal entry or posting is created. Each batch is one transaction
and reports `created`, `replayed` or `skipped` per item with `nextOffset` and
`complete`. Replays use the unique source mapping; unique-constraint races are
409 `import_conflict`; nothing is deleted. Replay evidence is one `lfm_audit`
row per batch keyed to the plan, source hash and destination options (no new
column or migration). `GET /spaces/{spaceId}/import-report` verifies the
mapped identities and category parent/ledger-account relations against live
destination rows and lists the unsupported resources as `unresolved`.
`POST /spaces/{spaceId}/historical-relationships` is the read-only preview of
historical payment, allocation, cash movement, transfer and reconciliation
relationships of a neutral bundle. Source company identity is the bundle
workspace id; destinations are resolved only through the existing
`lfm_records` kinds `account`, `transaction`, `transfer` and `document` and the
`lfm:`/`lfmt:` staging external identities of `MovementImportService` and
`TransferImportService`; `lfm_records` itself gains no column. A settlement with
an explicit parent bill or invoice is a `document_settlement`; paired
`*-transfer` legs (explicit `from_transaction`/`to_transaction` references of a
`transfers` record, or exactly two active opposite legs, equal in amount,
currency and scale, that share a pairing key) are one economic event. The
pairing key is `split_id` when present, otherwise `reference`; a shared
reference with differing `split_id` values is evidence only and leaves the legs
unpaired (`transfer_leg_unpaired`). Deleted legs never pair and keep
`source_deleted`. When two active transfer records claim one leg, the first in
key order owns it and the others are uncounted with `transfer_leg_multiple_owners`.
Reconciliations and bank statement lines are relationships and never events. An
identical origin (same reference, type, account, date, amount and parent
documents) repeated under one reference is counted once (`duplicate_origin`); a
shared reference is evidence only. `lfm_records` stores no source instance, so
a mapping is `mapped_instance_unverified` (`destination_instance_unverified`,
no target exposed) unless its (workspace, source system, source company)
namespace has a verified source-instance binding (see below) naming exactly the
bundle's `source.instanceId`; bills are looked up under the persisted kind
`bill`. A `settlements` and a `payments` record with the same id share the
legacy `transaction` mapping; their destination is `ambiguous`
(`destination_ambiguous`) where the mapping is bound to the bundle's instance. An
undeclared `payments` collection is `unknown`, never empty, whatever
`source.system` claims; a producer must declare it (`empty` or `complete`). A settlement with several parent
documents has an `ambiguous_allocation` and is not split. A linked settlement
with a missing or negative amount is a `conflicting_allocation`. Partial
payments, over-allocation, currency or direction mismatches, unresolved targets
and inaccessible collections (`unknown`) are per-record evidence. Totals are
exact minor-unit strings by account, currency and scale, compared exactly even
beyond the 38-digit comparator range. Apply, posting, payment, reconciliation
and source activation stay separate.
Source-instance binding (issue #368). The separate table `lfm_source_bindings`
(migration `Version003700Date20261210132823`) holds at most one row per
(destination workspace, source system, source company) with the verified
instance id, the evidence digest (SHA-256 of the inspected manifest text), a
revision, the confirming actor and timestamps. `lfm_records`, its keys and its
identifiers are untouched. `POST /spaces/{spaceId}/source-bindings` (capability
`imports.apply`, manager or owner) confirms a binding from the inspected
bundle (`bundleJson`, validated like the preview), the selected
`sourceCompanyId` (which the manifest must declare), the `evidenceDigest` shown
by the inspection and `expectedRevision` (0 for an unbound namespace). The
instance is always taken from the validated manifest, never from a free label.
A matching repeat is idempotent (200, `created: false`); another instance on a
bound namespace is 409 `source_binding_conflict`; a stale expected revision or
a lost concurrent confirmation is 409 `source_binding_stale` or the conflict,
decided atomically by the unique key. A digest or company that does not match
the evidence is 422. Bindings are never rewritten, so other workspaces and
namespaces are unaffected. The digest proves only which manifest was
inspected, not where existing mappings came from, and the confirmation does not
check provenance: because `lfm_records` stores no instance, confirming
attributes every existing mapping in the (workspace, system, company) namespace
to that instance. The operator must verify that all of them came from the
bundle's instance before confirming; a confirmation cannot be rewritten.
Operator obligation after binding: the normalized v1 batch carries no instance
and the batch writer does not compare it with the binding, so every later
import into a bound (workspace, system, company) namespace must come from the
bound instance; a batch from another instance would be attributed to the bound
instance by the preview. Use a distinct source company id or workspace for a
different instance. The operation writes no journal, payment,
reconciliation, settlement, mapping or production record and activates no
source. Legacy compatibility: existing rows and namespaces without a
confirmed binding stay unknown and `mapped_instance_unverified`; nothing is
auto-bound from a matching id or an instance label. The historical preview
(`imports.read`) reads the bindings and resolves a destination only on an
exact verified instance; its `historicalMappings` response and the strict
normalized v1 bundle format are unchanged. Backup and restore carry the table
like every other app table.
Readiness also reflects native create rules before the first write: an active
required contact custom field (not suppliable by the export) marks every new
contact `required_contact_custom_field`, and a proposed company create (no
mapping, no selected destination) is `company_workspace_occupied` in a SaaS
workspace that already has a company or `required_company_custom_field` under
an active required company field; an empty SaaS workspace or an explicit
destination company stays eligible. A category chain deeper than 48
levels (category plus ancestors, matching the native category list) is a
`category_depth_exceeded` conflict. A source company with no mapping and a
selected destination company shows `disposition:
skip_destination_company_selected` with that destination; apply skips it.
Records before the resume offset are re-verified against the confirmed plan.

Concurrency guarantee: each batch is validated against the confirmed plan at
its start, every record it writes is re-checked against that plan, and the
unique source identity prevents duplicates. A mapping committed by another
import outside the batch's write set after validation is not isolated through
commit; it is detected as `import_mapping_stale` on the next request and is
never rolled back or deleted. Stronger serialization would need a schema change
that is not part of this stage.
Importing financial history and full migration parity remain out of scope.

### Operator workflow, batches and resume

The native migration screen is a labelled step navigation (`aria-current="step"`
marks the active workflow). For the catalog step it shows the source profile,
the selected authorized destination company, the cutoff and the plan counts,
then lets the operator confirm the exact plan. Applying sends bounded batches
of 25 records bound to `planHash`, destination and cutoff. If a batch fails
(for example a transient 500), earlier batches stay committed, the per-record
results already received remain visible, and the action becomes **Resume
import** from the last offset. Resuming or replaying the same bundle never
duplicates a record: replayed records are reported as existing (`New: 0`).
Any change to the file, cutoff, destination or workspace, and any server `409`
stale response, clears the plan, the confirmation and all earlier results.

Count vocabulary: **Observed: N** is a count the server returned; **Verified
empty** is shown only for an explicit `0`; **Unknown** is shown when the field
is absent or the resource is unavailable. A missing count is never rendered as
zero. Resources listed in `unavailableResources` and preserve-only fields
(retained as evidence, not applied) are explained in the plan and are not
imported. A successful catalog migration does not prove financial-history
equivalence: balances, postings and reconciliations are not verified by it.

## Catalog items and tax rules in the normalized import

The normalized import accepts optional `items` and `taxRules` arrays (still
bounded by the 100-record batch limit). Unknown keys are rejected. Identity is
the durable origin mapping `(system, source company, kind, sourceId)` stored in
`lfm_records` (`record_kind` `item` / `taxRule`); a SKU or tax code alone never
matches. The destination write and its mapping commit in one transaction through
`CatalogService::createItem/updateItem` and `TaxService::create`, so a replay
reports `mapped` and never duplicates, and an interrupted batch resumes at its
offset. The plan states `create_candidate`, `mapped` (replay), `conflict` or
`unavailable` per record.

| Item field | Rule |
| --- | --- |
| `sourceId`, `sku`, `name`, `kind` (`product`/`service`) | SKU is normalized like the catalog; a SKU already used without a mapping is `conflict` (`item_sku_in_use`); a new item while an active required item custom field exists is `conflict` (`required_item_custom_field`), mapped items still replay |
| `unitCode`, `unitLabel`, `enabled` | Preserved; a disabled source item is created disabled |
| `unitPriceMinor`, `salePriceMinor`, `purchasePriceMinor` | Exact integer minor units; `null` sale/purchase stays missing, never inferred |
| `currency`, `currencyScale` | Must equal the workspace currency and its registered scale, else `unavailable` (`currency_mismatch`, `currency_scale_mismatch`); amounts are never rescaled |

| Tax rule field | Rule |
| --- | --- |
| `sourceId`, `code`, `label`, `country`, `region` | Identity and jurisdiction as stated by the source |
| `kind` (`vat`/`sales`/`withholding`/`other`), `inclusive` | `null` means unknown: `unavailable` (`tax_classification_unknown`); inclusive withholding is a `conflict` |
| `rateBps`, `sourceRatePercent` | Basis points; a decimal text finer than one basis point is unknown precision (`tax_precision_unknown`), never rounded |
| `validFrom`, `validThrough`, `sourceRef` | Evidenced effective period; missing start or evidence is `unavailable` (`tax_validity_unknown`); `validThrough: null` means the source states no end |

An operator resolves an `unavailable` record by completing the value in the
export from the source evidence and re-planning; the importer never invents a
fiscal regime. Overlapping periods of the same code conflict
(`tax_period_overlap`). Imports create new dated revisions only: existing rules
and the tax snapshots of issued documents are never changed. Unsupported source
fields (`item`: inventory quantity, default tax rules, category links, custom
fields, attachments; `taxRule`: compound order, fiscal regime, account mappings,
statutory-calculation certification) are listed in the coverage report's
`unsupportedSourceFields`. Historical document issuance and settlement remain out
of scope.

## Operational bulk entry is different from migration

Both workflows need stable identity, bounded non-mutating preview,
row-level diagnostics, resumable processing and audit. A historical import
must retain original evidence, status and linkage and compare source/destination
balances at a consistent cutoff. Operational bulk entry proposes **new**
authorized domain operations. It must validate current accounts, roles,
currency, period, approval, allocation and budget controls atomically before
posting. An expense row is not proof of payment or reconciliation. Use
existing domain services and their idempotency keys, not direct table writes.

The existing normalized import endpoint remains compatible and has its own
preview/confirm boundary. Neutral snapshots are not accepted by that endpoint
as operational batches. A complete snapshot, repack or diagnostic is never
cut-over readiness.

Source balance snapshots (`GET .../source-accounts`) and reports interpret
minor units with the authoritative scale of the stored currency (BRL 2, JPY
0, KWD 3), never a fixed cent assumption. A currency absent from the registry
reports `currencyPrecision: null` (unknown, distinct from zero) and
`currencyScaleVerified: false`; missing target or snapshot evidence is
reported as `missing_target_or_snapshot` with null amounts, not zero.
Amounts of unlike currencies are never summed and no conversion is inferred.
The ledger balance is posted in the space functional currency, so
`unreconciledDifferenceMinor` (source current minus ledger) is computed only
when `currencyScaleVerified` is true and the account currency equals the space
currency, at any registered scale (0, 2 or 3). It is `null` for unlike,
mismatched or unregistered currency and for missing evidence; a zero ledger
balance yields a real difference (possibly `0`), never `null`.
Historical financial bundle application, mixed-currency consolidation and
non-BRL workspace activation remain unqualified and withheld.

Still-unqualified operations: mixed-currency consolidation, currency
conversion, non-BRL workspace activation, historical bundle application and
formal new statements. Activation is withheld for unsupported
currency/domain combinations, and an unknown scale is `null`, not zero.

## Lossless transport proof

`BundleRepacker::repack()` revalidates a complete bundle, changes chunk
boundaries/IDs, preserves the ordered source record content and exact
attachment bytes, and compares the resulting identity/content index with
the original. Missing or excluded bytes, invalid or duplicate identities,
unverified references and unsupported formats prevent repacking. It does
not resolve prior-source conflicts, authenticate provenance or install any
destination records.

The independent synthetic fixture in
[interchange-roundtrip.php](../tests/import/interchange-roundtrip.php) proves:

- BRL 1,000.00 obligation, 600.00 settlement, 100.00 reversal: net settlement
  500.00, original obligation unchanged. Grant allocation 420.00 minus 70.00
  = 350.00; own allocation 180.00 minus 30.00 = 150.00.
- Separate KWD 1.000 full settlement (three decimal places), never added to
  BRL. Budget source/revision, dimension, employee, custom field, fiscal
  reference, archived/deleted extension and binary evidence survive
  repartition and revalidation.
- Missing file/record, excluded/inaccessible collection, changed allocation
  with valid transport hashes, duplicate identity and unresolved budget line
  remain distinct. No implicit account, project or budget creation.

These are transport fixtures, not claims that the destination already
implements these economic functions.

## Financial summaries versus the Akaunting reference (#402)

The native `financial-summary` reports (income, expense, income/expense,
profit-and-loss, tax) are a comparison aid after migration, not a claim of
equivalence. Differences: the reference merges documents and unlinked
transactions into one basis and reflects recurring templates; the native report
keeps the posted ledger and the issued documents as two sources that are never
added. No category is invented for documents, withholding and tax are read from
the stored line snapshot, cancelled documents are excluded, and no currency is
converted. Historical evidence that is incomplete (undated settlements of
imported bills, unreconciled lines, reversed settlements) is omitted with an
explicit limitation, so a mismatch against the reference must be explained by
those limits and never by a silent zero.

## Scoped control-total comparison

The offline ControlTotalComparator compares independently computed, already
authorized control-total sets against a separately supplied plan. The plan
declares source/destination workspace pairs, currency, precision, required
control names and a common UTC cutoff. Values are canonical signed minor-unit
strings: missing evidence is not an explicit zero. The result is matched
only for the exact declared controls, different for unequal complete
evidence, or unverified for missing, duplicate, unexpected, unsupported or
cutoff-mismatched evidence. No amount is summed across books or currencies.

Cutover reconciliation procedure: (1) compute the four source totals
(`receivable_outstanding`, `payable_outstanding`, `ledger_debit_total`,
`ledger_credit_total`) independently from the source system at one UTC-midnight
cutoff day (inclusive), in the destination functional currency and its
registered precision, as canonical non-negative minor-unit strings. (2) `POST
/spaces/{spaceId}/cutover-reconciliation` with `sourceWorkspaceId`, `currency`,
`scale`, `cutoff` and `sourceControls`. (3) Read each control: `matched`,
`different` (investigate that control only) or `unverified` (evidence is
missing, ambiguous or unavailable on either side; it is never zero, so supply
the evidence or resolve the destination diagnostic and rerun). Matching proves
only these four declared controls: not source coverage, source attestation or
accounting equivalence. The endpoint writes nothing.

The destination side of `receivable_outstanding` and `payable_outstanding` is
produced by `GET /spaces/{spaceId}/migration-control-totals?cutoff=YYYY-MM-DDT00:00:00Z`
(MigrationControlTotalsService; only UTC midnight is accepted because the
evidence is day-granular, the comparator cutoff is echoed unchanged). Cutoff
semantics: obligations issued on or
before the cutoff, original amount minus only settlements with `paid_on` on or
before it (the Ageing classification), each obligation once. Sign convention:
both controls are non-negative minor-unit strings; directions are never netted.
Evidence limitations: imported balances without dated settlements, incomplete
or contradictory settlement history and cancellations without verified native
evidence leave the affected control omitted with a bounded `unverified_control` diagnostic, so the comparison is
unverified, never a silent zero. Cancellation semantics: there are two
evidence paths. (1) The native `obligation.cancelled` audit row written with the
cancellation; with exactly one such row and no payment history, its UTC day on or
before the cutoff makes the obligation a verified zero (not an open balance), and
a later day means it was still open at the cutoff. (2) Commercial cancellation: a
cancelled, unpaid, unsettled obligation whose linked invoice is cancelled with an
`invoice.cancelled` audit row (with `obligation.invoice_cancelled`) is excluded
when that audit date is on or before the cutoff, is open before it, and is never
unverified; if the invoice has duplicate `invoice.cancelled` rows, the earliest
audit row dates the cancellation. Imported or occurrence cancellations (no audit
row), duplicate native `obligation.cancelled` rows, or cancellations with payment
history stay unverified (the duplicate-unverified rule applies only to native
`obligation.cancelled` rows); no date is inferred. A currency without a known scale is likewise
unverified. The endpoint requires `reports.read` and `obligations.read`, is
read-only and subject to the report budget and scan limit.

Member capital and reserve (#403): the Akaunting reports `CapitalSocial` and
`FrraAnnual` (LibreCodeCoop/akaunting-reports, AGPL-3.0-or-later) classify by
description patterns, category and item-name prefixes. LibreFinance does not
migrate those heuristics: historical equity postings arrive **unattributed** and
the member equity report lists them as unresolved. Only explicit attribution
evidence (member contact, competence year/month, capital or reserve, production or
annual origin and a source evidence reference) is counted; the upgrade never
infers it. Equivalence with the references is limited to signs (integralization
and retention positive, refund negative), explicit competence and the priority of
a production source over an annual supplement without double counting.

The destination side can be produced read-only by
`GET /spaces/{spaceId}/ledger-controls?effectiveOn=YYYY-MM-DD` (see API.md):
`ledger_debit_total` is the sum of positive posted amounts and
`ledger_credit_total` the absolute sum of negative posted amounts, in the
registered functional currency and scale. The cutoff is the UTC end-of-day
label of the inclusive `effectiveOn` date (no timestamp conversion); an
incompatible cutoff is rejected, not adjusted. Unavailable totals, unknown
precision or incompatible currencies omit the control, so the comparison is
unverified, never zero. Matching destination totals alone do not prove source
coverage or accounting equivalence. Verified outcomes: 403 (reports module
disabled for a member), 404 (non-member), 409 (stale continuation), 422
(invalid date, incompatible cutoff, malformed continuation), 429 (budget).

This helper does not compute the source or destination totals, authenticate
provenance, map accounts, import records or establish migration readiness.
The owning domain contracts must still define independently reproducible
control totals and their sign conventions.

## Akaunting REST export conversion

This conversion is implemented and tested by the optional `librefinance_akaunting`
app, not by core; the rules below are retained as the neutral-format contract.
`AkauntingRestBundleConverter` turns the verified `akaunting-3.3.2-public-rest-json`
export into this neutral format, offline and in memory. It reuses
`AkauntingRestExportSource` for the structural checks of the decoded bundle (the
raw JSON shape check of `convertJson()` is the converter's own `scanJson()`,
which also bounds the export-wide row and bill-line total before decoding),
`BundleValidator` on its
own output (status `complete`, `applyAuthorized` false, otherwise it fails
closed) and `BundleRepacker` for repartitioning. `BundleRepacker` splits each
existing chunk separately and keeps the original chunk boundaries; it never
re-partitions all records afresh, so the 256-chunk limit applies to the chunks
that result from splitting each existing chunk. For example, 766 small contacts
in chunks of 250, 250, 250 and 16 with at most three records per chunk need 258
chunks, so `BundleRepacker::repack` throws `interchange_bundle_limit` although a
fresh partition would fit. `repartition()` returns only `manifest`, `chunks` and
`artifacts`: callers must keep the original `unavailable` coverage map beside
them, because the repacked manifest cannot restore entries that were never part
of the wire bundle. The encoded manifest, chunk bytes and artifact
bytes together must also stay within the validator's 16 MiB aggregate limit:
repacked IDs are longer, so a
bundle exactly at the limit can overflow after repartitioning even below 256
chunks. An empty `deleted_at` marker is rejected rather than read as deleted. An
empty PHP array in a preserved field passed to `convert()` (JSON `{}` versus `[]` is
unrecoverable once decoded; a genuine empty `stdClass` is kept as `{}`) is rejected;
`convertJson()` keeps the original shape and accepts either where the field permits
both, so callers with valid empty lists should pass the raw JSON. A list-only field
still rejects `{}`: `transactions.data: {}` fails with
`akaunting_payment_amount_conflict`, so switching entry points does not make an
invalid list shape valid. The embedded `transactions` envelope must be an object (or absent/null): a scalar or
a list, including `[]`, is rejected with `akaunting_payment_amount_conflict`. A non-object entry in an embedded payment list is rejected
the same way, and a preserved list wider than 64 entries is rejected from the text
before the document is decoded. A declared unavailable name equal to an emitted
resource are rejected. It is not a mapping. The caller supplies a
stable source `instanceId` as evidence; it is never derived from the workspace
roster. A snapshot ID outside the interchange ID format is rejected, not rewritten.

| Source resource | Neutral resource | Kind |
| --- | --- | --- |
| accounts, categories, items, contacts | same name | `master_data` |
| bills, bill_lines | same name | `commercial_document` |
| transactions (a bill payment carries a `parent` reference to its bill) | `settlements`, always, so replay identity survives a link change | `settlement` |
| invoices, taxes, transfers, reconciliations | declared `empty` only when verified empty; any row rejected | none |

- Workspace is the `<instance>:<company>` label; record ID is the native ID.
  Same IDs in two companies never collide and totals are never combined.
- Money is `{role, minor, currency, scale}` with exact decimal-string
  arithmetic and caller-verified currency and scale. Absent, `null` or
  unsupported amounts produce no money row (recorded in `fields.absent`), never
  `0`; excess precision, non-numeric text, floats and currency mismatch are
  rejected. The currency check applies only to rows that produce a money row;
  when the amount is absent, `null` or unsupported the check is skipped and any
  retained `currency_code` stays unverified. Amounts must be exact decimal
  strings or integers. Bill line money
  must agree with the parent bill's currency.
- References carry a `type` and a `role`. `type: parent` with `role: bill` links a
  payment or line to its bill (the validator uses `type` for parent ordering);
  `type: reference` with `role` account, category, contact, item or
  parent_category covers the other links. Missing targets are rejected.
- A bill's embedded `transactions.data` stays verbatim in `fields.unmapped` and is
  never emitted as a second settlement. An embedded amount that differs from the
  standalone transaction with the same ID in the same workspace (minor units at the
  declared scale) is rejected as `akaunting_payment_amount_conflict`, as is an
  explicit embedded `currency_code` that differs from the standalone transaction's.
  The `transactions` envelope is a JSON object (for `convert()`, a PHP associative
  array or `stdClass`; a PHP list, including `[]`, is not an envelope) and only its
  `data` member is a list of payment rows. A supplied embedded
  `document_id` must equal the enclosing bill (also for an unknown transaction ID),
  and, for decoded input passed to `convert()`, a supplied `data` value that is not a
  list is rejected with the same code (an absent embed is valid). A decoded empty
  `data` array cannot be told from `{}`, so `convert()` rejects preserving it as
  `akaunting_field_shape_ambiguous`: callers must use `convertJson()` to preserve a
  raw empty payment list. `convertJson()` rejects a list-like `data` object as
  `akaunting_field_shape_ambiguous`. An omitted
  amount skips only the amount comparison: a known transaction naming another bill
  is still rejected. If the standalone amount is null or unsupported, the
  amount comparison is also skipped even when the embedded amount is present;
  the embedded amount remains unverified source evidence. An unknown ID with a consistent or absent `document_id`, or no
  embed, is not compared.
  A supplied embedded `account_id`, `contact_id`, `category_id` or `type` that
  differs from the standalone transaction is rejected with
  `akaunting_payment_amount_conflict` (integer and string forms of one ID are equal;
  omitted fields are not compared).
- `convertJson()` runs its own raw JSON shape check (`scanJson()` in the
  converter, not the adapter's `fromJson()`) before decoding and before the
  adapter is constructed, so an object-valued list in a structural position
  (for example an invoice page `data` given as `{"0":{"id":1}}`) is rejected
  as `akaunting_export_rejected`. Pages, page rows and bill lines are bounded
  by the same scan (`akaunting_collection_invalid_response`). A preserved list
  or object with more than 64 entries or members is rejected by the scan as
  `akaunting_field_not_representable`. An object with list-like numeric keys inside a
  preserved unknown field is rejected as `akaunting_field_shape_ambiguous`. An explicit `enabled: null` is rejected; the active
  default applies only when `enabled` is absent.
- Lifecycle values (for example `status: partial`) and unknown source fields
  are preserved verbatim under `fields.observed` and `fields.unmapped`: known
  descriptive and lifecycle values go to `fields.observed`, projected fields
  (amounts, references, identities) are represented only by their projections, and
  only unmapped source keys stay verbatim in `fields.unmapped`. Exceptions:
  `created_at` and `updated_at` stay verbatim in `fields.observed` even when the
  projected `createdAt`/`updatedAt` is `null`, and an unsupported money value stays
  in `fields.unmapped.fields` and is recorded as `unsupported` in `fields.absent`; limit
  violations and secret-like keys are rejected explicitly.
- A missing required data collection (accounts, categories, items, contacts,
  transactions, bills) stops conversion with a `akaunting_collection_*` code.
  Only never-supplied empty-only collections (invoices, taxes, transfers,
  reconciliations) and resources the profile cannot supply (reports,
  attachments, fiscal artifacts, companies, currencies) are returned as
  `unavailable`/`missing_capability`, never `empty`. Accepted declared-unavailable
  names (for example `extension.example`) are also returned as
  `missing_capability` in the `unavailable` result, outside the manifest;
  consumers must inspect that result for extension coverage. Artifact bytes exist only
  when the caller supplies authorized bytes
  for an explicit reference; no attachment profile was observed.

The synthetic two-company fixture is recomputed independently (alpha income
123.45, expense 28.45, net 95.00; beta income 87.65, expense 15.34, net 72.31,
USD). The unit test asserts the income, expense and bill figures against the
neutral money rows directly; those assertions are separate from the comparator.
`ControlTotalComparator` is then given only `settlement_net` and
`obligation_outstanding` per company and currency in the unit test, and only
`settlement_net` in the round-trip test. A `matched` result covers exactly the
controls passed to the comparator, not the separate income and expense
assertions. This is neither ledger mutation,
source authorization, destination mapping nor a claim of full financial
equivalence. Every resource classification remains non-`supported` until a
destination planner promotes it. Blockers: nonempty invoice/tax/transfer/
reconciliation layouts, manual CSV/XLSX export, attachment and fiscal artifact
profiles, and exact REST amount and date field names beyond the observed rows.

## Neutral record layouts (`librefinance.neutral.layouts.v1`)

A valid envelope proves transport, never a destination layout. The core-owned,
source-independent `NeutralRecordLayout` defines what a neutral record must state
before the later bridge may hand it to the existing normalized importer
(`librefinance.normalized.v1`, `ImportService`). `NeutralRecordLayoutValidator`
qualifies records against it. A record opts in with `fields.layout` equal to the
layout ID; a record without it (every legacy bundle, including the current
converter output) stays valid transport evidence and is reported
`layout_missing`. Nothing is converted, trimmed, case-folded or inferred: codes are
required in canonical form (upper-case; the bill `status` lower-case).

| Neutral resource | Layout ID | Destination row | Required facts |
| --- | --- | --- | --- |
| accounts | `librefinance.neutral.account.v1` | `accounts[]` | `code`, `name`, `account_kind` bank/cash, `enabled` (required boolean), `balance_as_of` date; money `opening_balance`, `current_balance` (signed); optional `bank_name`, `number` |
| contacts | `librefinance.neutral.contact.v1` | `contacts[]` | `name`, `contact_kind` customer/vendor/both; optional `email`, `tax_id`, `contact_person`, `phone`, `website`, `billing_*`, `shipping_*` (line1, line2, city, region, postal_code, country) |
| categories | `librefinance.neutral.category.v1` | `categories[]` | `code`, `name`, `category_kind` income/expense; optional `account_code`, optional `color` (`#RRGGBB`, default `#64748B`), one `parent_category` reference |
| items | `librefinance.neutral.item.v1` | `items[]` | `sku`, `name`, `item_kind` product/service, `enabled` (required boolean); money `unit_price`; optional `sale_price`, `purchase_price`, `description`, `unit_code`, `unit_label` |
| tax_rules | `librefinance.neutral.tax_rule.v1` | `taxRules[]` | `code`, `label`, `country`, `tax_kind`, `rate_bps` 0-100000, `inclusive`, `valid_from`, `source_ref`; optional `region`, `valid_through` |
| bills | `librefinance.neutral.bill.v1` | `bills[]` | `number`, `issue_on`, `due_on` (calendar dates), `status`, `country`; money `total`, `subtotal`, `tax`, `paid`; exactly one `supplier` reference to contacts; at least one and at most 20 lines |
| bill_lines | `librefinance.neutral.bill_line.v1` | `bills[].lines[]` | `description`, `quantity` (positive decimal text, never rounded), `tax_evidence` none/rules; money `unit_price`, `discount`; one parent `bill` reference; `tax_rule` references (0-10) that must be present exactly when `tax_evidence` is `rules` |
| invoices | `librefinance.neutral.invoice.v1` | `salesInvoices[]` | Same fields and money roles as `bills`; exactly one `customer` reference to a contact of kind `customer` or `both` (a vendor-only contact is reported `contact_not_customer`, never guessed); `status` `open` (paid 0), `partial` (0 < paid < total) or `paid` (paid = total, evidence only); outstanding = total - paid; at least one and at most 20 lines |
| invoice_lines | `librefinance.neutral.invoice_line.v1` | `salesInvoices[].lines[]` | Same as `bill_lines`; one parent `invoice` reference; `tax_rule` references use the tax-rule import contract |

Invoices and invoice_lines are optional collections: a bundle without them keeps
its previous coverage, records, controls and mapping hash. They are applied
through the existing confirmed `salesInvoices` section (own batch after contacts
and tax rules, idempotent replay by source identity). Inconsistent records are
reported as `incompatible_invoice_layout`, `bill_payment_review_required` or
`unresolved_reference`; no payment, settlement, journal or fiscal document is
created and no amount or status is inferred. Review controls added:
`invoices_total` and `invoices_outstanding` (exact minor units per currency
and scale), comparable with the `receivable_outstanding` control.

| Neutral resource | Layout ID | Destination row | Required facts |
| --- | --- | --- | --- |
| movements | `librefinance.neutral.movement.v1` | `librefinance.transactions.v1` via `MovementImportService` | `origin_id` (must equal the record ID), `date`, `direction` in/out, `description`; money `amount` (positive); one `account` reference |
| transfer_legs | `librefinance.neutral.transfer_leg.v1` | `librefinance.transfers.v1` via `TransferImportService` | `origin_id`, `date`, `direction`, `description`; money `amount` (positive); one `account` and one reciprocal `counterpart` reference; applied only as a fully paired out/in couple with equal date, amount and currency and different accounts |
| payments | `librefinance.neutral.payment.v1` | posted-journal reference (no write) | `origin_id`, `date`, explicit `counteraccount` and explicit `posted_journal_id`; money `amount`; one `account` reference. Never inferred. `counteraccount` is unverified source evidence: apply does not check it against the posted journal (only the bank leg and sign are checked by the native allocation). Apply also compares each settlement's currency and scale with the native bill, bank account and workspace; a mismatch is reported unresolved as `currency_mismatch` and `allocate` is not called |
| settlements | `librefinance.neutral.settlement.v1` | `InvoiceService::allocate` | `origin_id`, `date`; money `amount`; one `document` (bill) and one `payment` reference. The amount equals the payment, one settlement per payment (one claim per journal) and the sum per document never exceeds `total - paid` |
| reconciliations | `librefinance.neutral.reconciliation.v1` | `BankingService::match` | `origin_id`, `date`, `posted_journal_id`, `evidence`; money `amount`; one `movement` reference and an optional `payment` reference that must carry the same journal and account; one reconciliation per movement and per journal |

`posted_journal_id` is optional (the explicit destination-journal path is unchanged). A source-only
payment omits it: after the authorized, hash-bound confirmation the destination journal is posted
through `LedgerService::postJournal` (`FinanceApi::postImportedPaymentJournal`) from the verified
bank-account mapping and the explicit, existing and active `counteraccount` code, under a key bound
to the source payment identity, so a replay returns the same journal. A key that starts with a
prefix reserved for core journals (`opening:`, `hcop:`, `hctr:`, `hctx:`, any case) is refused with
`reserved_journal_key`. A missing or unusable
counteraccount (unknown, inactive or non-postable group account) leaves the settlement unresolved
(`counteraccount_unresolved`). The payment's own `date` must equal its settlement date; otherwise the
settlement stays unresolved (`settlement_date_mismatch`) and no journal is posted. A source-only
reconciliation uses only the journal of its referenced, applied payment; otherwise it stays
unresolved (`journal_unresolved`). Settlements target bills (payables) only: receivable
(sales-invoice) settlement is not applied: sales invoices are imported as evidence only and a settlement
cannot reference an `invoices` record, so receivable settlements stay unresolved.

Financial effects are planned with `NeutralBundleImportService::effectsPlan` (read-only; returns
the effects hash bound to manifest, workspace, mapping hash and space) and applied with
`effectsApply` (explicit confirmation, same hash). Order: movements, paired transfers,
settlements, reconciliations. Each settlement uses an operation key derived from its source
identity, so a replay or a rerun after an interruption returns the existing allocation or
match (`replayed`) and never repeats the effect; a missing destination (account, bill or
bank entry) leaves the record unresolved. Qualified settlements are also reported as the
independent `settlement_net` control. Records that are unqualified, unpaired, over-bound or
unreferenced are returned as `layout_unqualified` diagnostics and `effects.unresolved`.

Native routes: `POST /spaces/{spaceId}/neutral-import/effects-plan` (`imports.read`, read-only,
returns `effectsHash`) and `POST /spaces/{spaceId}/neutral-import/effects-apply`
(`imports.apply`, requires `confirmed: true`, the reviewed `mappingHash` and the plan's
`effectsHash`; a changed bundle, mapping, workspace or destination answers 409
`import_mapping_stale`, a bundle without effects answers 422 `no_financial_effects`). The
Import view offers the plan and a separately confirmed apply. The whole apply runs in one outer
database transaction, so any failure rolls back every effect and an interrupted run leaves
nothing half applied. Inside it each effect keeps an idempotent claim (movements and transfers
through their staging services, settlements through `InvoiceService::allocate` keyed by the
source identity, reconciliations through `BankingService::match` with the idempotent replay
path), so an exact replay or a rerun after an interruption never duplicates an effect.

Currency inventory (#436): `POST /spaces/{spaceId}/neutral-import/currency-inventory`
(`imports.read`, read-only, `writes=false`) reports, from the verified bundle records and the
staged batches built by the same mapping, the counts by resource, currency and declared scale
and one evidence row per record, classified against `CurrencyMetadata`: `supported_creatable`,
`supported_rate_only`, `unsupported_currency`, `scale_mismatch` (e.g. JPY at 2, KWD at 2),
`inconsistent` (several currencies or scales in one record, or one currency with different
scales in one resource) and `unresolved` (missing or malformed currency or scale). Rows are
sorted and paged by `offset` (at most 500 per page) with `total`, `returned`, `nextOffset` and
`truncated`; `inventoryHash` is stable across repeated reviews. The neutral endpoint does not read staged captures directly; use the separate read-only
staged-capture currency inventory described in API.md, aggregating its bounded pages and
reconciling their returned counts with the verified resource count. No conversion, revaluation or foreign-currency posting occurs.

### Attachment relationships (`attachments`, #443)

Layout `librefinance.neutral.attachment.v1` (kind `source_only`, state `active`) is a neutral
relationship, never a file: `origin_id` (the record ID, up to 80 characters, is the durable source
identity), `subject_type` (`bill` or `invoice`, which must name the resource of the single
`subject` reference to `bills` or `invoices`), `role` (`original` or `derivative`), `size` (integer
from 0 to 16777216, `EvidenceService::MAX_BYTES`) and `sha256` (64 lowercase hexadecimal
characters). The validator rejects unsupported, malformed and duplicate relationships (the same
subject, role and hash repeated is `duplicate_attachment`); `documents` stays unsupported.

`attachments-plan` (read-only) takes explicit `mappings` (`recordId`, `fileId`, `subjectId`) and
reports each record as `verified` (size and SHA-256 equal the live `EvidenceService` observation),
`missing` (no mapping, or the Files node is absent or unreadable by the acting user),
`mismatch` (size or SHA-256 differ) or `unsupported` (unqualified record, `derivative` role or a file
beyond the limit). `attachments-link` requires `confirmed`, the plan `digest` and the
`workspaceRevision`, recomputes the plan, and links only `verified` entries through
`EvidenceService::confirm` (expected revision, approved workspace, idempotent duplicates). A stale
digest, workspace revision or file version answers 409 and writes nothing. Preflight staleness
(the whole batch is revalidated before the first write: workspace revision, native access, expected
version and hash) refuses the entire batch with nothing written. After the first item commits, each
remaining item commits on its own: a later failure is reported per item as `refused` with its error
code, earlier links stay and nothing is compensated, so the HTTP status is 200 with a mixed result. Inspect every result before retrying.
The confirmed source origin is bound atomically to the reference. A durable origin conflict
(`evidence_origin_conflict`) arises when the origin is already held in this workspace by a different
pair, including a revoked binding (the unique origin key spans revoked rows), or when the pair already
carries a different origin; the origin is never reassigned. It is 409 for the whole batch when nothing
was written yet and a per-item `refused` after the first commit; refreshing the preview does not
resolve this durable conflict. An active exact replay (same pair,
version, hash and origin) reports `linked` without a second `lf_evidence` row. No byte is extracted, no
file is uploaded and no financial effect is created.

Expected bank closing balance: `FinanceApi::bankClosingBalance` sums the posted postings of
bank-flagged accounts up to the inclusive cutoff day, in the functional currency only (mixed
currencies or unknown scale make it unavailable, never zero). The
`report-migration-control-totals` endpoint keeps its legacy receivable/payable-only response by
default, even when bank postings exist, so a plan that requires only those two controls stays
verified. The optional boolean query parameter `includeBankClosing=true` (default `false`) passes
`includeBankClosing` to `MigrationControlTotalsService::controls` and adds the independent
`bank_closing_balance` control (or an `unverified_control` diagnostic when it cannot be verified);
a space without posted bank postings up to the cutoff returns the receivable/payable controls
unchanged. The strict `ControlTotalComparator` is not relaxed: a plan must require
`bank_closing_balance` to receive it, otherwise it is reported as an unexpected control. The
comparator accepts the control, signed.

Money roles are `{role, minor, currency, scale}` with exact decimal-string minor
units, non-negative and at most 9,000,000,000,000 (signed only for account
balances). All money rows of one record share one currency and scale; the scale
must equal the registered `CurrencyMetadata` precision (an unregistered currency is
`currency_scale_unverified`, a different scale `currency_scale_mismatch`, and a
line whose currency or scale differs from its bill `currency_mismatch_parent`).
Record state: `active` (and `archived` for catalog kinds); bills and lines accept
only `active`; `deleted` is never qualified. Dates are `YYYY-MM-DD`.

Unsupported layouts (explicit, never silently dropped): invoices and invoice lines
(sales have no neutral layout yet), taxes, transfers, reconciliations, settlements
and payments, journal entries and lines, bank statements, obligations, fiscal
authorizations, documents, workforce and companies, plus any resource without a
layout. A bill's payment is only the stated `paid` amount: no settlement is created
or inferred.

`BundleValidator::inspect(..., $previous, ['limit' => 1..100, 'offset' => 0..])`
adds an opt-in `records` page after the unchanged hash, count and checkpoint
checks. Without the option the response is identical. Corrupt bytes keep failing
with the existing `interchange_content_integrity` family; an invalid option is
`invalid_interchange_records_option`. The page carries, per record in
workspace/resource/id order (independent of chunk repartition): `key`, identity,
`version`, `sha256`, `layout` (the layout expected for the resource, null when none), `qualified`, sorted `reasons` and, only when
qualified, the layout-defined `values` (no unlisted field, no artifact bytes,
no source attestation: `sourceAttested` and `applyAuthorized` stay false).
`diagnostics` lists `unavailableCollections` (declared status or `chunks_missing`),
`unresolvedRelations` (`target_unavailable` or `target_absent`) and
`unsupportedLayouts`. Reason codes: `layout_missing`, `layout_version_unsupported`,
`kind_mismatch` (the envelope `kind` differs from the layout's `kind`; the
envelope stays valid transport evidence but no values are exposed),
`layout_unsupported_resource`, `state_unsupported`, `field_missing:<f>`,
`field_invalid:<f>`, `money_missing:<r>`, `money_invalid:<r>`,
`money_role_unsupported`, `currency_inconsistent`, `currency_scale_unverified`,
`currency_scale_mismatch`, `currency_mismatch_parent`, `reference_missing:<r>`,
`reference_excess:<r>`, `reference_invalid:<r>`, `reference_unresolved:<r>`,
`relation_unavailable:<r>`, `reference_role_unsupported`, `tax_evidence_conflict`,
`lines_unavailable`, `lines_missing`, `lines_exceed_limit`, `line_unqualified`.
`ImportService::inspectInterchangeRecords` (capability `imports.read`) wires it
read-only; no REST route exposes it yet.

**Handoff.** The later bridge must consume only `qualified` records of this
contract and map `values` to the normalized rows; it must not add another mapper,
and apply still requires its own authorization, destination mapping and the
existing preview/apply checks.

**Evidence gaps of the current REST profile.** The integrated optional converter is
outside core and was not edited. Its documented output carries master data and
bills with bill lines, but states no `fields.layout`, and the documented evidence
lacks: tax rules (`taxes` is declared empty only), line quantity and discount as
layout roles, explicit tax evidence per line, the `subtotal`, `tax` and `paid`
roles, and a verified `status`/payment vocabulary (the status is preserved verbatim
under `fields.observed`, with no accounting meaning). Such bundles stay valid
transport evidence and are unqualified; the bridge or a converter update must
supply those facts from the source, never derive them. Sales invoices have no
layout.

## Neutral bundle to normalized batches (#369)

A bill whose total is not positive (for example a full-gross discount, net zero) is
withheld individually with `bill_payment_review_required` (detail
`total_not_positive`), because the native historical bill import rejects
`paid >= total` at apply time and would block the other bills in the batch. A
positive-total open bill with explicit paid 0 still maps.

`NeutralBundleImportService` maps only the layouts below from `fields.observed`
(plus money rows and references) of verified, `active` records of the selected
source workspace. Nothing else is inferred: a missing required field, absent money
row, unknown status, unresolved reference or incompatible layout withholds that
record and is returned as its own diagnostic. Absent money is never zero.

| Resource | Required `fields.observed` | Money roles | References |
| --- | --- | --- | --- |
| contacts | `name`, `kind` (customer, vendor, both); optional `email`, `tax_id`, `contact_person`, `phone`, `website`, `billing_*`, `shipping_*` | none | none |
| categories | `code`, `name`, `kind` (income, expense); optional `account_code`, `color` (`#RRGGBB`) | none | optional `reference` role `parent_category` (resource categories) |
| accounts (layout records carry `enabled` as a required explicit boolean `fields.enabled`; an explicit `false` is valid and preserved, and an absent value is withheld as `layout_unqualified` with `field_missing:enabled`, never derived from `state`) | `code`, `name`, `kind` (bank, cash), `enabled` (bool), `balance_as_of` (YYYY-MM-DD); optional `bank_name`, `number` | `opening_balance`, `current_balance` (signed), scale must equal the currency scale | none |
| items (layout records carry `enabled` the same way: required explicit boolean `fields.enabled`, `false` valid and preserved, absence withheld as `layout_unqualified` with `field_missing:enabled`, never derived from `state`) | `sku`, `name`, `kind` (product, service), `enabled` (bool); optional `description`, `unit_code`, `unit_label` | `unit_price`; optional `sale_price`, `purchase_price` | none |
| bills | `number`, `issue_on`, `due_on` (YYYY-MM-DD), `status`, `country`; optional `region`, `reference` | `total`; optional `subtotal`, `tax`, `paid` | `reference` role `contact` (resource contacts) = supplier |
| tax_rules (optional collection; an untaxed bundle never declares it and keeps its coverage, diagnostics and mapping hash unchanged) | `code`, `label`, `country`, `kind` (vat, sales, withholding, other), `rate_bps` 0-100000, `inclusive` (explicit bool), `valid_from`, `source_ref`; optional `region`, `valid_through` | none | none |
| bill_lines | `description`, `quantity`, `tax_evidence` explicitly `none` or `rules`; at most 20 per bill | `unit_price`, `discount` (an explicit zero is valid, an absent discount withholds the line; same currency and scale as the bill) | exactly one `parent` role `bill` (resource bills); with `tax_evidence` `rules`, 1-10 `tax_rule` references (role `tax_rule`, resource tax_rules, same source workspace) to mapped rules; `tax_evidence` `none` with a `tax_rule` reference, an unresolved, cross-workspace, duplicated or withheld rule, or `rules` without any rule withholds the line and its bill (tax is never inferred as zero); an absent or unrecognized `tax_evidence` withholds it too |

Taxed bills are checked against `TaxCalculator::calculateComponents` (the same authority
as `TaxService`): each rule must match the bill country and region and be effective on
`issue_on` (`tax_jurisdiction_mismatch`, `tax_rule_not_effective`), and the expected
total, and any explicit `subtotal` or `tax`, must equal the calculated amounts exactly
(`total_mismatch_tax_rules`). A source value is only compared, never corrected or
completed. Revisions of one rule `code` with overlapping validity are withheld
(`duplicate_destination_key`, `tax_period_overlap`). The review adds the explicit
`bills_tax_total` control only for taxed bundles whose bills all carry `tax`. Rule
source identity (`sourceId`, `sourceRef`) is preserved and replay stays idempotent
through the existing binding, plan hash and `import_mapping_stale` check.

A record of kind `source_only` is preserved in the bundle but never mapped: it is reported as `record_kind_unsupported` and absent from every batch.

Records that declare `fields.layout` are consumed only through the qualified output of
`NeutralRecordLayoutValidator` (an unqualified record is withheld with one
`layout_unqualified` diagnostic per reason; `contact_kind`, `account_kind`,
`category_kind` and `item_kind` map to `kind`; the layout `supplier` reference maps to
`contact`). Records without `fields.layout` use the `fields.observed` compatibility path
above, validated by the field rules of this table. The verified record index is returned
only by `BundleValidator::inspectVerified()`; `inspect()` (default and paged) never
carries full record content. A bill with several supplier references, a category with
several `parent_category` references and a line with several bill parents are withheld
as `ambiguous_reference`. Bill statuses other than `open`, `partial` and `paid` are
withheld. Money scales above 8 are withheld (`currency_scale_unsupported`). Review
controls carry the scale and are never added across scales. The neutral import has no
destination company: the destination is the workspace.

Unmapped observed or `unmapped` fields, unmapped money roles and references the
destination cannot carry are returned as `unmapped_field`, `unmapped_money` and
`reference_not_carried`. `settlements`, `invoices`, `payments` and every other
resource are `unsupported`; declared-unavailable or not-declared collections are
`unavailable_collection`; both are never counted as zero. Bills need a verified
`bill_lines` collection (`incompatible_bill_layout` otherwise) and their supplier
must be mapped by an earlier batch, so bills always start a new batch. Records are
ordered by dependency (accounts, contacts, categories with parents first, items,
tax rules, bills) and origin ID, so batches (at most 100 records and 128 KiB) and the
`mappingHash` do not depend on the chunk partition. Each confirmation is bound to
the manifest hash, the explicit source workspace (the source company ID), the
mapping hash, the destination space and the batch, through the plan hash. Replay
is idempotent through the existing `lfm_records` source identities. No migration,
no new apply service and no journal, payment, settlement or fiscal action.

## The Akaunting adapter lives outside core

The core has no vendor provider, discovery source or converter. The Akaunting
adapter is the optional `librefinance_akaunting` app, which implements the public
import source contract (`ImportSourceInterface`, see `docs/SOURCE-DISCOVERY.md`).
The conversion rules of this document do not change:

- the source ID stays `akaunting` and the format `akaunting-3.3.2-public-rest-json`,
  so historical `source_system` values, source IDs, mappings and audit remain valid;
  there is no data migration, re-keying or production activation;
- the app declares contract version 1 and the module `librefinance_import`;
  newer versions are listed as incompatible and never selected;
- core keeps all destination permissions, previews and writes (`imports.read`,
  `imports.apply`); the app only supplies a `DiscoverySource` for an exported bundle;
- to keep using it after upgrading core, install and enable the app; manual and
  neutral imports keep working with no optional app installed.

## Handoff to historical migration (#66)

Review the actual authorized source inventory against this vocabulary and
the destination coverage matrix at an agreed cutoff. The supported existing
normalized import covers only its documented resource families. Currency,
period/approval, settlement history, dimensions, budget, evidence,
optional-domain and other missing destination contracts are independent
implementation prerequisites only for source scopes that need them. Do not
add a blanket dependency or claim universal product parity from a source
that has no records in those domains. A later source-specific mapping must
document unsupported fields, verified-empty vs unknown, original-to-target
identity graph, preview, replay/rollback, counts/hashes and independent
financial reconciliation before any cutover. No credentials or live data
are required for this handoff.

### Contact profile mapping (v1)

Map from an authorized source only after resolving its stable contact identity
to the destination workspace/contact ID. Preserve the source contact name,
kind, email and tax identifier using the existing catalog contract. Optional
profile fields are contactPerson, phone, website, billingAddress and
shippingAddress; address objects carry line1, line2, city, region, postalCode
and explicit ISO alpha-2 country. Preserve Unicode, punctuation and leading
zeros (postal code is text). A missing country stays missing; a source
single-address field may only map to a documented address role, not both.
Do not infer legal residence, tax jurisdiction or source identity from text.
An absent optional field on update is not permission to clear it. Explicit
null clears the named field/address. Archive through active=false, without
removing the contact ID or rewriting commercial evidence. The synthetic
ContactProfileTest and contact-profile integration fixture exercise a distinct
billing/shipping pair, missing values, similar names, partial changes,
archive and preserved issued evidence. A source-specific adapter remains
out of scope.

Import of the profile (normalized and staged): a normalized `contacts[]` row
accepts the optional keys contactPerson, phone, website, billingAddress and
shippingAddress, validated only by `ContactProfile::patch`. A neutral
`librefinance.neutral.contact.v1` record carries them as optional flat text
fields `contact_person`, `phone`, `website`, `billing_line1`, `billing_line2`,
`billing_city`, `billing_region`, `billing_postal_code`, `billing_country`
and the same `shipping_*` fields (country is ISO alpha-2 upper case). Absent
fields stay absent; nothing is inferred and billing is never copied to
shipping. The profile is written only when the contact is created. Only the
normalized dry-run and preview show it, as `records[].profile`. The neutral
review and plan do not display the profile; they bind it through the content
hashes. The profile is part of the replay fingerprint: an identical replay is
idempotent (skipped) and a conflicting replay is rejected as
`source_record_changed` and never overwrites the existing contact. Batches
without profile fields keep their previous fingerprint. A neutral batch that
was already committed without a profile conflicts on replay with a source that
now carries one, and the existing contact is never overwritten. An invalid
profile field is `invalid_import_contact` (normalized) or an
`unqualified_field`/`layout_unqualified` diagnostic (neutral). In the neutral
flow an invalid optional profile field withholds that contact, and any
documents that depend on it, until the source bundle is corrected.

### Posting dimension allocation mapping and conformance fixtures (v1)

A source journal line that carries project, cost center or similar splits maps
to `allocations` on the destination journal, never to a separate balance. Map
the source dimension definition and value to the destination stable IDs through
the identity map first (see `dimensions` above); an unresolved ID defers the
journal and is reported as a diagnostic. `legIndex` selects the destination
posting (debit 0, credit 1 for the two-leg journal), and `amountMinor` is the
exact signed minor-unit share with the sign of that posting. For each posting
and dimension the shares must sum exactly to the posting amount: carry the
source remainder explicitly (for example 100.01 into three parts is
3334 + 3334 + 3333) and never round or normalize in the adapter. A source
reversal is migrated as the destination reversal of the mapped journal, which
creates the linked opposite allocations; never post a second set of negated
allocations. Replaying the same journal key with the same allocations returns
`replayed: true` and allocates nothing; reads use
`GET /spaces/{spaceId}/journals/{journalId}/allocations` (keyset `afterId`) and
`FinanceApi::journalAllocations` for reconciliation. Historical postings
without a source split stay unallocated and are never backfilled.

Ordering rule: allocations are validated as a new fact, so an archived value,
archived ancestor or archived definition rejects a new allocation with
`dimension_value_archived` or `dimension_definition_archived`, and a historical
posting date does not bypass that check. Create the full hierarchy first, then
create every journal that has allocations (including those that reference
source-archived values, ancestors or definitions), and only afterwards run the
archive steps of the `dimensions` row (values first, then definitions, each with
a fresh `revision` and the read, compare and `expectedRevision` procedure).
Never archive a value to defer a journal, and never treat a journal that failed
with `dimension_value_archived` as deferred: reorder so the journal is created
before the archive. The stored allocation snapshot is unchanged by a later
archive (conformance row "Relabel then archive a value").

Conformance fixtures (synthetic, run by the integration suite) that a migration,
report or budget consumer must reproduce:

| Fixture | Expected result |
| --- | --- |
| 10001 split 3334/3334/3333 on one dimension plus 6000/4001 on another | Accepted; per posting and dimension the sum equals the posting amount; credit shares negative |
| Shares 6668 of 10001 | `allocation_gap`, nothing stored |
| Shares 10001 + 1 | `allocation_over_allocated`, nothing stored |
| Same value twice, or a value with its own ancestor | `allocation_ambiguous` |
| Wrong sign or zero share | `allocation_sign_mismatch`, `allocation_zero_amount` |
| Definition or value of another workspace | 404 `dimension_definition_not_found` / `dimension_value_not_found` |
| Same key and allocations again | `replayed: true`, row count unchanged |
| Relabel then archive a value | Stored snapshot code, label and revision unchanged |
| Reverse the journal (even after archiving) | One negated allocation per original with `reversalOfId`; replay adds none |
| Posting date in a closed period | 409 `fiscal_period_closed`, nothing stored |
| Another workspace or non-member reads the IDs | Empty page or 404; no cross-workspace data |

### Direct staged application (internal service)

A sealed capture supplies the exact source instance evidence to the existing
binding service. Confirmation of its digest is scoped to the destination
workspace and source company; it does not attest source completeness. The
staged import service reads a bounded page from the sealed capture, uses the
same neutral layout validator and native normalized mapper, and delegates
review, plan and explicit confirmed application to the existing import service.
The plan binds the capture, page, mapping and destination. Replaying the plan
does not create another destination record. Discarding the source capture is
not a rollback of already applied native records.

Staged application supports the qualified layouts for accounts, contacts,
categories, items, tax rules, purchase bills and sales invoices with their
live child lines. Capture-wide key indexes reject ambiguous destination keys
and overlapping tax periods before application; indexed related reads keep
all active children visible, including unqualified ones. Categories include
their ordered ancestor chain; documents require already mapped contacts and
tax rules. Apply pages in dependency order (accounts, contacts, categories,
items, tax rules, bills, invoices). Each page is independently confirmed and
replayable. A page's primary coverage count is distinct from its native
batch count when a category ancestor must also be applied.

Captures made before the current native key index version must be captured
again for keyed resources. Earlier captures remain readable and retain their
original evidence; their older indexes cannot authorize keyed application.
The current index includes malformed active declarations of the same layout
and canonical key in collision detection, even when their kind is invalid. The current native document/group limits remain explicit review
blocks; no record is silently truncated. Source-only resources, deleted or
archived records, unsupported layouts and withheld relationships remain in
the capture, not financial postings. This internal service does not yet
provide an operator UI, complete historical settlement application or
cutover attestation.

Historical commercial document numbers retain internal ASCII spaces within the
native uppercase key grammar (2–80 characters). The normalized importer trims
outer ASCII spaces; sealed staged layouts require already trimmed numbers and
withhold records containing outer whitespace. Control characters and ambiguous
destination keys are rejected. The original
source identifier remains in the capture evidence.

A historical commercial line may have an exact negative whole quantity and
positive unit price only when its tax and discount evidence is explicitly zero.
The stored signed line retains a distinct historical adjustment snapshot;
ordinary new drafts do not accept this form. The document must still have a
positive, independently matched net total. Taxed or discounted negative lines
remain withheld until their source semantics are supported.

Recorded historical withholdings are a distinct immutable evidence contract, not
current tax rules. The recorded_withholding lines carry the source component ID,
source tax ID, label, rate in basis points and exact minor-unit amount. The
import requires independently stated subtotal, tax, withholding and net total;
checks component uniqueness and arithmetic; and stores the original components
in the line snapshot without creating tax rules or fiscal documents. Ordinary
invoice drafts cannot supply recorded historical tax evidence.

## Retained original migration history

Before staged native application, explicitly retain the fully verified capture
using its exact chain SHA-256. Retention changes its lifecycle state in place;
all captured records, including deleted, archived and unmapped rows, remain in
the same core-owned immutable evidence store with original identities, source
fields, monetary evidence, relationships, body hashes and timestamps.
Ordinary stage discard cannot remove retained evidence. Retention does not
reactivate a deleted record, settle or post anything, or attest that uncaptured
source resources were migrated. The migration owner alone can retain its own
verified run; workspace users with audit.read may discover and page through
retained data independently of the original actor and source connector.

The read-only native OCC command librefinance:migration:history accepts list
or read, an enabled Nextcloud actor ID, workspace ID and pagination parameters.
The stored source scope, counts, cut-off and unavailable collections remain
visible in the audit receipt. Backups, statutory retention and authorized
purging policies still need to be managed as part of the deployment. Raw
history is private, and this facility does not recover records physically
removed from the source before capture.

### Capture index and origin provenance

Native mapping requires the current capture index (version 3). Older captures
remain verifiable and readable as historical evidence, but must be recaptured
before mapping. Verification of a version 3 capture includes a resumable
bounded sweep of tax-rule periods before the run can be sealed.

Existing native origins with no recorded source instance are not automatically
associated with a newly verified capture. Staged application requires an exact
source-instance match before reusing a native origin. A missing or different
instance is an explicit conflict, not permission to recreate or relabel the
existing financial record. The existing data and historical evidence remain
intact; unresolved origins require reconciliation.
