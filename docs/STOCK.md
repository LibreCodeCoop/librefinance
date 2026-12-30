<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Stock control

Basic stock control (#601), the first stage of the inventory epic (#63): how
many units of each product a workspace has, and why the number changed.

## Using it

1. A manager turns on **Stock control** in *Installed features*. It is off in
   every workspace until then, and nothing else changes.
2. In **Stock**, *Track a product* chooses a product of the catalog, its decimal
   places and an optional minimum. Services never have stock.
3. The first movement can be the opening quantity. After that, record stock in
   and out with a quantity, a date, a reason and an optional note.
4. A wrong movement is corrected in its history: a new movement of the opposite
   quantity is linked to it, and both stay.
5. *Only below the minimum* lists what needs attention. The search finds a
   product by name, code or barcode, so a barcode reader that types works.

Stock changes quantities only. It never creates an accounting entry, a bill, a
receivable or a payment, and an invoice never moves stock by itself.

## Decisions

These are proposed by this first stage and are what the later stages build on.

| Question | Decision | Why |
| --- | --- | --- |
| Where it lives | A built-in optional module, `librefinance_stock`, off by default, with its own tables (`lfs_*`). It reads the catalog tables of the core. | Banking, invoicing and reports are built-in modules too. A separate app would need a public contract for the catalog and for ledger posting before the first unit could be counted. |
| Barcode | A field of the catalog item, independent of the module. | It identifies the product, not its stock. |
| Negative stock | Refused by default. A manager can allow it for the workspace; the balance is then marked as negative. | Refusing is the safe default; some shops sell before typing the purchase. |
| Roles | Everyone in the workspace sees stock (`stock.read`). Operators record stock in and out and correct them (`stock.record`). Managers make adjustments, set opening quantities, choose the products and change the settings (`stock.manage`). | An adjustment changes a number without goods moving. |
| Decimal places | Chosen for each product, from 0 to 3; 0 by default. They can be reduced only if no recorded quantity needs them. | A unit code does not say how a business counts. Three places cover grams of a kilogram. |

## Rules

- Quantities are integers of a thousandth of a unit, never floating point.
- The balance is the sum of the movements. It is not stored, so the two cannot
  disagree.
- Movements have no update or delete, in the API or in the service.
- Each movement is recorded under a lock of its product, so simultaneous ones
  are checked against the real balance.
- Each request carries a key. Repeating it returns the first movement; using it
  for another one is refused.
- The balance is checked as it is now. A movement dated in the past is accepted
  even if the balance of that day would have been negative.
- A product that tracks stock cannot become a service. Turning tracking or the
  module off keeps the history.

## Counting

*Stock counts* compares what is on the shelf with the recorded balances (#648).

1. Start a count of some products or of all of them. It can hide the balances
   while counting, and can ask for a second count of what differs.
2. Type or scan a product and its quantity. Each entry is saved at once, so an
   interrupted count continues later, on any device.
3. Finish the counting. A manager then reviews the differences and approves them
   with a reason, goes back to counting, or cancels.

- Each entry is compared with the balance of the moment it is typed. Approving
  adds the **difference**; it does not set the balance. If 8 are counted where 10
  were recorded and 3 are sold before the approval, the result is 5.
- Stock that leaves the shelf before it is counted must be recorded before the
  product is counted. The review shows which products moved after their count.
- A product nobody counted keeps its balance. It is listed as not counted, and a
  count of all products is approved only after confirming that.
- The approval creates one adjustment for each difference, all of them or none.
- Hiding the balances applies to the count. The product list still shows them to
  who can see stock.

## Not in this stage

Cost and value of the stock, ledger postings, several warehouses, lots, serial
numbers, expiry, reservations, and movements created by invoices.
