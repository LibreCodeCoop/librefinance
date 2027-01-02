<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: connecting a CRM to LibreFinance

First part of issue #622, written on **30/12/2026**. The apps below were **read, not installed**, and
nobody was interviewed. The proof of concept simulates the CRM and runs against the real LibreFinance API.

## Recommendation

**Integrate, do not create a CRM.** Offer one documented flow that any CRM can use: find or create the
customer, then prepare a draft invoice. It works today with public APIs. Choose the first app only
after trying two of them with people who sell.

## Apps found in the Nextcloud App Store

| | Pipelinq | CustomerCheck | Reidel CRM Hub | Ticky CRM |
|---|---|---|---|---|
| Version read | 0.6.0-beta.14, 23/12/2026 | 1.11.0, 25/12/2026 | 0.5.7, 28/12/2026 | 0.7.0, 03/12/2026 |
| License | EUPL-1.2 | AGPL-3.0-or-later | GPL-3.0-or-later | AGPL |
| Nextcloud | 32 to 35 | 32 to 35 | 34 and 35 | 33 to 35 |
| Repository since | February 2026 | July 2026 | November 2026 | June 2026 |
| Contributors on GitHub | several people of one company, and bots | one company account, and bots | one | two |
| Test files counted | about 3,250 | about 575 | none found | 1 |
| Pipeline of opportunities | yes | yes | no, contacts and projects | not found |
| Brazilian Portuguese | not found | yes | not checked | no, English and German |
| Ways to integrate | OpenAPI file with 384 paths | PHP classes for its sister apps | REST with a token | not checked |
| Needs another app | OpenRegister, which keeps all its data | no | Contacts recommended | no |
| Overlap with LibreFinance | point of sale, expenses and billing | works with an invoicing app of the same maker | small | products and time tracking |

Sources: repositories of [Pipelinq](https://github.com/ConductionNL/pipelinq),
[CustomerCheck](https://github.com/aSoftwareByDesignRepository/nextcloud-customercheck),
[Reidel CRM Hub](https://github.com/reidellawfirm/crmhub-nc-app) and
[Ticky CRM](https://github.com/IdentSpace/ticky_crm), and the App Store list. A file count is not a
measure of quality. None supports Nextcloud 36 in the version read.

**Proposed for the trial:** CustomerCheck, for its features and translation, and Pipelinq, for its
documented API. All four are less than a year old, so any choice must be easy to undo. That is one
more reason for a flow that does not depend on the app.

## Who owns each field

| Data | Owner | The other side |
|---|---|---|
| Lead, opportunity, conversation, forecast | CRM | LibreFinance never sees it |
| Legal name, tax ID, billing address | LibreFinance | the CRM shows it, or keeps its own note |
| Contact people, phone, e-mail for sales | CRM | copied only when the customer is created |
| Products, prices and taxes | LibreFinance | the CRM reads them |
| Quote | LibreFinance (#623) | the CRM keeps the link |
| Invoice, payment, balance | LibreFinance | the CRM shows the status only to people allowed to see it there |
| Link between both records | CRM | it keeps the LibreFinance contact ID |

## The flow, proven

[external-draft-invoice.php](../../tests/integration/domains/external-draft-invoice.php) plays the CRM:

1. Look for a customer with the same tax ID. If there is none, create it.
2. Create a draft with the ID of the opportunity as the invoice number.
3. Repeat the request. The number is unique per workspace, so the answer is `409` and no second invoice exists.
4. A manager reviews and issues it. An operator can prepare the draft, but cannot issue it.

It also proves that people outside the workspace see and create nothing, that a viewer creates
nothing, and that a draft leaves the ledger untouched. It needs no change to the core.

### Limits found

| Limit | Effect | Way out |
|---|---|---|
| The contact search looks only at names | an outside system must read every page to find a tax ID | a Nextcloud app on the same server has `FinanceApi::contactsByTaxIds`; a REST filter would help everyone |
| A contact has no unique external ID | two requests at the same moment could create two customers | keep the link in the CRM, one request at a time; duplicates can be merged |
| An operator cannot create customers | the person who sells needs a manager for a new customer | keep it: it protects the records |
| The opportunity ID becomes the invoice number | the number is not the usual sequence | the person can change it in the draft, but then a repeated request is no longer stopped |

The last limit is the most serious one. A CRM app must also store the ID of the invoice it created.
If two apps need this, a core method that creates one draft per external key would be worth it, as
`createModuleBills` already does for bills.

## Personal data in both apps

| Request | In the CRM | In LibreFinance |
|---|---|---|
| Correct | its own fields | name and billing data; issued invoices keep the original |
| Merge | its own merge | contact merge; `ContactsMergedEvent` tells apps the new ID |
| Delete | delete leads and conversations | archive the contact; issued documents stay for legal reasons |

Each side answers for its own data. Deleting in one never deletes in the other, and the CRM must say so on the screen.

## Effort and risk

Estimates by the author, not measured.

| Path | First version | Upkeep | Main risk |
|---|---|---|---|
| Integrate with an app, through a small connector | 3 to 5 weeks | low | the app changes or stops |
| Contribute the connector to the app | 3 to 6 weeks | shared | the maintainer may refuse |
| Create a CRM | 6 months or more | high | time taken from finance |

## Not done yet

- [ ] Interviews with at least three people who sell or bill.
- [ ] Trial of the apps with synthetic data: access control, accessibility and security.
- [ ] A connector to a real CRM.
- [ ] Follow-up issues to approve: REST filter by tax ID, and a draft invoice per external key.
