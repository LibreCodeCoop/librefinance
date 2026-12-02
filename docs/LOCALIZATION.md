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

## Updating the catalogs

The standard Nextcloud translation tool from nextcloud/docker-ci generates
the source template and runtime catalogs. The following commands were
validated with translationtool.phar at repository revision
`a823dbf56fa0837547825f3f188827da49aee767`, PHP and GNU gettext. Obtain the
tool from the official repository; run from the application root:

```sh
php /path/to/translationtool.phar create-pot-files
msgmerge --update translationfiles/pt_BR/librefinance.po translationfiles/templates/librefinance.pot
msgfmt --check -o /dev/null translationfiles/pt_BR/librefinance.po
php /path/to/translationtool.phar convert-po-files
npm test
npm run build
```

Review extraction warnings and the resulting diff. Preserve SPDX notices in
the template and the catalog annotations in REUSE.toml; keep source references
repository-relative. Translate each new source message in the PO catalog,
review placeholders and plurals, and commit the generated runtime catalogs
alongside their sources. Do not edit generated catalogs independently.

### Reproducible generation

Use `msgmerge --update --no-fuzzy-matching` so that a changed source message
never inherits a fuzzy translation from a similar message; a new message stays
untranslated until a person translates it. Run this procedure in a clean
checkout and do not edit the generated catalogs by hand:

1. Run `create-pot-files`, then normalize the template before comparing or
   committing it. Restore the SPDX header that the tool does not keep. Replace
   any temporary absolute source reference with the repository-relative path.
   Set `POT-Creation-Date` to the value already committed, so the generation
   timestamp does not create a diff. Change no `msgid`, `msgid_plural`,
   `msgctxt` or `msgstr`.
2. Run `msgmerge --update --no-fuzzy-matching` on each PO file and normalize it
   the same way. Then run `msgfmt --check` on each PO file.
3. Run `convert-po-files`. It rewrites `l10n/pt_BR.json` and `l10n/pt_BR.js`.
4. Compare the set of nonempty `msgid` values in the template before and after
   extraction. Compare the translated entries before and after the merge. Only
   intentional source changes should add, remove or change entries. Keep every
   existing translation, including `Export CSV`, with its named placeholders
   and plural forms.
5. Repeat steps 1 to 3 from a clean checkout. The normalized PO and POT files
   and the generated JSON and JS files must have identical checksums, for
   example from `sha256sum`.

Source references of the form `specialVueFakeDummyForL10nScript.js:N` in the
template and the PO files are an artifact of the extractor. It converts the
Vue templates into one temporary script and cites line numbers in that
script, so `N` is not a line in a repository file. Use the `#. TRANSLATORS`
comment, which names the real source file, to locate a message.

Extraction can print unterminated-string warnings for source files. A warning
does not prove that a message was lost, and it is not fixed by editing a
catalog. For each warning, open the cited source line. Check that the
message is still extracted into the template, or fix the source expression in
a separate, reviewed source change. Record any warning that remains in the
review notes. Do not report a warning as resolved unless a new extraction no
longer prints it.

### Catalog validation

`tests/e2e/localization-shell.spec.mjs` contains catalog-consistency tests
that run in Node, without a browser or login. They parse
`translationfiles/pt_BR/librefinance.po` (multi-line strings, `msgid_plural`
and `msgstr[n]`), `translationfiles/templates/librefinance.pot`,
`l10n/pt_BR.json` and `l10n/pt_BR.js`, and check that:

- every nonempty template message has exactly one PO entry and no
  `msgctxt`/`msgid` key is duplicated;
- named placeholders such as `{name}` and printf tokens match between the
  source message and every translated form, including each plural form;
- plural entries have the two forms required by
  `nplurals=2; plural=(n > 1)`, and the PO, JSON and JS catalogs declare it;
- the translated PO entries equal the JSON and JS runtime catalogs;
- `Export CSV` maps to `Exportar CSV` in all four catalogs;
- every `t()` and `n()` message in `src/views/ReportsView.vue` and
  `src/components/GeneralLedgerReport.vue`, including multi-line calls, has
  a translation. The failure message lists the untranslated messages.

Run it after the regeneration steps above, for example with
`npx playwright test tests/e2e/localization-shell.spec.mjs -g catalog`. These
tests do not replace the checksum comparison in step 5 of the reproducible
generation procedure, which checks that the template and the catalogs are
deterministic.

### Native extraction test (opt-in)

The same spec contains a group, `native translation extraction workflow`, that
automates the procedure above. It is opt-in because `translationtool.phar` is an
external tool that the repository does not ship. Set
`LIBREFINANCE_TRANSLATIONTOOL_PHAR` to the phar path; `php`, `msgmerge` and
`msgfmt` must be on `PATH`. When the variable is unset or the file is missing,
the group is skipped with an explicit reason. Run it with:

```sh
LIBREFINANCE_TRANSLATIONTOOL_PHAR=/path/to/translationtool.phar \
  npx playwright test tests/e2e/localization-shell.spec.mjs -g "native translation extraction"
```

The test copies the Git-tracked files (using `git ls-files`, keeping working-tree
edits to them and omitting untracked files) into a fresh directory under the Playwright
output directory (never `/tmp`), runs `create-pot-files`, normalizes the
template (SPDX header, repository-relative references, committed
`POT-Creation-Date`), then runs `msgmerge --update --no-fuzzy-matching`,
`msgfmt --check` and `convert-po-files`. It asserts that the extracted nonempty
`msgid`, `msgid_plural` and `msgctxt` set equals the committed template, that
merged translations are unchanged (including `Export CSV`, named placeholders
and plural forms), and that the regenerated `l10n/pt_BR.json` and
`l10n/pt_BR.js` equal the committed files. A second test repeats the pipeline
from another clean copy and asserts identical SHA-256 checksums for the
template, PO, JSON and JS files, which replaces the manual step 5.

The extraction output is attached to the test report, together with a
`msgid-summary` attachment that lists the committed and extracted message counts
and the added and removed messages. Review the warnings as described above. The
Node catalog tests do not replace this test.

#### Required mode

Without further settings a skipped group looks like a pass. Set
`LF_REQUIRE_NATIVE_L10N=1` to make the group mandatory: it then never skips and
fails with an explicit message when the phar, `php`, `msgmerge`, `msgfmt` or
`git` is missing. `tests/ci/smoke.sh` forwards both variables to Playwright and,
in required mode with `LF_RUN_PLAYWRIGHT=1`, exits with status 2 before starting
the lab if the phar file, `php`, `git`, `msgmerge` or `msgfmt` is absent.

When `GITHUB_ACTIONS=true` and `CI=true`, `smoke.sh` enables required mode by
itself. It downloads the official `translationtool.phar` from
`nextcloud/docker-ci` at commit `a823dbf56fa0837547825f3f188827da49aee767`
(`translations/translationtool/translationtool.phar`) into a private temporary
directory, verifies SHA-256
`667ca0a3d7ca8858f66f72007792d5bbab867dba6b1bb458d95ec7a74f17385f` before
use, exports `LIBREFINANCE_TRANSLATIONTOOL_PHAR` and removes the directory on
exit. A download or checksum failure exits with status 2 and prints the actual
reason; the script never installs system packages, so `php`, `git` and gettext
must already be installed on the runner. Outside GitHub Actions the maintainer
supplies the phar and both variables.

The three CI shards `1/3`, `2/3` and `3/3` are all permitted. The two native
tests form one serial group, so exactly one shard schedules them. After each
shard, `smoke.sh` reads the Playwright JSON report and prints one
`LF_BROWSER_RESULT` line per native test with its exact path, line, nested title
and status. It fails if a scheduled native test is skipped or fails, or, when
all shards run in one invocation, if the two tests did not run. Because a filter
could deselect the native tests, `smoke.sh` exits with status 2 when
`LF_REQUIRE_NATIVE_L10N=1` is combined with `LF_E2E_GREP`.

Exact command:

```sh
LF_REQUIRE_NATIVE_L10N=1 LIBREFINANCE_TRANSLATIONTOOL_PHAR=/path/to/translationtool.phar \
  npx playwright test tests/e2e/localization-shell.spec.mjs -g "native translation extraction"
```

Evidence a reviewer must see:

- the two native tests ran and were not skipped;
- the SHA-256 checksums of the first and second regeneration match
  (the determinism test passes);
- the `msgfmt --check` output in the `extraction-log` attachment shows no error;
- the extraction warnings recorded in the `extraction-log` attachments, and the
  `msgid-summary` attachment.

`npm test` and `npm run build` are separate commands and do not run or replace
this check.

This procedure covers catalog generation only. Browser verification remains a
separate check in CI.

For browser verification, change the Nextcloud account language and check
the same workspace and navigation route in both languages. The focused
Playwright test in `tests/e2e/localization-shell.spec.mjs` checks native
language selection and that changing language preserves workspace identity,
routes and keyboard navigation.

Optional apps maintain independent catalogs under their own Nextcloud app
IDs. Use native locale-aware display formatting while retaining exact
monetary amounts and canonical dates in the underlying contracts.
