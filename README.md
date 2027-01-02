<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance

LibreFinance is an independent, free-software financial management application for **Nextcloud**. It is designed for individuals, shared groups, cooperatives and organizations worldwide. The software does not require an account or subscription with its maintainer, LibreCode Coop, or with any incumbent accounting vendor.

> **Development preview.** See `appinfo/info.xml` for the current version. Not certified for production accounting, tax reporting, banking or financial migration. Its current UI is mainly Brazilian Portuguese; this is **not** yet a translated international release. The current ledger supports **BRL only**, although legal company country codes are configurable. The optional Brazilian NFS-e integration is drafts-only.

## Capabilities implemented in the preview

- Separate personal, collective and organizational financial workspaces, including SaaS environments with delegated administration, restrictive policies and independent financial membership. Legacy group grants remain a separate compatibility mode.
- Double-entry ledger, immutable postings, audited reversals, account balances, categories and manual payment methods.
- Contacts, products/services and configurable legal company profiles, including company logos.
- Custom fields for companies, contacts, items, posted journals and sales/purchase invoices.
- Configurable dashboard layout, with a fixed set of built-in widgets.
- Private HTTP APIs, OpenAPI 3.1, read-only MCP features and an opt-in Nextcloud TaskProcessing assistant.
- Banking, reconciliation, bills, commercial invoicing, taxation and saved reporting **inside the main LibreFinance application**.
- Native import/migration engine for normalized JSON, source-ID mapping, conflict previews, bank staging and audit snapshots (no external source API client).
- Brazilian NFS-e **drafts only**, provided by one optional Nextcloud app.

Banking, obligations, invoicing and reports are now built-in feature areas with server-enforced per-space controls, not separately installed Nextcloud apps. Import belongs to the core. Only NFS-e remains a separately installed optional app; direct external-source migration and provider connectors are a separate future effort.

## What it does **not** yet do

It cannot automatically connect to a bank, process Stripe/PayPal payments, issue an authorized Brazilian NFS-e, migrate an entire legacy accounting system, or deliver formally certified financial statements. Bank statement entries remain separate from posted accounting entries until explicitly reconciled. There are no live bank API credentials or fiscal certificates in this repository.

See the [guide to sales, payables and accounting entries](docs/FINANCIAL-WORKFLOW.md), [functional coverage](docs/FUNCTIONAL-COVERAGE.md), [module contracts](docs/MODULES.md), [roadmap](docs/ROADMAP.md) and [test strategy](docs/TESTING.md).

## Requirements and installation

This preview targets **Nextcloud 35 and 36** and PHP **8.3–8.5**; integration CI tests pinned Nextcloud 35 and 36 server revisions. It remains a development preview, not certified for financial production use. It uses the database configured in Nextcloud and does not require any extra database, JavaScript runtime or container in production.

Install the core as `custom_apps/librefinance`. An administrator can enable it with:

```sh
php occ app:enable librefinance
```

The full financial product is installed with just `librefinance`. Import (`librefinance_import` logical feature) is built into the core. Brazil-specific NFS-e (`librefinance_nfse`) remains a separate app. Former Import schema and data remain compatible; disable, do not uninstall, the old app before a verified upgrade. Workspace managers can switch built-in features on/off without installing arbitrary PHP.

For an existing development instance that has the four former module apps, first back up the full Nextcloud database, stop financial writes, **disable but do not uninstall** those four apps, then upgrade the core with the former Import app disabled and the compatible optional NFS-e app. The core preserves old physical table names and never fabricates historical payment matches. See [module architecture and safe upgrade requirements](docs/MODULES.md).

To build the frontend in a development checkout:

```sh
npm ci --include=dev
npm test
npm run test:openapi
npm run build
```

Only build-time tooling uses Node.js. Both the user and administration bundles
are generated in `js/` and `css/`; these directories are ignored by Git.
The source checkout must be built before using the web interface. Do not commit
compiled assets.

On a Windows machine, follow the [Windows guide](docs/WINDOWS.md).

To prepare an **unsigned** App Store archive from a source checkout with the
locked npm dependencies installed:

```sh
npm run build
make appstore
```

The output is `build/artifacts/librefinance.tar.gz`. It contains the generated
JavaScript, CSS, notices and runtime files, without development dependencies,
source tooling or Git metadata. CI validates the archive with
[LibreCode Release Tool](https://github.com/LibreCodeCoop/release-tool).
The managed `appstore-build-publish.yml` workflow handles signing, artifact
validation and publication of an existing release.

## Development and security

[API documentation](docs/API.md) · [OpenAPI](docs/OPENAPI.md) · [Data model](docs/SCHEMA.md) · [Testing](docs/TESTING.md) · [Contributing](CONTRIBUTING.md) · [Security reports](SECURITY.md).

The test environment uses disposable, **synthetic** Nextcloud accounts and financial records. Never run destructive smoke tests against a production installation. Do not add live bank tokens, certificates, identity documents, client data or internal server credentials to source, test fixtures or issue reports.

All core code is licensed under **AGPL-3.0-or-later**. Third-party dependencies retain their respective licenses and notices; see [third-party notices](docs/THIRD-PARTY.md). LibreCode Coop is a maintainer and copyright holder, **not a mandatory service provider or tenant of the application**. Anyone may self-host and extend this software under its license.
