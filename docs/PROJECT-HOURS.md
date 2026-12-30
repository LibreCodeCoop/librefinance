<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Hours as a cost of projects: evaluation

Status: not implemented. The margin by project counts posted costs only.

## What exists

The core has no hours. A time tracking connector lives in its own app and, today, serves cooperative production
(see `docs/MODULES.md`). `GET /spaces/{spaceId}/dimensions/{definitionId}/margins` takes revenue and expense from
the ledger, so an hour that nobody posted as a cost does not appear, and a project without costs is shown as
"No cost recorded" instead of zero.

## Recommended design

1. The connector app keeps the hours, the hourly costs and the mapping between its projects and the values of a
   LibreFinance dimension. The core stores none of them.
2. A person with `ledger.post` reviews a period in the connector and posts its cost as one ordinary balanced entry
   per project or a single entry with allocations (`POST /spaces/{spaceId}/journals`, `allocations`). The margin then
   includes it without any change to the report, and it stays equal to the income and expense summary.
3. A stable `externalKey` per workspace, period and project makes a retry harmless. A correction is a reversal and a
   new entry.

Posting is preferred to adding hours only to the report: a cost outside the ledger would break the rule that the
projects plus the unassigned rest equal the general report, and salaries already posted would be counted twice. The
entry must therefore credit the account where the payroll cost was posted, not a bank account. An accountant must
choose that account.

## Access to hourly costs

- An hourly cost can reveal a salary. The connector must require its own permission for it and must never return it to
  `reports.read`.
- The posted entry must not carry the hourly cost or the name of the person in its memo. A project with one person
  and visible hours still allows the cost to be derived; group the period or the people in that case.
- Kimai leaves the rate fields out of its timesheet API for users without the permission to see them, from version
  2.66.0 according to its upgrade notes (https://github.com/kimai/kimai/blob/main/UPGRADING.md, read on 2026-12-29).
  The connector must treat a missing rate as unknown and stop, never as zero, and must not rely on an older server to
  hide it.

## To decide before implementation

- Which cost of an hour to use: contracted cost, payroll divided by hours, or a fixed internal rate.
- Who may see it, and whether projects with a single person are shown.
- The account credited by the entry, with an accountant.
