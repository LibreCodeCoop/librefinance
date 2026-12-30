<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Your theme in LibreFinance

Open **Manage → Workspaces** and find **Theme**.

| Option | What you see |
| --- | --- |
| Same as Nextcloud | The theme of the rest of Nextcloud. This is the initial choice |
| Light | LibreFinance is always light |
| Dark | LibreFinance is always dark |

The choice is yours only, and follows your account to any browser or device. It covers every LibreFinance screen with its menus, dialogs and messages. The Nextcloud header and the other apps do not change.

**High contrast and reduced motion are kept.** If you turned on a high-contrast theme in the Nextcloud appearance and accessibility settings, or in your system, Light and Dark use their high-contrast versions. That is why there is no separate high-contrast option here. The dyslexia font is kept too.

If the administrator enforces one theme for everybody (`enforce_theme`), your choice is saved but has no effect.

## How it works

Nextcloud serves the style sheet of each theme on every page, limited to elements with the attribute `data-theme-<name>`. The `NcThemeProvider` component of `@nextcloud/vue` uses the same attribute to show a part of a page in another theme. LibreFinance sets it on its own root element, on the server, so the page does not show another theme first. Dialogs, menus and messages are added outside that element, so they get the attribute when they appear (`src/appearance.js`).

Reviewed with Nextcloud 35.0.4 and `@nextcloud/vue` 9.14.1 in December 2026.
