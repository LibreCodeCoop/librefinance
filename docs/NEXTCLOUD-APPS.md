<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Records in other Nextcloud apps

A record is an invoice, a bill, a payable or a receivable. This page has the access rules for every integration that takes a record to another Nextcloud app, and how each one works. LibreFinance works fully without any of these apps.

## Access rules

1. A link has only numbers: the workspace and the record. It gives no access. LibreFinance checks the access of the person each time the link is opened.
2. What goes to another app has no amounts and no names of people or companies. The number of the document may go, and only to people that LibreFinance checked at that moment.
3. The other app has its own list of people. Leaving the workspace does not remove anybody from it, because Nextcloud has no public interface for that. The screen says so before the person confirms.
4. Nothing done in another app changes a financial record.
5. An unknown record, a record of another workspace and a record without access give the same answer.

## Links

"Link and conversations", in the details of an invoice, payable or receivable, has "Copy link". The link opens the record.

In Talk and in other apps that show previews, a person with access sees the number, the status and the due date. Everybody else sees only the address. The access and the record are read on every view, so the preview changes as soon as the person loses access or the record changes. Guests and public pages have no preview.

## Talk

**Start.** Choose the members of the workspace who take part and confirm. Each one must have access to the record at that moment. The name of the conversation is the type and the number of the document. The public interface of Nextcloud creates a private conversation in which everybody is a moderator, and it cannot add a message: copy the link and paste it in the conversation. The list of people has direct members of the workspace. People with access only through a group are not in it, and can be added in Talk.

**Afterwards.** The people chosen at the start see the conversation in the record. Whoever started it can remove the link, and the conversation stays in Talk.

**Loss of access.** The person stops seeing the record, its conversations and the previews. In Talk the person stays in the conversation, with its name and the messages already there. A moderator has to remove the person in Talk.

**Automatic messages.** LibreFinance does not post to Talk. This was evaluated: `OCP\Talk\IBroker` (Nextcloud 35.0.4, read on 2026-12-29) can create and delete a conversation, and has no way to post. Talk has a Flow action that writes to a conversation, so financial events for Nextcloud Flow are the supported way, off by default and without amounts or names.
