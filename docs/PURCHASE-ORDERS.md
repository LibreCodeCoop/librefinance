<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Purchase orders

A purchase order (#628) records what a team decided to buy before spending, and
then compares it with what arrived and what was billed. It belongs to the
invoicing feature (`librefinance_invoicing`).

## Using it

1. In **Purchase orders**, write the supplier, the lines and, if known, the
   expected day. The order is a draft.
2. Request the approval. Someone who may approve it approves, or refuses with a
   note.
3. Record what arrived, at once or in parts.
4. Create the draft bill from the order. Review and issue it in *Invoices*: only
   then does it become a payable.
5. Close the order when nothing else is expected.

## Rules

- **No accounting.** Orders and receipts create no journal, payable or payment. The
  bill made from an order is an ordinary draft.
- **Who may approve.** An owner approves any order. An operator approves up to a
  limit, zero until an owner sets one. A manager has no limit until an owner sets
  one. Only an owner changes these rules.
- **Another person.** A workspace can require that whoever requested an order, or
  changed it last, is not the one who approves it.
- **Changes.** Changing an order that is approved, or waiting, makes it a draft that
  needs a new approval. The history keeps who did what, and the content of the
  order when it was created, changed and approved.
- **Beyond the order.** More units than ordered, or a higher price on the bill, is
  refused. A manager can accept it with a note, and the receipt or bill is marked.
- **Mistakes.** A receipt is undone by an opposite one; both stay. What arrived or
  was billed cannot be removed or reduced in the order.
- **One bill for each request.** Repeating a request returns the bill it made. Its
  units count as billed, so another request cannot bill them again. Cancelling the
  bill, or removing the draft, gives them back.
- **Differences.** The order shows, for each line, what was ordered, received and
  billed, and marks a bill that was changed after it was made.

Quantities are whole units, like the ones of invoices. Taxes are added to the draft
bill, not to the order.

## Stock

Stock control (#601) does not read receipts yet. Each receipt line keeps its order
line, and through it the catalog item, the quantity and the day. That is what a
later change needs to propose a stock entry. `lfp_take_lines.id` never changes and
is a safe key for it.

## Not included

Requests for quotation, automatic replenishment, payment, and importing electronic
invoices.
