<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: an optional Mautic app for customer segments

Mapping for issue #604, written on **30/12/2026**. It says what the core already offers to such an
app and what is missing. **No Mautic was installed, no contact was sent and no app was created.**

Mautic was read at release [7.3.0](https://github.com/mautic/mautic/releases/tag/7.3.0)
(10/12/2026) and in its [developer documentation](https://devdocs.mautic.org/en/5.x/rest_api/contacts.html),
whose published pages are for version 5.x.

## Proposed decisions

They need approval before any code.

| Question | Proposal | Alternatives considered |
|---|---|---|
| Who owns the contact data | LibreFinance owns name and e-mail of customers. Mautic never changes them | Mautic as owner: refused, because it would change invoices |
| When a CRM is also connected | Only one system sends to Mautic. With a CRM, the CRM sends | Both send: refused, because it creates duplicates and conflicts |
| Accepted legal basis | Consent only, in the first version | Legitimate interest (LGPD, art. 7º, IX): needs a written assessment by the user, so it comes later |
| Where permission lives | In the optional app | In the core contact: refused for now, because the core sends no marketing |

Brazilian law: consent must be shown and be specific to a purpose, and can be withdrawn at any time,
free and easily ([LGPD](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709.htm), art. 8º, §§ 4º and 5º).
A lawyer should review the texts and the retention period.

## What the core already offers

| Need of the app | Public contract today | Enough? |
|---|---|---|
| Be off by default, per workspace | `RegisterModulesEvent` and the module flag | yes |
| Check membership and role | `FinanceApi::requireModuleCapability` | yes |
| Own settings screen | `LoadModuleScreensEvent` ([MODULE_SCREENS.md](../MODULE_SCREENS.md)) | yes |
| Record permission on the contact | `RegisterModuleFieldsEvent`, or a table of the app | yes; a table is better, to keep history |
| Know who bought and when | `FinanceApi::documents`, with lines and dates | yes |
| Name, tax ID and state of contacts | `FinanceApi::contactsByIds` | yes |
| **E-mail of the contact** | none | **missing** |
| Follow merged contacts | `ContactsMergedEvent` | yes |
| **Know that a contact was archived or its e-mail changed** | none | **missing**, but a daily comparison covers it |

### Missing pieces

1. **E-mail in a reader for modules.** It would be a new method, not a new field in `contactsByIds`, so that no existing app starts receiving e-mails without asking. This study does not add it: today no other app needs it, and it exposes personal data.
2. **An event for changed or archived contacts.** Not needed in the first version, because the app compares its list once a day.

## What is sent

| Sent | Never sent |
|---|---|
| e-mail | amounts, balances, debts, overdue status |
| first name, if chosen | tax ID, address, phone, bank details |
| one tag per chosen segment | invoice numbers, dates, products by name unless the workspace names the segment |

The segment "bought product X" reveals a purchase. The preview must show this, and the workspace must
confirm each segment.

| Segment | Rule | Risk |
|---|---|---|
| Active customers | a sale issued in the last N months | low |
| No recent purchases | has sales, none in the last N months | low; never says why |
| Buyers of an item | a sale line with the chosen item | reveals a purchase |

A segment based on unpaid invoices must not exist, not even with a neutral name.

## Mautic side

| Action | Mautic 5.x documentation, or 7.3.0 code |
|---|---|
| Create or update | `POST /contacts/new`; `PATCH /contacts/{id}/edit` fails when the contact is gone. `PUT` clears other fields, so never use it |
| Remove a tag | send the tag with a minus sign |
| Stop sending | `POST /contacts/{id}/dnc/email/add` |
| Undo it | `POST /contacts/{id}/dnc/email/remove`. **The app must never call it** |
| Hear an unsubscribe | webhook `mautic.lead_channel_subscription_changed` |
| Trust the webhook | header `Webhook-Signature`: HMAC-SHA256 of the body with the shared secret, in base64 |
| Sign in | OAuth2 is recommended over basic authentication |

The webhook is only a hint. After a valid one, the app reads the contact again in Mautic. It also
compares all contacts once a day, because webhooks can be lost.

## Rules the app must follow

1. A contact without a recorded permission is never sent. A refusal always wins over an older permission.
2. An unsubscribe in Mautic writes "refused" in the app, with date and source. Only a new consent from the person changes it.
3. The app stores the Mautic ID of each contact and searches by e-mail before creating. A retry after a lost answer finds the first contact.
4. Contacts wait in a queue. When Mautic is down, the queue waits and LibreFinance is not affected.
5. The first synchronization needs a preview, with the number of people, the fields and the segments.

| Event | Effect in Mautic |
|---|---|
| Permission removed | do-not-contact added, tags removed |
| Contact deleted or person asks for erasure | the Mautic contact is deleted, if the app created it |
| Contact merged | the refused permission wins, one Mautic contact remains |
| Integration turned off | nothing more is sent; the workspace chooses to keep or remove the tags |

Credentials follow the pattern of bank connectors: a file on the server, and only a reference in the app.

## Tests the app needs

With a disposable Mautic and synthetic contacts: no permission, refusal, repeated synchronization,
lost answer, invalid signature, Mautic down, merge, deletion, and another workspace trying to read or
start the synchronization. One test must search every sent request for amounts and tax IDs.

## Open questions

- [ ] Approve or change the four decisions above.
- [ ] Who asks for the consent, and with which text? A form in the customer portal would be a separate request.
- [ ] Which Mautic versions to support. The documentation read is older than the current release.
- [ ] Approve the new repository for the app, and the core method for the e-mail.
- [ ] Is there a real user for this? Without one, the recommendation is to wait.
