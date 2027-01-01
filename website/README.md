<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance website

Static pages in Portuguese (`index.html`) and English (`en/index.html`), from the text in
[docs/studies/WEBSITE-CONTENT.md](../docs/studies/WEBSITE-CONTENT.md). **Not published.** They need
no build: open `index.html` in a browser, or serve this folder from any web server.

Before publishing:

- [ ] There is a first release, and every feature listed exists in it.
- [ ] The address is chosen, and who updates the pages at each release.
- [ ] `docs/INSTALACAO.md` points to the App Store.

`tests/frontend/website.test.mjs` checks that the pages load nothing from other sites, have no
scripts and keep the development notice before the features.

To take the screenshots again, with made-up data in a disposable Nextcloud:

    LF_E2E_URL=http://127.0.0.1:PORT LF_TEST_USER_PASS=… node website/capture.mjs
