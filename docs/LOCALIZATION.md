<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Localization

LibreFinance uses the Nextcloud language preference. English source messages
are the fallback; the Brazilian Portuguese catalog is in `l10n/pt_BR.json`
and `l10n/pt_BR.js`. The application shell, navigation/search labels, amount-validation messages,
instance administration, SaaS policy editor, environment provisioning, external invitation panels, bank and chart-of-accounts screens, categories, contacts, item catalog, report templates and saved-report configuration, posted journal history and entry form, Markdown notes, financial assistant consent and status, dashboard widgets, summary and trend labels, contextual cash flow and work-queue labels, unified movement register with planned and posted entries, transfer and statement import/review controls, commercial invoice creation and details, tax rule settings and cash payment dialogs, migration previews and consent, import coverage statuses, optional NFS-e draft presentation, workspace access and role labels, installed core feature descriptors and controls, payment method management, exchange-rate history, financial environment selection, custom-field designer, company registration and identity, workspace creation and archival, reusable custom-field panels and shortcuts, and shared sortable headers use this mechanism. Ledger amount and journal/assistant date presentation respect the Nextcloud locale while retaining stored minor units and ISO calendar dates. Language preference does not translate user-entered notes or trigger an AI provider request. Other existing screens still
need migration from literal messages; these catalogs do not imply full
translation of the application.

Use `t('librefinance', 'English source message')` from `@nextcloud/l10n` in
frontend code and the Nextcloud localization factory in PHP. Use native
plural handling (`n`) when a message depends on a count, and keep named
placeholders intact in every language. Do not assemble translated sentences
by concatenating fragments. User-provided names, stable navigation IDs,
account codes and persisted financial values must not be translated.

Accounting date fields use the browser's native date control, which determines
how dates appear. Forms use Gregorian calendar dates in `YYYY-MM-DD` format
with years `0001` through `9999`. A date retains its calendar day across time
zones, and clearing a field leaves its form value empty.

## Nextcloud Transifex workflow

Use the official [Nextcloud translation workflow](https://docs.nextcloud.com/server/latest/developer_manual/app_development/translation.html).
The `.tx/config` resource is `o:nextcloud:p:nextcloud:r:librefinance`.
The Nextcloud translation service must register this app before automated
synchronization can start; configuration alone does not activate that service.

Only the runtime `l10n/<language>.json` and `l10n/<language>.js` catalogs
are tracked. The official extractor and Transifex use `translationfiles/`
for transient POT/PO exchange. Never commit those intermediates or the tool.
Translate new strings through the translation service; untranslated messages
fall back to their English source. Preserve existing translations, placeholders
and plural rules. Do not introduce a second translation generator.

## Catalog and extraction validation

The Node and Playwright catalog tests validate matching PHP/browser catalogs,
Portuguese plural rules, named and printf placeholders, and existing translated
report messages. They also prohibit tracking PO/POT intermediates.

The native extraction group runs the official `prepare-source-validation`
command in a disposable copy of Git-tracked sources and validates the extracted
message identities and generated English validation catalogs. It repeats
extraction in another clean copy and compares semantic results, not volatile
POT timestamps or fake Vue source line numbers. This verifies the extractor
and conversion without requiring a committed PO or POT.

Run the native checks with the pinned Nextcloud tool and GNU gettext:

```sh
LF_REQUIRE_NATIVE_L10N=1 LIBREFINANCE_TRANSLATIONTOOL_PHAR=/path/to/translationtool.phar \
  npx playwright test tests/e2e/localization-shell.spec.mjs -g "native translation extraction"
```

CI provisions gettext and verifies the tool SHA-256 before running the two
required native tests. The test reports preserve extraction output and the
source message inventory. Inspect any extraction warnings; do not claim that
a successful extraction proves every source expression is translatable.
New translations may arrive asynchronously, so the extracted source inventory
is not required to equal the current Portuguese catalog.

For browser verification, change the Nextcloud account language and check
the same workspace and navigation route in both languages. The focused
Playwright test in `tests/e2e/localization-shell.spec.mjs` checks native
language selection and that changing language preserves workspace identity,
routes and keyboard navigation.

Optional apps maintain independent catalogs under their own Nextcloud app
IDs. Use native locale-aware display formatting while retaining exact
monetary amounts and canonical dates in the underlying contracts.
