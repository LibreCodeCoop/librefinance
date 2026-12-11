<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Read-only source discovery

The source inventory contract is independent of a destination accounting
schema and complements (does not replace) the core's destination import
comparison. It can establish a bounded inventory of an adapter's **accessible
snapshot**, not financial equivalence, inaccessible resources or attestation
that a remote provider actually returned all its data.

## Import source registration (public contract v1)

Separately installed apps register migration adapters against the same
source-neutral contracts (`DiscoverySource`, `SourceSystem`, the neutral bundle)
without a vendor-specific import becoming a core dependency. Registration is a
declaration; it grants nothing.

- **Event**: `OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent`, modeled on
  `RegisterModulesEvent`. A listener calls `register(ImportSourceInterface)`.
  At most 50 registrations are kept; the event never throws, so a duplicate or
  invalid claim is classified, not hidden.
- **Descriptor** `ImportSourceInterface` (contract version 1): `sourceId()`
  (validated with `SourceSystem::valid`, the same namespace as the historical
  `lfm_records.source_system`), `contractVersion()` (1..65535), `appId()` (the
  owning Nextcloud app), `formats()` (1..10 profile IDs, `[a-z][a-z0-9._-]{0,63}`),
  `capabilities()` (workspace module IDs, `librefinance_*`) and
  `createSource(format, bundleJson)`, the factory that returns the existing
  `DiscoverySource` for an **already exported** bundle. There is deliberately no
  write-grant field, URL, credential or transport.
- **Registry** `ImportSourceRegistry` collects registrations through
  `IEventDispatcher`, checks that the owning app is installed and enabled
  (`IAppManager::isEnabledForUser`) and checks the capabilities against the real
  workspace modules (`ModuleService::listForSpace`: visible for the caller's role
  and enabled in the workspace). Core always also requires `librefinance_import`.
- **Status** of each provider (first matching rule wins): `invalid` (malformed ID,
  app, version, formats or capabilities, or a throwing descriptor), `duplicate`
  (every claimant of an ID is refused; no registration order picks a winner),
  `incompatible` (version outside the supported range `[1]`), `disabled` (app not
  enabled, or a required module disabled in the workspace), `unauthorized` (a
  required module is not visible to the caller, or not installed) and
  `available`. Only `available` is selectable.
- **Authority**: destination permissions, the `imports.read` gate and every write
  stay in core. A provider can neither grant itself `imports.apply` nor write.
  This slice does no network extraction, credential handling or automatic posting.
- **Endpoints** (read-only, `imports.read`): `GET /spaces/{spaceId}/import-sources`
  lists providers and formats with `status`, `reason` and `selectable`;
  `POST /spaces/{spaceId}/import-sources/{sourceId}/preview` runs a bounded preview
  reusing `DiscoveryInventory`/`DiscoveryPage`: `pageSize` 1..100, `maxPages` 1..20
  (a TOTAL page budget for the whole preview: the workspace list plus every
  supported resource collection each consume pages; the UI requests 20),
  at most `pageSize*maxPages` records, a 10-second wall-clock limit (later pages
  report `timeout`) and an 8 MiB bundle. A provider that is not `available` is
  refused with 409 `import_source_unavailable` (404 `import_source_not_found`).
  The result is an inventory only; nothing is persisted and no destination row is
  written.

### Compatibility and migration handoff

Manual neutral import and the historical `source_system` identities (`generic`,
`akaunting`, ...) never depend on a registered provider: with no optional app
installed the manual flow is unchanged and the registry lists no vendor provider.
The core contains no vendor provider, discovery source or converter and has no
vendor fallback or hard dependency.

Upgrade and activation requirements:

1. To keep the Akaunting source, install and enable the optional
   `librefinance_akaunting` app. It registers the same source ID `akaunting`, the
   same format `akaunting-3.3.2-public-rest-json` through
   `RegisterImportSourcesEvent`, and declares contract version 1. Conversion
   is a separate operation implemented by the optional app's converter.
   With the app enabled, the import module enabled and access authorized,
   exactly one Akaunting provider is available; with the app disabled or
   absent, no Akaunting provider is available.
2. Never install a second provider claiming the same source ID: every claimant is
   refused as `duplicate`.
3. Existing `lfm_records` rows, mappings and audit keep `source_system =
   'akaunting'` and their source IDs. There is no data migration and no
   production activation; nothing is rewritten.
4. A new contract version is published only with a core release that supports it;
   an app declaring a newer version is listed as `incompatible`.

## From a verified bundle to the normalized import (#369)

A bundle that passes `BundleValidator` can be mapped, without vendor code in core, by
`NeutralBundleImportService` (`POST /spaces/{spaceId}/neutral-import/{review,plan,apply}`,
see `API.md`). `BundleValidator::inspectVerified` (never `inspect()`, which omits full record content) exposes `verifiedRecords`: the full fields,
money and references of records of hash-verified chunks only; records of missing
chunks are withheld, and a resource with any missing chunk is wholly `unavailable`.
The selected source workspace ID and the verified source-instance binding
(`lfm_source_bindings`) identify the source company; a display label is never parsed.
Discovery stays read-only; mapping and apply authority remain with `ImportService`.

## Adapter contract

An authorized integration supplies a `DiscoverySource` implementation to
`DiscoveryInventory::collect()`. There is no publicly callable endpoint,
credential store, provider activation or network transport in this component.
The adapter must have a separately verified read-only authorization scope and
finite transport timeout. Do not pass an administrator credential, source
URL or unfiltered source record body into the collector.

The adapter describes the source namespace and version, UTC cut-off
(`YYYY-MM-DDTHH:MM:SSZ`), opaque snapshot token, feature flags and resource
capabilities. It lists accessible workspaces and the records of each resource
through bounded cursor pages, always bound to that same snapshot. A successful
page has an explicit terminal null cursor or a continuation; it may supply a
source-reported total, which must remain consistent. No offset heuristic or
empty response can substitute for the explicit terminal marker.

Records contain opaque stable IDs, optional typed references to other resource
IDs within the same workspace, and optional lowercase SHA-256 artifact digest.
Do not transport personal names, descriptions, credentials, attachments or
financial values. Unknown named extension resources remain in the manifest with
`mappingRequired: true`. A capability absent from the standard resource
catalog is not interpreted as an empty collection.

## Manifest and completeness

The `librefinance.discovery.v1` manifest includes source version, cut-off,
feature and capability map, workspace-scoped totals, observed counts, optional
reported total, integrity digests, and reference statistics. A complete
collection's digest is independent of page boundaries and based on sorted
record IDs, references and optional artifact digests. It is not a digest of
financial values or source content.

| Collection status | Meaning |
| --- | --- |
| complete | Explicit terminal page with at least one unique observed record, no detected inconsistencies |
| empty | Explicit terminal page with zero observed records |
| missing_capability | Adapter did not expose the resource capability |
| unsupported | Adapter or source explicitly does not support the resource |
| excluded | Operator-approved adapter scope explicitly omits the collection; collector does not enumerate it, and cannot claim complete source coverage |
| access_denied | Current source authorization cannot enumerate the collection |
| timeout / unavailable | Transport did not complete; exceptions are sanitized |
| truncated | Nonterminating cursor, count mismatch, partial page or collection budget exhaustion |
| invalid_response / snapshot_changed | Invalid or inconsistent response; do not treat as complete |

Incomplete collections have `count: null`, `sha256: null` and an observed count
for diagnosis, not evidence of a successful empty export. A child reference is
unresolved only when the referenced collection is complete and the target is
absent; if the target collection is incomplete or unknown, it is unverified.
Either prevents a complete manifest. The manifest always declares
`sourceAttested: false` and `scope: accessible_workspaces_only`.

The collector accepts at most 100 source capability declarations plus standard
missing-resource entries, 100 feature flags, 100 workspaces, 250 records per
page, 5,000 total page requests, 20,000 total observed records (including
workspace IDs), 16 references per record and 40,000 total references. Exceeding
a traversal budget is explicitly incomplete rather than silently successful.
A larger source needs a reviewed resumable inventory procedure; do not raise
limits until memory, snapshot lifetime and authorization are validated.

## Operator verification

Run the synthetic fixture without network access:

```sh
php tests/import/discovery-inventory.php
```

For an approved future adapter, obtain the manifest from the authorized source
scope using its supported read-only snapshot mechanism. Keep real manifests
private (workspace identifiers and counts may be confidential). Check all
collection statuses, unresolved and unverified references, and unknown
extension mappings. Compare independently established source totals and
balances with the destination inventory at the same cut-off. An incomplete
manifest, even with zero observed rows, is not approval to proceed with a
financial cutover. No live connector or cutover is enabled here.

## Akaunting public export profile (partial, issue #193)

The Akaunting profile, its synthetic fixture, discovery adapter and converter are
no longer part of the core: they are maintained and tested in the optional
`librefinance_akaunting` app, and this section is kept as historical profile
documentation. The core ships no vendor provider. The synthetic
two-company example with a capability/verification matrix reuses the
neutral discovery vocabulary and the statuses of
[MIGRATION-MAPPING-V1](MIGRATION-MAPPING-V1.md); it adds no second schema. It
is not proof of import parity and contains no real records.

Public evidence used:

- [Exporting data](https://akaunting.com/hc/docs/import-export/exporting-data/)
  identifies transactions, inventory items/groups, invoices and contacts as
  manually exportable. It does not state column names, source version or IDs.
- [Importing items](https://akaunting.com/hc/docs/import-export/importing-items/)
  and [importing transactions](https://akaunting.com/hc/docs/import-export/importing-transactions/)
  document input business fields (items: Name, Type, Description, Sale Price,
  Purchase Price, Category name, Enabled, item tax name/rate; transactions:
  Type, Transaction number, Paid at, Currency code, Currency rate, Account name,
  Category name, Payment method). This shows supported business fields, **not**
  the export layout.

| Resource | Export named publicly | Layout verified | Mapping |
| --- | --- | --- | --- |
| transactions, items, invoices, contacts | yes | no | unresolved |
| reports (optional) | no (availability varies) | no | unresolved |
| optional modules / extensions | no | no | unresolved, preserve-only if observed |

**Unresolved:** source release and export format (the fixture uses the
placeholder `unresolved`), native stable IDs (fixture IDs are opaque and
generated), exact field names, money scale and date formats, lifecycle states,
relations, artifacts, and optional-resource availability per installation.
Fixture field names are neutral LibreFinance names, not observed native columns.

### Observed release 3.3.2 profile (public REST JSON)

The fixture's `observed` section adds a verified profile,
`akaunting-3.3.2-public-rest-json`, from the
[RESTful API](https://akaunting.com/hc/docs/developers/restful-api/) of two
independently installed disposable 3.3.2 instances with synthetic companies
(isolated network, no production data). Observation SHA-256:
`2ccaffd23430bc5cdc71dc55ee857a2bdd2dd730bec20865a1b9131caa133131`; archive
SHA-256: `3c79f50c3dfe1466f74c986d800ff8aea8d56d117fcbca4abfdb315a3b20c8d4`.
The format is **observed REST API JSON, not the manual spreadsheet export**.
Only selected exact response fields are retained; no vendor implementation.

- **Identity:** both companies have native company ID 1 and overlapping record
  IDs. Namespace every identity as
  `<instance label>:<native company id>:<resource>:<native id>`; a bare native
  ID or an ID from another instance never resolves (tested).
- **Observed with rows:** companies, currencies, accounts, categories, items,
  contacts (customer/vendor), transactions (income/expense), bills
  (`documents` of type bill, nested items/totals, status `partial`), and bill
  payments (`documents/{id}/transactions`; the same rows as expense
  transactions linked by `document_id`, not counted twice; no reported total).
- **Observed empty (successful, no layout claim):** invoices, taxes, transfers,
  reconciliations. A synthetic invoice create returned HTTP 403, so invoice
  fields and lifecycle are unresolved.
- **Unverified:** manual CSV/XLSX layout, reports, optional modules, fiscal
  data, binary attachments and cross-company authorization within one
  instance. No parity claim.
- **Money/dates:** the API returned JSON numbers; the fixture keeps exact
  decimal strings with scale 2 and full ISO-8601 timestamps with offset.
  `current_balance`, `*_formatted` and totals are source-derived evidence, not
  authoritative postings.
- **Control totals** (minor units, per company, never combined; calculated from
  the seed inputs and re-derived from the fixture rows by the test):

| Company | Income | Expense | Standalone expense | Linked bill payment | Bill | Bill outstanding | Net |
| --- | --- | --- | --- | --- | --- | --- | --- |
| synthetic-alpha:1 | 12345 | 2845 | 2345 | 500 | 1050 | 550 | 9500 |
| synthetic-beta:1 | 8765 | 1534 | 1234 | 300 | 1350 | 1050 | 7231 |

The neutral `company-a`/`company-b` example above is unchanged and keeps its
`unresolved` placeholders; it is not observed data. Both run through the
existing discovery vocabulary; the observed inventory is deliberately
incomplete (reports and other unobserved resources report
`missing_capability`).

**Handoff.** Extractor owners: use the namespaced identity, map each REST
resource to the neutral resource names in the fixture matrix, treat unknown
fields as preserve-only, and do not extend to unverified resources without a
new observation. Destination owners: bills/transactions/payments map to
settlements and reconciliation work (#46/#47) with the operations and
non-actions in the fixture's `operations` section; invoices remain unresolved.

**Native operations required** (each enforced server-side by workspace
capability in the destination, outside this stage): view; correct an authorized
draft (items, contacts, invoices); allocate a payment and reconcile evidence
(transactions); inspect/export a report once an observed format exists.
**Explicit non-actions:** no issuance, payment execution, fiscal transmission or
cancellation; no edits to posted, issued or fiscal historical amounts and
dates; no inferred postings or automatic counterparty creation.

The fixture carries independently calculated per-company control totals (exact
minor units) that the test recomputes with decimal-string arithmetic. Discovery
records carry only IDs, references and digests, so unknown source fields are
rejected by the inventory and preserved only in the fixture content. Company
totals and references never combine across companies. The extractor and
destination owners must still verify version-specific behavior against an
observed synthetic export before any mapping is marked supported.

### Classification of the observed 3.3.2 profile

The fixture's `observed.classification` records one classification per matrix
resource using the [mapping vocabulary](MIGRATION-MAPPING-V1.md)
(`supported`, `preserve-only`, `unavailable`, `excluded`, `unresolved`). It adds
no mapping authority: **no resource is `supported`**, because that requires a
destination planner to verify it. Lifecycle and relation values come only from
the observed synthetic rows; the test checks that relations equal the
references the fixture inventory emits. Identity is the namespaced
`<instance>:<company>:<resource>:<id>`, or `unresolved` where no native ID was
observed.

| Resource | Classification | Lifecycle (observed) | Relations | Destination |
| --- | --- | --- | --- | --- |
| companies | preserve-only | `enabled` field only | none | workspace identity, no creation |
| currencies | preserve-only | `enabled` field only | none | #44 |
| accounts | unresolved | type `bank` | none | accounting core |
| categories | unresolved | types other/income/expense/item/direct_cost | none | accounting/catalog core |
| items | unresolved | `enabled` field only | categories | catalog |
| contacts | unresolved | customer, vendor | none | accounting/catalog core |
| transactions | unresolved | income, expense | accounts, categories, contacts, bills (`document_id`) | #46/#47 |
| bills | unresolved | status `partial` | categories, contacts | #46 |
| bill_lines | unresolved | follows the parent bill | bills, items | #46 |
| payments | unresolved | expense linked by `document_id` | bills | #46 |
| invoices | unresolved | none observed (empty; synthetic create returned HTTP 403) | none | #46, no layout claimed |
| taxes, transfers, reconciliations | unresolved | none observed (empty) | none | no layout claimed |
| reports, attachments, fiscal_artifacts | unavailable | not observed | none | #48/#67, #49/#61 |
| extension.example | unresolved | not observed | none | #49/#66, preserve-only |

**Manual export versus REST.** The manual CSV/XLSX export is a different channel
from the REST JSON above. The fixture keeps it as a separate `manualExport`
record with `observed: false` and `layoutVerified: false`; REST field names are
not manual export column names, and no manual layout is claimed.

### Conversion to the neutral interchange format

Implemented and tested in the optional `librefinance_akaunting` app, not in core.
`AkauntingRestBundleConverter` converts the decoded
`akaunting-3.3.2-public-rest-json` bundle that `AkauntingRestExportSource`
accepts into a `librefinance.interchange.v1` manifest, `.chunk.v1` chunks and
artifacts. It is pure, offline and in-memory: no network, database, ledger or
filesystem access, no source authorization and no apply authority. All
structural checks (profile/version, `<instance>:<company>` labels, page chains,
totals, duplicate IDs, empty-only resources) stay in `AkauntingRestExportSource`;
the converter neither re-implements nor loosens them. The one exception is the
raw JSON shape check of `convertJson()`: `scanJson()` in the converter, not the
adapter's `fromJson()`, rejects an object where the profile defines a list
(`unavailable`, `pages`, `pages[].data`, a bill's `items.data`) with
`akaunting_export_rejected`, before the adapter is constructed once from the
single authoritative decode. The same scan bounds pages, page rows and bill
lines before decoding (`akaunting_collection_invalid_response`). An object with
list-like keys inside an unknown preserved field is a different case and is
rejected as `akaunting_field_shape_ambiguous`. A preserved list or object holds
at most 64 entries or members (the validator's limit); a wider one is rejected
from the text as `akaunting_field_not_representable` before it is decoded.

**Explicit evidence (second argument, never invented):** a stable source
`instanceId` chosen by the caller (never derived from the workspace roster, so
inventories of the same source stay comparable when companies are added or
removed); `snapshotId` and `cutoff` (must equal the bundle's; a snapshot ID
outside the interchange ID format, such as one containing `/`, is rejected with
`akaunting_snapshot_id_unsupported` rather than rewritten); per workspace and
source resource the verified `currency` and `scale` (observed: 2); optionally pinned record
`versions`; optionally authorized attachment bytes keyed by an explicit
artifact ID with its workspace, namespaced record reference, role, media type
and an optional declared SHA-256. The record reference uses the source resource
name, for example `synthetic-alpha:1:transactions:3` (not `settlements`, even though
the emitted neutral record is `settlements/3`); `settlements` and any resource
outside accounts, categories, items, contacts, transactions, bills and bill_lines
are rejected with `akaunting_artifact_reference_invalid`. Without pinned evidence a version is derived
deterministically from the observed row. It identifies the source revision, not
a projection revision. A correction to caller-verified currency/scale evidence
can produce different neutral money and content hashes for the same source
revision. Compare against the previous inventory: changed content is an
explicit conflict, never an unchanged replay or overwrite. Reconcile the
corrected evidence and create a reviewed replacement conversion plan; do not
invent a new source revision or bypass the conflict by changing pinned versions.

**Mapping.** Each `<instance label>:<native company id>` key under `instances`
(for example `synthetic-alpha:1`) is a workspace; the instance label alone is not,
and evidence such as `money` must be keyed by the full workspace key, otherwise
`akaunting_invalid_evidence` is raised. Company totals are never
combined. `accounts`, `categories`, `items`, `contacts` are `master_data`;
`bills` and `bill_lines` are `commercial_document`; `transactions` are
`settlement` records emitted once, always as `settlements/<native id>` so the
replay identity does not change when a bill link is added or removed; a bill
payment carries the explicit `parent` reference to its bill and is never counted
twice. Bill line money has no currency of its own: it must agree with the parent
bill's `currency_code`, otherwise it is rejected. The record ID is
the native ID, unique per workspace and resource. State comes only from observed
`enabled` or `deleted_at` evidence; when a row omits both, `active` is only the
converter default and does not prove that Akaunting reported the row as
enabled. `created_at`/`updated_at` become UTC `Z`
only from timestamps with whole seconds and a `Z` or `±HH:MM` offset; fractional
seconds are not rounded, so valid fractions of one to nine digits yield `null` in
the projected timestamp (the original text stays in `fields.observed`), but their
exact instant is still checked and a value after the cutoff is rejected
(`akaunting_timestamp_after_cutoff`). An offset-qualified timestamp with ten or
more fractional digits is rejected as `akaunting_invalid_timestamp`, even before
the cutoff. Because the
validator cannot order a fractional value, an update that precedes its creation
is rejected when either value has fractional seconds (`akaunting_timestamp_order`).
A `deleted_at` marker with an offset (whole or fractional seconds) is accepted
only if valid and not after the cutoff; offset-free markers carry no zone, are
checked for calendar validity only and are not compared with the cutoff. Money rows are
`{role, minor, currency, scale}` computed by string arithmetic; excess
fractional digits, non-numeric text, JSON floats and a currency mismatch are
rejected. An absent, `null` or unsupported amount is never emitted as `0`: no
money row is written and the field is listed under `fields.absent`. References
carry a `type` and a `role`: `type: parent`, `role: bill` for `document_id` and
bill line to bill (the validator orders parents by `type`); `type: reference` for
account, category, contact, item and category parent. An explicit
`enabled: null` is rejected. `convertJson()` applies its own raw JSON shape
check (`scanJson()`) before decoding. A target
missing from a complete collection is rejected and no link is invented. A bill may
embed its payments (`transactions.data`); the embed stays verbatim in
`fields.unmapped` and is never emitted as a second settlement, but an embedded
amount that differs from the standalone transaction with the same ID in the same
workspace (compared in minor units at the declared scale, so `5.0` equals `5.00`)
is rejected as `akaunting_payment_amount_conflict`, as is an explicit embedded
`currency_code` that differs from the standalone transaction's. The `transactions` envelope
is a JSON object (for `convert()`, a PHP associative array or `stdClass`; a PHP list,
including `[]`, is not an envelope) and only its `data` member is a list of payment
rows. A supplied embedded `document_id` must equal the
enclosing bill (also for an embed whose transaction ID is unknown or absent), and a
supplied embedded `company_id` must equal the workspace company (an omitted one is
inherited). A supplied embedded `amount` that is not a string or integer (including `null`) is rejected
against a known exact standalone amount.
The `transactions` envelope itself must be an object or absent/null; a scalar or a
list of rows (including `[]`) is rejected with `akaunting_payment_amount_conflict`.
For decoded input passed to `convert()`, a supplied non-list `transactions.data`
such as `['id' => 3]` is rejected as `akaunting_payment_amount_conflict`. A decoded
empty PHP array passes that list check but cannot be told from `{}`, so preserving
it fails closed with `akaunting_field_shape_ambiguous`; `convert()` therefore does
not accept a decoded empty payment list. A valid empty payment list is accepted only
through `convertJson()`, which sees the raw `[]`, as is an absent embed through
either entry point. `convertJson()` also rejects a list-like `transactions.data`
object such as `{"0":{"id":3}}` earlier, as `akaunting_field_shape_ambiguous`. A known standalone transaction that names another
bill is rejected with `akaunting_payment_amount_conflict` even when the embed has
no amount: a missing amount skips only the amount comparison. A supplied embedded
`account_id` or `type` that differs from the standalone transaction is rejected
with the same code; omitted ones are accepted. An unknown transaction ID with a consistent or
absent `document_id` skips the standalone comparison and emits no settlement, and so
does an absent embed.

**Raw JSON limits.** `convertJson()` accepts at most 8 MiB (8,388,608 bytes) of
input and JSON depth 32. Exceeding either is rejected as `akaunting_export_rejected`
before any chunk is built. This is separate from the 16 MiB bundle limit, and
repartitioning does not help.

**Preserved and unmapped data.** `fields.observed` keeps known descriptive and
lifecycle values verbatim (for example `status: partial`, with no accounting
meaning assigned). Projected fields (amounts, references such as `document_id` and
`account_id`, and identities) are represented only by their projections (money rows,
references, `id`) and are not copied into `fields.unmapped`. `created_at` and
`updated_at` are copied into `fields.observed` and also projected into
`createdAt`/`updatedAt` when representable; a fractional timestamp projects to
`null`, so `fields.observed` holds the only exact value. An unsupported money value is
the other exception: it stays verbatim in `fields.unmapped.fields` and is recorded as
`unsupported` in `fields.absent`. Only source keys with no mapping stay verbatim in
`fields.unmapped = {status, fields}`; `status` is `preserved_unmapped` or
`none`. Values that break the validator limits (64 keys, depth 6, 4096 bytes,
no secret-like key, no floats) are rejected explicitly, never dropped.

**Resource status.** `invoices`, `taxes`, `transfers` and `reconciliations` are
declared `empty` only when the source verified them empty; any row is rejected.
Never-supplied empty-only collections, `reports`, `attachments`,
`fiscal_artifacts`, `companies`, `currencies` and declared-unavailable names are
returned beside the bundle as `unavailable`/`missing_capability`, never as
empty, and are deliberately not in the manifest so that the validator can report
`complete` for what was transported. A never-supplied data collection (accounts,
categories, items, contacts, transactions, bills) fails closed. Every
classification above stays non-`supported`.

**Artifacts.** Emitted only for caller-authorized bytes: SHA-256 and length are
computed from the original bytes, untouched, and checked against any declared
hash. Missing or empty content, a hash mismatch, a bad media type, an
unreferenced target and a cross-workspace reference are rejected. No attachment
export profile has been observed; only this generic caller-authorized path
exists.

**Neutral layout gap.** The converter output is valid transport but carries no
`fields.layout` and, in the documented rows, lacks the layout facts core requires
for bills (`subtotal`, `tax` and `paid` roles, per-line quantity, discount and tax
evidence) and any tax-rule rows. `BundleValidator::inspect` with the opt-in
`records` option therefore reports those records `layout_missing` (unqualified),
not converted; see `MIGRATION-MAPPING-V1.md`. The converter is outside core and
was not changed here.

The converter then runs `BundleValidator::inspect`, requires `complete` with
`applyAuthorized` false, and fails closed otherwise. `repartition()` reuses
`BundleRepacker` unchanged; chunks are split by record count (250) and by encoded
size, reserving room for the longest repacker chunk ID. The repacker splits each
existing chunk separately and keeps the original chunk boundaries, so the
256-chunk limit applies twice: first to the manifest produced by the initial
conversion (the validator rejects it before `repartition()` can run, e.g. 37
workspaces with seven small populated resources each need at least 259 chunks),
and then to the resulting chunks, not to a fresh partition of all records.
The validator's independent 10,000-record limit also applies to the initial
conversion and cannot be fixed by repartitioning: splitting chunks never reduces
the record count, so 10,001 small contacts are rejected before `repartition()` can
run. Size the initial conversion to fit both limits and leave room for any later
split: 766 small contacts in chunks of 250, 250, 250 and 16 with at most three
records per chunk need 258 chunks and throw `interchange_bundle_limit`.
`repartition()` returns only `manifest`, `chunks` and `artifacts`; callers must
keep the original `unavailable` coverage map beside them, since repartitioning
cannot restore entries that were never part of the wire bundle. The validator's 16 MiB aggregate
limit on declared chunk and artifact bytes plus the encoded manifest bytes also
applies (reserve headroom for the manifest) to the repacked bundle:
repacked chunk IDs are longer than the converter's, so a bundle that sits exactly
at the aggregate limit can exceed it after repartitioning even when the chunk
count is unchanged and below 256; per-chunk headroom does not protect the
aggregate. Error codes never contain source values.

**Empty and ambiguous shapes.** Associative decoding loses shape: an empty array
is either JSON `{}` or `[]`, and an object with keys `"0"`, `"1"` becomes a list.
Callers should pass the raw export text to `convertJson()`, which rejects repeated
member names (`akaunting_duplicate_member`) and list-like objects, keeps `{}` and
`[]` distinct, and keeps the digits of big integer tokens in money fields only
(fractional and exponent tokens, and big integers elsewhere, are rejected).
Raw exports are also limited to 20,000 empty-object paths within mapped rows (not
every `{}` in the raw text), independent of the per-list limit; exceeding the
empty-object count gives `akaunting_field_not_representable`, so an export that
is valid per field can still fail on the export-wide count. The 64-entry list
limit is a separate check. On the decoded-input path (`convert()`), a preserved
list of 65 strings is rejected by `BundleValidator` with `invalid_interchange_list`.
Through `convertJson()` the same list is rejected earlier, by `scanJson()`, with
`akaunting_field_not_representable`, before it reaches `BundleValidator`. A
preserved object with more than 64 members is rejected by `scanJson()` with
`akaunting_field_not_representable`; for such an oversized object the scan remembers
at most 4096 member names, so a repeated name within that bound is reported first as
`akaunting_duplicate_member`, while a repeat of a name past the bound is not detected
and the size rejection stands. A
list-shaped (non-object) entry in an embedded `transactions.data` is rejected with
`akaunting_payment_amount_conflict`; `{}` entries stay valid.
Offset-qualified `created_at`/`updated_at` values
with an impossible date or offset are rejected (`akaunting_invalid_timestamp`);
`-00:00` is read as UTC: `createdAt`/`updatedAt` carry the UTC-projected `Z` value
(for example `2026-01-12T10:00:00-00:00` becomes `2026-01-12T10:00:00Z`), while
`fields.observed.created_at`/`updated_at` preserve the original source text. Absent or
zone-free values stay unknown (`null`).
Each record carries a running byte budget charged while its preserved fields are
copied (JSON-escaped keys and strings, numbers, literals and separators). A record
whose preserved values would exceed the chunk limit, for example nested lists that
repeat one long string, is rejected with `akaunting_record_too_large` as soon as the
running total passes the limit. The budget limits incremental copying only: values
already copied before the rejecting value stay allocated, so it is not an overall
memory bound and callers must still apply their own memory and input-size limits.
Borderline sizes are decided later from the encoded record: the per-record limit is
the encoded record plus the reserved `repacked-256` chunk envelope (the longest ID
`BundleRepacker` can assign, longer than the emitted chunk ID), so that a later
repartition never overflows. A record that fits only the emitted envelope can still
be rejected with `akaunting_record_too_large`. The running budget above is only an
early guard.
Error codes for list-like objects depend on where they sit: an object-valued list in a
structural position (for example an invoice page `data` given as `{"0":{"id":1}}`)
is rejected by the converter's own raw shape scan (`scanJson()`, before
`AkauntingRestExportSource` is constructed) as `akaunting_export_rejected`, while the same
object inside a preserved unknown field is reported as `akaunting_field_shape_ambiguous`.
A supplied embedded payment `contact_id` or `category_id` that differs from the
standalone transaction is rejected with `akaunting_payment_amount_conflict`, like
`account_id` and `type`; omitted fields are not compared.
`convert()` should be used only after the caller has checked that the decoded input
kept its intended shape; it rejects an empty array inside a preserved field with
`akaunting_field_shape_ambiguous` rather than silently rewriting it.
A declared `unavailable` name equal to an emitted neutral resource (`settlements`)
is rejected with `akaunting_unavailable_name_ambiguous`.

**Non-claims.** No ledger mutation, no source authorization, no destination
mapping, no full financial equivalence. Conversion verifies only transport
structure and content (identities, hashes, references); `convert()` accepts no
control totals and does not call `ControlTotalComparator`. Control matching is
shown only by the separate comparator checks in the synthetic tests, and only for
the declared controls.

**Remaining blockers:** nonempty invoice, tax, transfer and reconciliation
layouts; the manual CSV/XLSX export; attachment profiles and binary retrieval;
fiscal artifacts; and the exact REST amount and date field names and types
beyond the observed synthetic rows. Amounts must arrive as exact decimal
strings or integers: an integer amount is accepted with matching money evidence,
while a JSON float (the REST API returned JSON numbers) is rejected until an
exact decimal text is supplied. The exact-decimal rule covers every observed or
preserved numeric field, not only amounts: `currency_rate` is the named example,
so a producer must emit exact decimal text such as `"1.25"` before any
floating-point decoding. A JSON float anywhere in a preserved field fails with
`akaunting_field_not_representable` when it reaches `plain()`; `plain()` is not
loosened. Embedded-payment checks run earlier and can reject first: a known
embedded payment field that disagrees with the standalone transaction, including
an `amount` that is not a string or integer (a JSON float such as `5.0`, or
`null`) or a float reference such as `account_id: 1.0`, is rejected as
`akaunting_payment_amount_conflict` before the embed reaches `plain()`.

### Operations and non-actions per resource

Native operations are only those that make sense for an observed resource; an
empty list means no layout was observed. Every resource has explicit non-actions
for historical and fiscal data.

| Resource | Native operations | Non-actions |
| --- | --- | --- |
| companies | view | no creation/overwrite from source; no change of historical or fiscal identity |
| currencies | view | no rewrite of historical amounts or rates; no implicit conversion |
| accounts | view; inspect opening/current balance as evidence | no balance rewrite; no inferred postings |
| categories | view; correct an authorized draft mapping | no retyping of categories used by posted facts |
| items | view; correct an authorized draft catalog entry | no price rewrite of historical documents |
| contacts | view; correct an authorized draft | no automatic counterparty creation |
| transactions | view; inspect identity; allocate a payment; reconcile evidence | no payment execution; no edit of posted amounts or dates; no inferred postings |
| bills | view; correct an authorized draft; allocate a payment | no edit of issued/posted data or status history; no fiscal transmission |
| bill_lines | view; correct an authorized draft | no edit of lines of issued/posted bills; no historical price rewrite |
| payments | view; allocate a payment; reconcile evidence | no payment execution; no edit of posted amounts or dates |
| invoices, taxes, transfers, reconciliations | none (no layout observed) | no layout or lifecycle claim; no issuance, recalculation, inferred postings, fiscal transmission or cancellation |
| reports | none (not observed) | no availability claim; no qualified historical calculations |
| attachments, fiscal_artifacts, extension.example | none (not observed) | no availability claim; no fiscal transmission, cancellation or signing; no invented module format; no inferred write |

### Blockers (documented, not fabricated)

No observed synthetic export exists for: invoice fields and lifecycle, taxes,
transfers and reconciliation layouts, reports, attachments, fiscal artifacts, or
the manual spreadsheet export. No parity is claimed for them.

**Handoff.** Extractor owners: emit only the observed resources with the
namespaced identity and neutral resource names, keep unknown fields
preserve-only, and request a new observation before adding any blocker resource
above. Destination owners: treat every `unresolved` entry as requiring planner
verification before `supported`; the operations and non-actions above are
required server-side by workspace capability.

## Portable financial content

The separate [neutral financial interchange contract](ADR-0006-neutral-financial-interchange.md)
defines bounded, integrity-checked manifests, chunks and attachments for
authorized financial exports. Discovery totals are not financial content or
authorization to import.
