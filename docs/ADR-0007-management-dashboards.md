<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR 0007: Management dashboards and the reporting dataset

**Status:** proposed for issue #592. No Apache Superset was installed or connected.
Superset facts were read on 30/12/2026 in the documentation of version 6.1.0.

## Decision

1. **The core stays complete without Superset.** The first charts are native, with a table beside each one.
2. **The dataset already exists.** The monthly rows of `GET /spaces/{spaceId}/financial-summary` are the
   read-only reporting dataset. No new endpoint, table or database view is created for it.
3. **Superset is a separate optional integration.** It never reads the Nextcloud database.
4. **Superset is opened embedded, with a token created by the server for one person and one workspace.**

## Why not the other options

### How Superset reads the data

Superset [queries SQL databases](https://superset.apache.org/user-docs/6.1.0/intro/), so it cannot use the API directly.

| Option | Result |
|---|---|
| Direct access to the LibreFinance tables | refused: any internal change breaks it, and it goes around memberships |
| Views in the Nextcloud database | refused: three databases to support, and a leak would expose the whole Nextcloud |
| **A separate reporting database, filled from the API by the optional integration** | **chosen**: only totals leave, and it can be erased and filled again |

The account that Superset uses can only read that database. The integration writes with another
account. Both credentials stay outside the repository.

### How memberships reach Superset

| Option | Result |
|---|---|
| Accounts and roles kept in Superset by hand | refused: someone removed from a workspace would still see it |
| Single sign-on with copied roles | refused for now: two places to be wrong |
| **[Guest token](https://superset.apache.org/user-docs/6.1.0/using-superset/embedding/) for one dashboard, with a row rule for one workspace** | **chosen** |

For each opening, LibreFinance checks `reports.read` on the server and only then asks for the token.
The rule `space_id = N` is written by the server, never by the browser. The documented default
lifetime is five minutes, so **a person removed from a workspace can keep the open dashboard until
the token expires**. Export is off in the dashboard, because `reports.export` is a separate permission.

### Embedded or separate

Embedded, so that LibreFinance keeps deciding who enters. The allowed domains of each dashboard list
only the address of that Nextcloud. Opening Superset separately stays for those who build the dashboards.

## The dataset

`GET /spaces/{spaceId}/financial-summary?report=income_expense&from=&through=&basis=` answers `breakdown`:

| Field | Meaning |
|---|---|
| `currency` | the currency of the row; currencies are never added together or converted |
| `month` | `YYYY-MM` of the entry |
| `categoryId` | category, or `0` when there is none |
| `incomeMinor`, `expenseMinor` | exact text in minor units; reversals are already deducted |
| `rowCount` | entries behind the row |

The rows add up to `currencies` of the same answer. The detail endpoint, with the same filters, lists
the entries of any month and category. It carries no name, tax ID, bank data or description.
A period is limited by the number of groups, and the reports share a limit of 60 readings per minute.

## Indicators

| Indicator | Formula | Basis | Source |
|---|---|---|---|
| Income, expenses | sum of `incomeMinor`, `expenseMinor` | accrual or cash, always shown | dataset |
| Result | income less expenses | the same | dataset |
| Previous period, same period last year | the same reading with other dates | the same | dataset |
| Cash balance | sum of the bank accounts on a date | cash | accounts |
| Overdue receivables and payables | open amount with due date before the date chosen | open documents | ageing report |
| Projected cash | expected receipts less expected payments, per month | forecast, never added to real figures | projected cash flow |
| By customer or supplier | issued invoices filtered by contact | accrual or cash of the documents | summary with `source=invoices` |
| By project | not available: the summary has no project | | needs its own issue |

A percentage change is not shown when the earlier value is zero or negative. Year-end closing entries
are left out, so a closed year keeps its result, as in the income statement.

Income, expenses, result, cash balance and overdue amounts belong in the native dashboard. Free
exploration, many workspaces side by side in the screens of a specialist, and custom charts belong in Superset.

## Consequences

- The optional integration needs its own repository, a job that fills the reporting database, and a cleaning of workspaces that turn it off.
- The figures in Superset have the age of the last run, and each dashboard must show it.
- A changed category or a late entry changes past months, so each run rewrites the months it reads.

## Not done yet

- [ ] Approve this decision and the repository of the integration.
- [ ] Native charts, accessible, on mobile and in the dark theme.
- [ ] Test the token and the row rule in a real Superset, including changed tokens and another workspace.
- [ ] Decide who maintains a Superset server, which is another system to update.
