<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: service orders and warranty

First part of issue #651, written on **30/12/2026**. **No business was interviewed.** The steps below
are the author's starting hypothesis, to be corrected by the interviews. They are not findings.

## Recommendation

**Do not create an app yet.** Interview first. For the interviews, use this order of preference:

1. **Sales orders (#634) with a board in Deck**, when the job has a price agreed before the work.
2. **A separate small app**, only if the interviews show that equipment history and warranty are used every week.
3. **An existing maintenance app**, for businesses with recurring visits.

In every case LibreFinance only receives a draft invoice. Equipment and warranty do not enter the core.

## Steps to confirm

| Step | What is recorded | Who | Question for the interview |
|---|---|---|---|
| Receive | customer, equipment, serial number, complaint, accessories, photos | front desk | What do you write down, and what do you forget? |
| Diagnose | cause, parts and hours expected | technician | Do you charge for the diagnosis? |
| Approve | price, deadline, answer of the customer | customer | How do they approve today? What happens when they refuse? |
| Work | parts used, hours, notes | technician | Who writes the hours, and when? |
| Return | test, signature, date | front desk | What about equipment nobody collects? |
| Invoice | parts and services on a draft | finance | One invoice per job, or one per month? |
| Warranty | end date, what it covers | front desk | How often does it come back? Who pays? |

Interviews should cover different kinds of work, such as electronics repair, vehicles and
installation. Record the answers without names of customers.

## Options

| | Deck only | Sales orders (#634) and Deck | Separate app | MaintenanceCheck |
|---|---|---|---|---|
| Exists today | yes | orders not built yet | no | yes, 1.4.3 of 25/12/2026 |
| Status board | yes | yes | to build | yes |
| Parts and hours with prices | no, free text | yes | yes | parts by code; prices not checked |
| Equipment history | no | no | yes | yes |
| Customer approval | by hand | quote (#623) | yes | optional signature |
| Warranty | due date on a card | due date on a card | yes | not found in its page |
| Goes to a draft invoice | by hand | yes | yes | needs a connector |
| First version (estimate) | none | small, after #634 | 6 to 10 weeks | 2 to 4 weeks for a connector |
| Upkeep | none | low | high: a second app to update for each Nextcloud | low, but depends on another project |

Estimates by the author, not measured. [Deck](https://github.com/nextcloud/deck) has a
[REST API](https://github.com/nextcloud/deck/blob/main/docs/API.md) for boards and cards.
[MaintenanceCheck](https://github.com/aSoftwareByDesignRepository/nextcloud-maintenancecheck) is
AGPL-3.0-or-later, supports Nextcloud 32 to 35 in the App Store, and emits an event with the parts
used when an order closes. It was read, not installed. Its repository is five months old.

## How a job becomes a draft invoice

| In the job | In the draft invoice |
|---|---|
| Part | a line with a product, quantity and unit price |
| Hours | a line with a service; the quantity is a whole number, so 1h30 becomes 90 minutes with a price per minute, or 1 line with the total |
| Part covered by warranty | not on the invoice; it is a cost of the business |
| Part paid by the manufacturer | a second invoice, to the manufacturer |
| Discount | a line discount in cents |
| Order number | the invoice number or the notes |

The **prototype** is the integration suite of the CRM study (issue #622). It sends two lines,
one of them with hours, prepares one draft, refuses a repeated request and lets only a manager issue
it. A service order needs nothing else from the core.

## Rules for any option

- The order creates no ledger entry and no receivable. Only the issued invoice does.
- The approval keeps the price and the text the customer saw. A change needs a new approval.
- The warranty belongs to the equipment and the service, not to the invoice.
- Photos can show personal data on a screen. They stay in Nextcloud Files, with access only for the team, and have a deletion date.
- **The legal warranty in Brazil needs checking.** The [Consumer Code](https://www.planalto.gov.br/ccivil_03/leis/l8078compilado.htm) sets periods for complaints about services and products. The app must never show a shorter period as if it were the full right of the customer.

## Not done yet

- [ ] Interviews with at least three businesses, and the steps above rewritten with real examples.
- [ ] Whether whole-number quantities are enough for hours.
- [ ] A trial with a real job, on paper or in Deck, before any code.
- [ ] A final recommendation. The one above can change after the interviews.
