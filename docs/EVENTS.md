<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Events for Nextcloud Flow and webhooks

LibreFinance tells Nextcloud when something happened in a workspace. Rules of Nextcloud Flow, webhooks and other apps can react. An event says what happened and where to look. It never has amounts, names, document numbers or files.

## Turn events on

A manager of the workspace opens Settings, Features, Automation events, and turns on each event. Everything is off by default. What happened before an event was turned on is never published. Turning an event off has effect at once.

Rules and webhooks that the Nextcloud administrator creates receive the events of every workspace that turned them on, even when the administrator has no access to that workspace. A personal Flow rule receives only events of workspaces that its owner can open at that moment.

## Catalog, version 1

All classes are in `OCA\LibreFinance\PublicAPI\Events`.

| Type | Class | When | `recordType` |
| --- | --- | --- | --- |
| `invoice.issued` | `InvoiceIssuedEvent` | A sales invoice or bill was issued | `invoice`, `bill` |
| `invoice.cancelled` | `InvoiceCancelledEvent` | A sales invoice or bill was cancelled | `invoice`, `bill` |
| `payment.recorded` | `PaymentRecordedEvent` | A payment was recorded. No bank was instructed | `invoice`, `bill`, `payable`, `receivable` |
| `payment.reversed` | `PaymentReversedEvent` | The payment of an invoice or bill was reversed or unlinked | `invoice`, `bill` |
| `item.overdue` | `ItemOverdueEvent` | A payable or receivable with an open amount passed its due date | `payable`, `receivable` |
| `import.completed` | `ImportCompletedEvent` | An import ended | `import` |

Every event has these fields:

| Field | Meaning |
| --- | --- |
| `eventId` | The same for the same fact. Use it to ignore a repetition |
| `type`, `version` | Name in the catalog, and version of these fields. New fields may appear without a new version |
| `workspaceId` | Workspace number, the `spaceId` in the address of the screens |
| `recordType`, `recordId` | The record. `recordId` is `0` for an import |
| `categoryId` | Category of an invoice or bill, or `null` |
| `occurredAt` | Unix time at which the fact was saved |
| `url` | The screen of the workspace. It checks access when opened |

## Order and delivery

- Events are read from the audit history by a background job, at least one minute after the fact was saved. The history is written in the same transaction as the change, so an operation that failed has no event. A slow or broken rule cannot delay or undo a financial operation. Delivery time depends on the background jobs of Nextcloud: use cron.
- Within a workspace, facts about invoices and bills are in the order in which they were saved, and so are facts about payables and receivables. There is no order between the two groups. `occurredAt` has the time.
- LibreFinance offers each event to Nextcloud at most once. If the server stops at that moment, the event can be lost, so do not use events as an accounting record. Nextcloud then has its own delivery rules for webhooks.
- An import is one event, however many records it has. Imports that end close together can be one event. The invoices and transactions inside it are not announced one by one.
- An item is announced as overdue once, on the day after its due date in the time zone of the workspace. An item recorded when it was already late is not announced.
- An archived workspace publishes nothing. Its events are published if it is restored.

## Example: message in a Talk conversation

1. Turn on `invoice.issued` in the workspace and note the workspace number shown there.
2. In your personal settings, open Flow and add the action "Write to conversation" of Talk.
3. Choose "Financial record" and "Invoice issued", then the condition "Financial workspace" "is" and the number.
4. Choose the conversation. The message has the text "LibreFinance: Invoice issued" and the link.

Everybody in the conversation sees that message. The link opens only for members of the workspace.

## Example: an external automation service

The administrator enables the Webhook Listeners app of Nextcloud and registers the address that the service gives for incoming webhooks (n8n calls it a Webhook node):

```bash
curl -u admin:APP_PASSWORD -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
  -X POST https://cloud.example.org/ocs/v2.php/apps/webhook_listeners/api/v1/webhooks \
  -d '{"httpMethod": "POST", "uri": "https://automation.example.org/webhook/finance",
       "event": "OCA\\LibreFinance\\PublicAPI\\Events\\InvoiceIssuedEvent",
       "eventFilter": {"event.workspaceId": 12},
       "authMethod": "header", "authData": {"Authorization": "Bearer A_SECRET_OF_THE_SERVICE"}}'
```

The body that arrives has the fields above in `event`. `event.class` is the name of the class, added by Nextcloud. `user` is `null`, because the event comes from a background job:

```json
{"event": {"class": "OCA\\LibreFinance\\PublicAPI\\Events\\InvoiceIssuedEvent", "eventId": "lfi_audit-841", "type": "invoice.issued", "version": 1, "workspaceId": 12,
  "recordType": "invoice", "recordId": 310, "categoryId": null, "occurredAt": 1798581600,
  "url": "https://cloud.example.org/apps/librefinance/?view=documents&spaceId=12"},
 "user": null, "time": 1798581720}
```

Slack expects its own message format in an incoming webhook (`{"text": "..."}`), so a direct call from Nextcloud does not work. Receive the event in an automation service, build the text there, and post it to Slack. The people who read that channel do not need access to the workspace to read the text: do not add financial data to it without need.
