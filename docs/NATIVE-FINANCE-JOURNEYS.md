<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Native financial journeys: audit and proposed wireframes

### Party identity at issue

Confirming a sale or purchase records, in the same transaction, the customer or
supplier identity as it was at that moment (name, kind, tax ID, email and contact
profile) with the stable contact reference. The invoice detail shows it as
"Party identity at issue", separate from the live contact: later edits or
archiving of the contact do not change it. Documents issued earlier, drafts and
historical imports show "Unknown" and are never filled from the current contact.
No amount, status, fiscal document or ledger entry is affected.

### Member capital and reserve

In Reports, "Member capital and reserve" shows, for a competence year and an
optional member, exact capital and reserve totals per member and month built only
from explicit attribution evidence. A refund is negative. Equity postings without
attribution and attributions with unavailable posting, contact, currency or evidence
are listed as unresolved with the reason; they are never guessed, counted or shown
as zero. "Show source postings" drills down (by member, month and classification)
to the posting, journal and evidence reference and states whether each row is
counted or superseded by a production source. "Export CSV" is offered only with
`reports.export`, reauthorizes each page and neutralizes spreadsheet formulas.

Reference equivalence: signs, production-over-annual precedence and cent-exact
totals follow the AGPL CapitalSocial and FrraAnnual reports of akaunting-reports
(revision `c4d68aeb`, with attribution). Intentional differences: attribution is
explicit rather than inferred from descriptions, categories or item names; revoked
evidence, a changed account class, currency or an unavailable contact make a row
unresolved (`evidence_unavailable`, `not_equity_account`, `currency_mismatch`,
`contact_unavailable`) with totals unchanged; exports carry exact minor units.

### Auditing inconsistencies (Reports)

Reports > "Audit of inconsistencies" > "Run audit" reads the authoritative
records of the active workspace and lists one row per check with its status:
checked, unverified (truncated, overflowing, unknown currency scale or record
types the member cannot read) or unsupported (tax totals against postings,
statement balance, member capital and annual reserve: this repository defines no
source or policy). Unverified and unsupported checks are never shown as clean.
Findings carry a stable code, severity and exact decimal evidence; "Open
journal" loads the journal through the permission-checked ledger route, and
findings on records the member cannot read are omitted. "Export CSV" exports
every check and finding. The audit never writes, repairs or hides a record.

### Linking movements to an invoice, and retrying an interrupted link

One invoice or bill can be paid by several movements that already happened. In
Invoices, "Link movements" lists the unlinked money in or out that fits in the
open amount and links every one that is selected. In Financial movements, "Link to an
invoice" does the same from one movement. A bank line that is not in the ledger yet is
recorded as the payment and reviewed; a draft is confirmed first. "Unlink", in the
recorded payments of the document, undoes only the link and keeps the movement.

Each link has one operation key per immutable attempt. If the response is lost
(network failure or server error) the key stays pending and the unchanged
selection, submitted again, replays the original link (HTTP 200) with no
second allocation, claim, audit entry or balance change. Selecting another
movement, or opening another document, starts a new attempt with a new key. A
definitive rejection also renews the key.
Recording or linking a payment is bookkeeping only: it never instructs a bank,
refunds, reverses or settles several documents.

### Currency precision in native amount fields

The authorized workspace read contract determines the functional currency and
decimal scale. Native journal, movement, transfer, item, invoice, obligation and
settlement forms parse exact minor units with that scale; an account or document
in a different currency cannot silently use the workspace scale for a posting.
When records have their own currency metadata, display uses it; same-currency
records without separate metadata inherit the authorized workspace context.
Historical BRL records without either precision field remain base 100. Unknown,
incomplete or contradictory non-BRL metadata displays an unavailable amount and
prevents monetary submission rather than guessing a scale. Decimal input accepts
a comma or point without grouping; editing uses exact stored minor units.
Workspace changes re-resolve the current context. This does not enable a new
currency, change the server's write restrictions, change tax rates or quantities,
or change the separate optional NFS-e contract.

### Bank synchronization failures

In the native bank view, a failed synchronization shows a stable translated
message for each closed provider code (rate limited, access rejected, provider
unavailable, account mismatch, review required, reader unavailable) and always
states that nothing was marked as synchronized. Unknown provider failures show
the generic provider-failed message; no provider text, URL or payload is shown.
For any failure before the checkpoint commit, trying again resumes from the
same unadvanced start, so the failed window is never skipped or treated as
empty. The end is recalculated on each run and may be later if the UTC day
changed. If a failure happens after the checkpoint commit (for example while
reading the committed row back), the run is reported as failed and its status
is recorded as failed, but the window end has already advanced; the staged
entries were committed beforehand, so a retry resumes from the advanced end and
no data is lost.

### NFS-e: issuer profile and offline readiness

In **Brazilian NFS-e**, a panel below the drafts selects an active BR company with a
14-digit CNPJ and reads, in parallel and without mutation, its versioned issuer
profile and offline readiness from the optional NFS-e module. It shows schema version,
revision, CNPJ, municipality, service code, registration, Simples option and
apuration, special regime, ISSQN taxation and the non-secret credential reference
(absent facts read "Not informed"), plus readiness codes and permanent emission
blockers with a note that nothing is authorized or issued. Changing company or
workspace discards pending responses. With the module disabled, denied, older
(404), mismatched (422) or malformed, the panel fails closed with a dedicated message
while drafts keep working. Installed paired qualification is coordinator-owned and not
yet claimed as passed. See [paired contract](MODULES.md).

### Recurring obligations: preview, generation and payment

The Movements view opens one dialog for a standalone, open, unpaid obligation.
**Preview** lists the exact issue and due dates and the template amount; it stores
nothing. **Approve and enable generation** sends exactly the previewed issue dates
and amount; the server refuses any drift and stores a durable template with pending
future occurrences, still without creating an obligation. **Generation** happens
later, through a Nextcloud background job, one standalone future obligation per
occurrence on its issue date, after revalidating currency, source, period, scope and
the approving user's current capability; a blocked occurrence shows its reason.
The dialog lists created, pending, blocked and cancelled occurrences and lets an
authorized user pause, resume, stop or apply a new version (only pending dates are
replaced). Stopping never deletes obligations. **Payment** is a separate explicit action
on each generated obligation; no step settles, posts to the ledger, instructs a bank,
or issues a fiscal document.

**Bank connection catch-up (#372).** In the banking section an authorized user can
enable or disable "automatic synchronization" per connection (default disabled). Only
enabled, active connections are caught up by the 15-minute native background job, at
most 10 connections and 3 windows per connection per run, as the service actor with no credential.
It only stages pending evidence; nothing is posted, matched or paid, and a paused,
revoked or mismatched connection is skipped. A real provider app is still required.

### Recurring invoice and bill drafts (#418)

1. In Invoices, **Recurring invoices and bills** lists approved schedules with their occurrences; **New recurrence** opens a dialog (Nextcloud Vue) for the party, first issue date, count, interval, month-end rule, due days and lines.
2. **Preview dates and amounts** shows a table of issue date, due date, tax and exact total per occurrence (month-end clamp and leap years included) and writes nothing.
3. **Approve recurrence** stores exactly the reviewed preview; a changed preview is refused with an announced error and the user returns to the form.
4. Generation by the background job creates drafts only, once per occurrence; revoked permission, party, currency or tax changes block the occurrence with a stated reason, and number conflicts block instead of duplicating.
5. **Pause**, **Resume** and **Stop** (with a confirmation dialog) update the schedule; results and errors are announced through `role="status"` and `role="alert"` regions. Journals, obligations and balances stay unchanged (browser evidence: [recurring-commercial-documents.spec.mjs](../tests/e2e/recurring-commercial-documents.spec.mjs)).

### Draft discounts and several tax components (#444)

1. In **Edit draft** (and in a new draft) each line keeps the single **Tax** selector. A legacy line stays exactly as before and is saved with `taxRuleId` only.
2. **Use discount and several tax components** opens an exact discount field (minor units at the workspace scale, never a percentage) and a checklist of tax and withholding rules, up to 10 per line.
3. Reopening a component draft restores the discount and every rule in stored order; saving without changes keeps the amounts. Users without write permission cannot change the form or save.
4. After saving, the detail shows the persisted, server-calculated gross, discount, base and each component's nature, code, rate, inclusive flag, taxable base and amount. The browser performs no tax arithmetic.
5. A discount outside zero to the line gross or an invalid rule selection is announced with `role="alert"` and writes nothing; a 403 shows the generic unavailable message. Nothing is issued or posted (browser evidence: [invoice-draft-edit.spec.mjs](../tests/e2e/invoice-draft-edit.spec.mjs)).

## Scope and observed baseline

The 2026-11-24 synthetic browser review exercised the current navigation
structure before the subsequent SaaS administration localization change.
It rendered 11 application views in desktop/light (1440 × 900) and
mobile/dark (390 × 844), plus instance administration and the CSV picker
dialog. The observed pages did not have document-level horizontal overflow
or captured page exceptions. This is a bounded rendering review, not a full
accessibility or financial qualification. The images below are actual
Nextcloud runtime captures using invented company and accounting data;
the account avatar/indicator is masked and image metadata removed. They
show the observed baseline, not an implemented future design.

Existing source locations: `App.vue`, `navigation.js`, `MovementsView.vue`,
`BankingView.vue`, `DocumentsView.vue`, `ReportsView.vue`, `AccountsView.vue`,
`ImportView.vue`, `SpacesView.vue`, `src/admin/AdminPage.vue`. Preserve the
current canonical routes and scoped data services unless a separately
justified contract change is necessary.

| Journey | Observation and prioritized gap | Priority |
| --- | --- | --- |
| Movements, incoming/outgoing | Registration and statement import are already grouped. Filters labeled only "Todas" are ambiguous; the pale status badge is difficult to read on light background. Add explicit filter names, amounts and state announcements, preserve context and avoid duplicate registration. | P1 |
| Account and bank evidence | A mobile account-statement empty state distinguishes evidence from ledger facts. Keep selected account/currency visible, show pending/reconciled evidence and restore filters when returning. Introduce comparison/preview only through an established server contract. The statement balance review is reachable for any registered bank account (even without movements); switching account or workspace, or editing any evidence field, discards typed evidence, the loaded OFX and the previous result, and a late file read never attaches to another selection. The account review panel (`POST /statement-balance`) shows cutoff, statement and ledger balances, unmatched evidence, unresolved difference, source hash and pending drill-down; missing coverage reads "Unknown", never zero, and it always states "Not certified". | P1 |
| Invoice and settlement | A single invoice action and explanatory empty state exist. Show the commercial nature, amounts, state and link to the one canonical payment workflow. Distinguish partial, paid, reversed, failed and unavailable states; no fiscal issuance is implied. An issued unpaid document offers "Cancel sale"/"Cancel purchase" in its details through a native confirmation dialog with a mandatory reason (#374); the cancelled document and its linked obligation are labelled "Cancelled (commercial)" in the worklists and details, explicitly not a fiscal cancellation, with no refund, reversal, journal entry or fiscal transmission, and localized errors for stale, paid or evidenced documents. Cancelled obligations are listed by the obligations worklist ("A pagar e receber", status "Cancelled obligations"); the Movimentações feed lists only open and partial obligations, so cancelled documents are intentionally absent there. | P1 |
| Migration | An offline neutral bundle is not a destination import. The catalog step of the migration screen validates the file (`/preview`), builds the read-only mapping plan (`/mapping-plan`) with an optional authorized destination company and UTC cutoff, and shows source profile, destination, cutoff, per-record mapping state, preserve-only fields and unsupported/unavailable resources (never as zero; unknown counts read "Unknown"). Applying requires the explicit confirmation and exactly this plan; it runs in resumable bounded batches (`planHash`, `offset`) and shows the per-record result. A 409 or any change of file, destination, cutoff or workspace clears the confirmation, plan and earlier results. After completion, native buttons open the imported companies, accounts, contacts and categories; a successful catalog import is not proof of financial-history equivalence. Movements and transfers keep their existing preview/confirm flow. | P1 |
| Reports | Mobile model list is usable but there is a long transition between model, period, saved configuration and result. Keep account/period context, identify the authoritative posted basis, distinguish empty result, load failure and unavailable report. | P2 |
| Workspace and delegation | Separate environment, book and role. Membership, policy, invitations and book creation can make a dense mobile page; disclose sections progressively. Some icon-only controls require explicit accessible names. | P1 |
| Instance administration | Nextcloud Settings is the correct surface. Effective value, source and revision already appear. Separate instance restrictions from delegated group control and financial roles; shorten repeated explanations and keep audit/recovery separate. | P1 |
| Dashboard, custom fields, modules and search | Existing shortcuts, custom fields and module list should remain scoped. New localized labels and permission-aware search should not add duplicate destinations. Hide unavailable optional actions without concealing a useful explanation to authorized administrators. | P2 |

P1 = correctness, safe operation, authorization clarity or accessibility
before expansion. P2 = next navigation/presentation refinements.
Do not prioritize visual changes over unimplemented domain contracts.

### Captures

The original audit captures are not stored in this repository, and this
document no longer links to them; the audit findings above stand on their
own. The retained evidence is the set of synthetic captures described in
"Verified interaction pattern for worklists and controls" below.

## Low-fidelity interaction wireframes

These are component/interaction proposals, not a screenshot of implemented
behavior. Reuse official Nextcloud Vue components already in the application:
`NcButton`, `NcActions`/`NcActionButton`, `NcTextField`, `NcPopover`,
`NcDialog`, `NcFilePicker`, `NcEmptyContent`, `NcNoteCard`,
`NcLoadingIcon`, `NcListItem` and `NcCheckboxRadioSwitch`. Use standard
Nextcloud theme variables, semantic table headers and descriptive native
inputs; only introduce another component after confirming its API in
the installed official library.

### A. Primary worklist and account drill-down

```text
[Existing app navigation]  [Environment / workspace / role]
                          Movements                      [Register]
                          [Import statement ▼] [Account: all ▼]
                          [Search] [Direction ▼] [State ▼] [Period]
                          [Pending to review: n] [Refresh]
                          Date | Description | Account | State | Amount | Actions
                          ... canonical linked record ...
                          [Previous] page/count [Next]

                          Selecting account:
                          Account details / Statement
                          [Account / currency] [Posted balance] [Evidence status]
                          [Back to movements with filters] [Import statement]
```

Desktop shows a semantic list/table with separate named filters; mobile
stacks the same controls and renders one record per readable row/card,
not two independently loaded datasets. Preserve page/filter state and
focus on return; invalidate the state and reload on workspace switch.
Register opens the existing authorized domain action; row actions are
the canonical actions for that record and role, not a second settlement
endpoint. Do not show evidence amounts as posted cash.

### B. Statement import and historical migration

Source instance binding (#368): the migration screen has a "Source instance
binding" section. The user pastes the inspected bundle, inspects the evidence
(source system, instance and manifest digest are shown), selects the declared
source company, ticks the explicit confirmation and confirms. Only an
`imports.apply` actor can confirm; a conflicting instance or stale binding shows
a localized refusal and changes nothing. The confirmation writes only the
binding: no record, journal entry, payment or reconciliation. Legacy mappings
stay unverified until confirmed. Before confirming, the operator must establish
that every existing mapping in that (workspace, system, company) namespace came
from the bundle's instance: the digest proves only which manifest was inspected,
not where existing mappings came from, and the confirmation does not check
provenance. Confirming attributes all existing mappings in the namespace to that
instance, and a confirmation cannot be rewritten. The v1 batch carries no
instance and the writer does not compare it with the binding, so every later
import into a bound company must come from the bound instance; the screen
states this and the checkbox requires the operator to confirm the provenance.

```text
NcDialog: Import account statement
  Account [selected / required]   Format [CSV / OFX, allowed only]
  [NcFilePicker or supported native local-file control]
  [Download sample CSV]           [Cancel]
  NcNoteCard: validation / file bounds / evidence only
  [Validate and preview] -> bounded rows, duplicate/invalid diagnostics
  [Confirm evidence import]       [Cancel]

Existing Migration route:
  Scope / source inventory -> company/resource mapping -> preview
    -> progress / conflicts -> validation report
  NcNoteCard: unsupported / excluded / denied / incomplete
  [Back] [Explicit permitted operation, only when backend supports it]
```

The statement preview is a server-side dry-run contract on
`POST /imports/preview`, not a client-side promise. Both the Financial
movements and account statement dialogs use it. The user reviews exact
pending amounts, replayed IDs and conflicts, or a strict parser diagnostic.
The confirmation button is available only for a ready fingerprint, and
resubmits the same file and account with that fingerprint. Changes to the
selection, cancellation and obsolete asynchronous responses discard
the preview. A stale state or failure requires a fresh preview. The
existing evidence import remains distinct from ledger posting. Do not enable neutral historical application before
destination mapping, idempotency, reconciliation and permissions exist.
Rejected or inaccessible resources are not "0 records". Use a modal only
for bounded actions; the multi-step migration remains in its existing route.

The migration route uses a labelled step navigation with `aria-current="step"`,
a mapping-plan region with a conflict-review heading, and a count vocabulary
of **Observed: N**, **Verified empty** (explicit zero only) and **Unknown**
(absent). A failed batch offers **Resume import** without duplicating
records; changing the file, cutoff, destination or workspace, or a stale
server response, clears the plan, confirmation and results. Preserve-only and
unsupported resources are explained, and a successful catalog migration is
not proof of financial-history equivalence.

`tests/e2e/neutral-migration.spec.mjs` exercises this journey in a browser with
synthetic neutral bundles: plan (source profile, destination, cutoff, count
states, preserve-only and unsupported resources), conflict review with apply
hidden, a denied (403) plan or apply that writes nothing, incomplete
inventory, stale file/destination/workspace/server-409 invalidation, replay
with existing records, the destination coverage report and navigation to the
native Companies, Accounts, Contacts and Categories views. This verifies the
catalog scope only and does not claim complete parity.

#### B.1 Neutral bundle import (#369)

The migration view keeps the normalized-file path and adds a "Neutral bundle
import" section after the source-instance binding. Journey: paste the neutral
bundle, select it (the declared source instance and workspaces are listed), pick
the source workspace explicitly (the destination is the active workspace; neutral
batches carry no company placement, so no destination company is offered), then
review coverage. The review lists every collection with
its state (`mapped`, `verified_empty`, `unavailable`, `unsupported`) and each
unavailable, unsupported, unqualified or unresolved item individually; an unknown
count is never shown as zero. Batches are shown in dependency order. After one
explicit confirmation the batches are planned and applied one by one through the
existing plan, confirm and apply flow. An interrupted run is resumed by running
again: each batch is re-planned from the recomputed source, already mapped batches
are shown as applied and replays are idempotent by source identity. A changed
bundle, mapping, source workspace or destination clears the confirmation. A missing
source-instance binding blocks the review. Nothing is posted, paid or settled.
Sales invoices and their lines (#400) appear as `invoices` and `invoice_lines`
in the same review: the controls `invoices_total` and `invoices_outstanding`
(total minus the evidenced paid amount) are shown in minor units, a customer that
is only a vendor, a paid status without matching evidence or a total that
contradicts the tax rules is listed as an individual diagnostic and withheld, and
the invoice batch is planned and applied after contacts and tax rules.
A review response holds at most 2000 diagnostics; `diagnosticTotal` is the full
count and `diagnosticsTruncated` is true while more remain. Repeat the review with
`diagnosticOffset` set to the previous offset plus `diagnostics.length` (same bundle
and source workspace) to page through all of them. The source workspace ID has 1 to
64 characters from `A-Z a-z 0-9 _ . : -` and needs a verified source binding.

### C. Commercial documents, payments and reporting

```text
Faturas / Invoices     [New invoice]
[Search] [Sale/Purchase] [State] [Period]
No records -> NcEmptyContent with one authorized action
Rows -> [Open document] -> linked obligation / settlement status
                         [Open canonical payment action, if allowed]
                         [History / original amount / paid / outstanding]

Reports   [Model] [Saved configuration]
[Period] [Account/dimensions when implemented] [Run report]
[NcNoteCard: basis, scope, currency, as-of date]
[Result / empty / failure / unavailable] [Save configuration]
```

One payment entry point must serve linked invoice/obligation, and the
server must reject duplicate or stale operation identities. Do not expose
a second "pay" action in both worklists that bypasses the shared workflow.
Statement review offers explainable server-side reconciliation suggestions
for the selected pending row: exact signed amount, account and a chosen
date window. The reviewer explicitly selects a candidate and then confirms
using the existing matching action. Manual selection stays available;
suggestions do not claim a journal or change balances, and uncomparable
source references are not treated as proof.
When a suggestion is unique, the reviewer can add the pair to a batch review
(up to 25 pairs). The review dialog lists each movement and journal; confirming
sends only those explicit pairs, each is revalidated and confirmed
independently, and the dialog shows a row-level result (reconciled, already
reconciled by this request, out of date, ambiguous, different account or
amount, closed period, already linked by another reconciliation and so on).
This request does not change a rejected pair, but its current state may differ
from the state the reviewer saw (for example, another operator may already have
matched it). If a commit acknowledgement is lost,
that row is labelled "Check state: may already be applied" and the remaining
rows are labelled "Not attempted" and processing stops. After reconciled or
unverified rows the screen attempts to reload so a committed match is shown; if
that reload fails, an error is displayed and the reviewer must resolve it
before relying on the displayed state. Closing the dialog with the close
control drops reconciled rows exactly like **Done**, so reopening the review
lists only rows that still need attention. A response for another workspace or
an abandoned review is ignored as stale. Nothing is posted or paid, nothing is
matched automatically and no existing link is released; the single-match
action remains available.
Limits: 25 pairs per batch and a date window of 0 to 30 days, shared by all
pairs. An exact retry reports "already reconciled by this request" without a
new claim or audit; a competing claim by another operator is never success.
If permission is lost before the request the whole batch is refused and no row
changes; a per-pair denial leaves that row unchanged and the others continue.
Concurrent claims are resolved by the unique journal claim: one batch wins and
the other row reports a competing claim.

An incorrect match can be undone from a reconciled row with **Release
reconciliation**. A native dialog (NcDialog with a required reason in an
NcTextArea) confirms the action; a blank reason is never sent. Only the claim of
that bank movement is released and the movement returns to **Pending** with no
journal entry, posting or balance changed. A closed fiscal period, a link owned
by another module or an already released movement is refused with an
actionable message and no second audit row. The movement can then be reconciled
with the correct journal entry through the usual suggestions.

Reports distinguish posted results from projections. Mixed currencies
and unavailable dimensions cannot be silently aggregated.

The General ledger template requires an explicit account and applied period.
It reports posted debit-positive balances, all rows by stable date/posting
cursor, and exact CSV export authorized separately. Journal detail opens the
actual scoped journal, including the original link on a reversal. If relevant
posted facts change, reapply the report before continuing or exporting.
The report does not change posting basis, create a saved model, or activate
foreign-currency/dimension support.

The Ageing template (payables or receivables) requires an explicit cutoff
date, direction and optional party and currency. A native note explains the
inclusive buckets (not due, 1-30, 31-60, 61-90, over 90 days past due), that
only obligations issued by the cutoff are included, that the balance is the
original amount minus settlements paid on or before the cutoff, and that
cancelled titles without verified native cancellation evidence, or titles
whose dated settlements cannot be proven, are shown as "Evidence unavailable", never as a verified zero balance. Totals are
per currency, never converted. Each title is a drill-down row (linked
invoice shown once), paged by stable identifier, and the CSV export uses the
same applied scope and cutoff. The view is read-only: no collection,
reminder or posting.

Migration reconciliation reads `GET /spaces/{spaceId}/migration-control-totals`
at an explicit cutoff. It returns exact `receivable_outstanding` and
`payable_outstanding` per currency and scale, never netted or summed across
currencies, using the Ageing classification (only settlements paid on or
before the cutoff). Titles with unverified evidence (imported balances without
dated settlements, incomplete history, imported or occurrence cancellation
without verified native evidence) omit that control and appear in bounded
diagnostics, never as zero. A native cancellation is evidenced by its single
audit timestamp: its UTC day on or before the cutoff is a verified zero (not an
open balance), a later day means the title was still open at the cutoff, and no
date is inferred. The result
feeds the ControlTotalComparator; it writes nothing.

#### C.1 Income, expense and tax summaries (#402)

In Reports, "Income, expense and tax summaries" lets a reader choose the
summary, period, basis (accrual or cash), source (posted ledger or invoices and
bills), currency and, for the ledger, category. Totals appear per currency with
the explicit limitation notes; "Contributing records" is the permission-checked
drill-down with a "More records" cursor, and "Export CSV" (requires
`reports.export`) streams the same snapshot. Omitted values show "—" and an
evidence status, never zero; equivalence with another product is not claimed,
and it stays unclaimed where historical evidence is incomplete (status remains
Partial). Browser evidence (authored, not an execution result):
[financial summaries case](../tests/e2e/general-ledger.spec.mjs) covers the
filters and hand-computed drill-down pages, the owner CSV (exact integers, empty
cells for unavailable values, formula neutralization, `equivalence=not_claimed`
footer), a viewer who reads but gets 403 on export with no download, and late
summary or detail responses discarded after a filter change.

### D. Workspace administration and instance policy

```text
Existing Gestões / Workspaces route
  [Environment selector] [Current workspace and role]
  [My workspaces] [Create (if authorized)]
  [Members & invitations] [Review current effective policy]
  [Preferences] [Policy audit history]

Nextcloud Settings / LibreFinance
  [Managed provisioning toggle]
  [Groups: enable / suspend / recover, scoped]
  [Instance effective policy / origin / revision]
  [Legacy ambiguity review] [Audit history]
```

Separate instance policy from environment administration, book financial
permissions and individual presentation preferences. Use section headings,
`NcListItem` and named disclosure/actions; maintain the existing route
and data ownership. A group admin does not become a financial owner.
Revocation, suspension and stale policy must cause a server denial on the
next request; reload canonical state rather than retaining stale controls.

### E. Evidence files on a movement

```text
Movimentações row  [Evidence files]
  Dialog: Evidence files
    Selected record: <movement description>
    Note: selecting a file grants no financial or download permission
    [Choose files from Files]      (native Nextcloud Files picker)
    Preview table: file ID | status | version and SHA-256
      Ready to link | Not found or not accessible | Ambiguous | Unavailable
    [Cancel] [Link N accepted file(s)]
    Linked table: file ID | version and SHA-256 | Original/Derived | Status
      [Check status] [Revoke link]
```

The native Files picker returns file IDs; matching never uses names. The
server previews each pair (`POST /evidence/preview`) and the actor confirms only
the accepted entries (`POST /evidence/confirm`), which revalidates the workspace
scope, native file access and the exact version and SHA-256 before linking.
Confirmation has two stages. A change found during that pre-write revalidation
(changed file, changed workspace scope or lost permission) refuses the whole
batch with a typed error, writes nothing and asks for a new review. Once
writing starts, each item commits on its own: a failure after the first write is
shown per item as refused, earlier links remain, and the panel offers a new
review of the refused files. Repeating a confirmation never duplicates a link:
an item already linked at the same record, file, version and SHA-256 is returned
as linked, but only while the retry still passes the current pre-write
revalidation. If the file changed after a first confirmation whose response was
lost, the retry returns 409 `evidence_stale_revision` while the original
reference stays saved; open the record's saved references and inspect them
before retrying. Reopening a record lists its saved references from the
server, so they can be checked or revoked later. Unavailable, revoked and
denied states show no file name, path, link or bytes; the recorded original
hash never changes when the file is later modified.

Safe evidence linking: link only files you are authorized to use for the
record; a share link or file ID alone is not permission; check the version and
SHA-256 shown before confirming; after a file is replaced, link the new version
explicitly instead of expecting the old reference to follow it.

Auditors can open the dialog to inspect saved references but do not get the file
picker. While a preview or confirmation is running the dialog stays open.
Evidence linked to a pending bank statement stays on the statement subject;
after the statement is matched, the subject list of the resulting journal also
returns those statement references, so they can still be inspected, checked and
revoked from the journal row.

## State and accessibility acceptance matrix for implementation

| State | Required interaction |
| --- | --- |
| Loading | `NcLoadingIcon` with announced status, controls disabled only while necessary; no stale totals attributed to a newly selected book. |
| Empty | `NcEmptyContent` with a contextual next action only when the current role permits it; verified empty is not unknown. |
| Error | `NcNoteCard` with a localized, actionable error and safe retry; no raw response or private fields. Preserve non-sensitive input when safe. |
| Permission denied / suspended | Explain the unavailable operation without leaking foreign identifiers/data; clear stale context, re-fetch permissions, no alternative bypass. |
| Optional module unavailable | Do not expose dead navigation/actions; authorized admin can inspect requirement/activation status. No hidden dependency on a provider or extension. |
| Keyboard/focus | Real semantic labels for controls, distinct accessible filter names, logical tab sequence, Enter/Space on native actions, dialog escape and focus restoration to opener, focus on relevant validation error; no color-only meaning. |
| Light/dark and mobile | Use theme tokens and test readable contrast for statuses/amounts, 390 px viewport without document overflow, no offscreen primary action, accessible responsive table/card semantics. |

Implementation must extend the existing Playwright journeys in
`tests/e2e/ux-refactor.spec.mjs`, `saas-module-policy.spec.mjs`,
`saas-invitations.spec.mjs` and the actual domain integration tests.
Add negative cases for permission loss, failed/duplicate payment,
incomplete preview, unavailable module and cross-book switch; do not
infer backend acceptance from a rendered button. Localize every new
visible source string and preserve stored values. Capture redacted,
synthetic desktop/mobile states and verify exact integrated CI revision.

## Verified interaction pattern for worklists and controls

The pattern below uses only the existing task-based shell and official
Nextcloud components; no competing navigation or design system was added.
The old audit is a historical baseline without retained images. The newly
retained states are captured by the Movements journey in
`tests/e2e/ux-refactor.spec.mjs` when `LF_NAVIGATION_REVIEW_CAPTURE=1`. They
are synthetic: they render mocked activity rows and contain no real records.
Exactly four files are produced, at a 1280 px desktop viewport and a 390 px
mobile viewport, in light and dark schemes:

- `test-results/states-movements-desktop-light.png`
- `test-results/states-movements-desktop-dark.png`
- `test-results/states-movements-mobile-light.png`
- `test-results/states-movements-mobile-dark.png`

CI uploads these files from each browser shard as the artifact
`worklist-state-review-<job-index>` (the job index of the shard that ran the
journey), with seven-day retention. Download them from the workflow run. A
capture counts as evidence for a revision only when it comes from the exact
integrated run for that revision, and a reviewer must open the four files in
that run; a passing test alone does not show how the states look.

- Loading is an announced `role="status"` region (Movements and Reports).
- Verified empty uses `NcEmptyContent` and appears only after a successful
  response with no rows.
- Errors are localized and safe. `financeError()` maps status and a closed
  set of actionable codes (`revision_conflict`, `grant_revision_required`)
  to source strings: 401/403/404 become an unavailable/denied message,
  network and 5xx a retry message, anything else "Financial operation
  failed". Response bodies, raw server strings and identifiers are never
  shown. In Movements a failed or denied first-page load clears rows and
  totals and shows a retry action; a failed "Load more movements" request
  keeps the rows already loaded next to the error. In the Reports saved-report catalog, rows loaded
  earlier stay visible next to the error and retry action. Neither is ever
  presented as an empty list.
- Applied Movements filters (search, direction, state, period; the account
  through the existing bank context) and the selected workspace survive
  navigating away and back, and reset on a workspace switch.
- Hidden or disabled actions are convenience only. The server enforces the
  workspace capability and context for every mutation.

Verified by Playwright in `tests/e2e/ux-refactor.spec.mjs`: keyboard
traversal and filter labeling, focus return after dialog close, no document
overflow at 320 px and 390 px, light/dark contrast (WCAG 4.5:1) of status
badges and amounts, announced loading, safe error, denied, empty, filter and
workspace persistence, and server denial for a foreign context. Invoices
coverage is limited to what Movements and Reports exercise.

This closes the audit/prototype deliverable only when reviewed and
integrated. It does not close the broader UX epic or claim completed
implementation of any proposed financial capability.

Bank connection account binding (#387): in Banking, a manager creating a
connection may fill the labeled optional field "Provider account binding"
(digits only). The text states that it is an operator authorization, not a
verification of ownership, and that it cannot be changed: revoke and create a
new connection instead. After saving, the review row shows only a masked form
(for example `********9012`) or "No provider account binding" for legacy
connections; the full value is never shown, audited or logged. A downstream
provider that needs a confirmed account must compare it with the account it is
provisioned to read and fail closed when it is absent or different. Verified by
`tests/e2e/bank-connections.spec.mjs` with synthetic, redacted data; no bank is
contacted.

Contact records keep optional contact information, billing address and shipping
address in separate expandable native sections. A manager can create, edit or
archive a record; authorized readers can inspect its details without writing.
Changing a profile does not change the existing issued-document reference or
financial postings. Enter an explicit country code only when known; no address
or jurisdiction is inferred.
