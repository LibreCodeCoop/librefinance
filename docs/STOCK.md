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

Stock changes quantities only, unless the workspace turns on the
[stock value](#value-and-cost-of-goods-sold). It never creates a bill, a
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

## Value and cost of goods sold

**Waiting for the review of an accountant.** The method, the accounts and the
rounding below are a proposal (#611). Until then, use it only for evaluation.

*Stock value* is off by default. A manager turns it on by choosing five
different accounts, which cannot be changed after the first entry:

| Account | Class | Receives |
| --- | --- | --- |
| Stock | Asset | The value of what is on hand |
| Purchases | Expense or liability | Where the **bills** of these goods and of their freight are recorded. Stock in takes the cost out of it, so a purchase is not an expense until it is sold |
| Cost of goods sold | Expense | The cost of what was sold, less customer returns |
| Adjustments | Expense | Losses, own use, counts, corrections and rounding |
| Existing stock | Equity | The value of the stock that existed before |

### Method

The method is the moving weighted average. What is kept is the total value of
the units on hand; the average is not rounded or stored. Units that leave take
their share of that total (value x units / units on hand), rounded half up to the
cent. The last units take what is left, so zero units are always worth zero.

| Movement | Value | Debit | Credit |
| --- | --- | --- | --- |
| Purchase, production, other stock in | The cost typed, with freight and other costs | Stock | Purchases |
| Sale | Average | Cost of goods sold | Stock |
| Customer return | Average, or the last known cost with no units on hand | Stock | Cost of goods sold |
| Return to supplier | Average | Purchases | Stock |
| Own use, other stock out, loss, count | Average | Adjustments | Stock |
| Found, count | Average, or the last known cost | Stock | Adjustments |
| Opening quantity, first value | The amount typed | Stock | Existing stock |
| Correction of stock in | Leaves at the average; the counterpart gets its own cost back | Counterpart, and Adjustments for the difference | Stock |
| Correction of stock out | Comes back at the value it left with | Stock | Counterpart |

### Rules

- Each movement posts its journal in the same transaction. If the journal is
  refused, the movement is too. So the sum of the values always equals what the
  stock posted to its account.
- The report shows the balance of the account beside the stock value. A
  difference means that something else was posted to that account.
- Values follow the order in which movements are recorded, not their dates. A
  late movement is valued with the average of the moment it is recorded and never
  changes an earlier entry. If its day is in a closed period, it is refused: record
  it on an open day and say so in the note.
- A stock journal cannot be reversed alone. Correct the movement instead.
- Balances cannot be negative while the value is on, because units that are not
  there have no cost.
- A product that already had stock needs its first value before its next movement.
- The margin compares the amounts typed on sales and returns with their cost. If a
  sale has no amount, the margin of that product is shown as unknown. Invoices are
  not read: their lines are not linked to stock.

### Example

Amounts calculated by hand; the integration suite `stock-value` checks each one.

| Step | Units | Value of the movement | Units on hand | Stock value |
| --- | ---: | ---: | ---: | ---: |
| Purchase, 100.00 | +10 | +100.00 | 10 | 100.00 |
| Purchase, 120.00 and 10.00 of freight | +10 | +130.00 | 20 | 230.00 |
| Sale: 4 x 11.50 | -4 | -46.00 | 16 | 184.00 |
| Customer return: 1 x 11.50 | +1 | +11.50 | 17 | 195.50 |
| Loss: 1 x 11.50 | -1 | -11.50 | 16 | 184.00 |
| Return to supplier: 1 x 11.50 | -1 | -11.50 | 15 | 172.50 |
| Free sample | +5 | 0.00 | 20 | 172.50 |
| Sale: 172.50 / 20 = 8.625, rounded | -1 | -8.63 | 19 | 163.87 |
| Correction of the second purchase: 163.87 x 10 / 19. Purchases gets 130.00 back and Adjustments the other 43.75 | -10 | -86.25 | 9 | 77.62 |
| Correction of the first sale | +4 | +46.00 | 13 | 123.62 |
| Sale of all units | -13 | -123.62 | 0 | 0.00 |

### For the accountant to confirm

- The accounts above, in particular the use of a purchases account between the
  bill and the stock.
- That customer and supplier returns use the current average, not the cost of the
  original movement.
- That the difference of a corrected purchase goes to Adjustments.
- Rounding half up at each movement, and which taxes belong to the cost. The app
  uses the amount typed and calculates no recoverable tax.

## Not in this stage

Other costing methods, tax credits, freight that arrives after its goods (a
manager can set the value, against Adjustments), several warehouses, lots, serial
numbers, expiry, reservations, and movements created by invoices.
