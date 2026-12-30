<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Accessibility

LibreFinance aims at WCAG 2.2, level AA. This page says what was checked, what was found and what is
still open. It is **not** a certificate. First audit: 30/12/2026, issue #599.

## What was checked

| Check | How | Result |
|---|---|---|
| 24 workspace screens, light theme | [axe-core](https://github.com/dequelabs/axe-core) 4.14.1, WCAG A and AA rules, Chromium | no serious or critical violation left, with the exceptions below |
| 5 screens, dark theme | the same | the same |
| 8 dialogs that create a record | the same, opened and closed with the keyboard | no serious or critical violation; each dialog takes the focus and gives it back |
| Width of 320 pixels | the 24 screens, content no wider than the window | passes; wide tables scroll inside their own area |
| Menu search | keyboard only | focus visible, result opens with Enter |
| Screen reader | **not done**: needs a person with NVDA or Orca | open |
| Administration page, customer portal | **not done** | open |

An automatic checker finds only part of the barriers. The tests with people below are still needed.

## Barriers found in the first audit

| Screen | Barrier | WCAG | Severity | State |
|---|---|---|---|---|
| 21 screens | At 320 px the breadcrumbs made the page wider than the window | 1.4.10 | serious | fixed |
| All | The focus of the menu search was almost invisible | 2.4.7 | serious | fixed |
| All | The menu was a list placed directly inside another list | 1.3.1 | serious | fixed |
| 20 screens | The button that hides the menu covered part of the first breadcrumb | 2.5.8 | serious | fixed |
| Migration | The file field had no name and could receive an invisible focus | 1.3.1, 2.4.7 | critical | fixed |
| Files of a record | The same file field | 1.3.1, 2.4.7 | critical | fixed |
| Workspaces, categories, organization | The spoken name of the color button differed from the written one | 2.5.3 | serious | fixed |
| Several | Two search areas with the same name | good practice | moderate | fixed |
| Invoices | A heading level was skipped | good practice | moderate | fixed |
| All | The page header used a role that its element does not allow | 4.1.2 | minor | fixed |
| All | Section titles of the menu with 10 pixels | good practice | minor | fixed, now 12 pixels |
| Most lists | The tables have no name of their own, only a heading before them | good practice | minor | open |

## Known limitations

These parts belong to Nextcloud, so the automatic test ignores them.

| Part | Barrier | WCAG |
|---|---|---|
| Initials in an avatar, dark theme | contrast below 4.5:1 | 1.4.3 |
| Top bar | outside this app, not audited | |

In dialogs, Escape does not close the window while the cursor is in a text field, except in the
contact and item forms. This comes from the Nextcloud dialog. The close button works with the keyboard.

These parts were **not reported upstream yet**. Someone must check first if a report already exists.

## Tests a person must do

With NVDA and Firefox, or Orca, in Portuguese, and again with the keyboard only:

- [ ] Create a workspace.
- [ ] Record an income and an expense, make a mistake in the form, and hear the error.
- [ ] Create and issue an invoice.
- [ ] Import a statement and reconcile a line.
- [ ] Read a report and find the total of a category.
- [ ] Write a note with the editor and leave it.
- [ ] The same tasks at 200% zoom.
- [ ] Look at each status and amount without colors.

Write down the date, versions, task, what failed and its severity. Each open barrier gets an issue.

## The automatic test

[accessibility.spec.mjs](../tests/e2e/accessibility.spec.mjs) runs in CI with the browser tests and
fails on a new serious or critical violation. To add an exception, change the list in that file and
explain it in "Known limitations", with the reason. Do not add one for a part of this app.

A new screen must be added to the list of views in that file.

## Report a problem

Open an [issue](https://github.com/LibreCodeCoop/librefinance/issues) with the screen, what you
tried to do, what happened, and your browser and assistive technology. Issues are public: do not
include financial data.
