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

`tests/import/fixtures/akaunting-profile-v1.php` is a deterministic synthetic
two-company example with a capability/verification matrix. It reuses the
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

## Portable financial content

The separate [neutral financial interchange contract](ADR-0006-neutral-financial-interchange.md)
defines bounded, integrity-checked manifests, chunks and attachments for
authorized financial exports. Discovery totals are not financial content or
authorization to import.
