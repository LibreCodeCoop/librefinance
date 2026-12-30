<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Sales invoices in USD and EUR

For workspaces that keep their books in BRL. The invoice is stored in BRL like any other, so reports add only BRL. Beside it, LibreFinance keeps the items and total in the currency of the customer, and the rate with its date and source.

**The accounting choices below are proposals. Nobody with accounting knowledge has reviewed them yet.** Review them before using this with real invoices.

## Proposed decisions

| Question | Proposal |
| --- | --- |
| Rate at issue | A rate recorded in the workspace, dated up to the issue date, chosen by whoever writes the draft. Only managers record rates. |
| Changing it | Only while the invoice is a draft. The invoice keeps a copy, so a rate recorded later has no effect. |
| Rate at payment | None is chosen: it follows from the BRL received plus the bank fee. |
| Accounts | A manager chooses one revenue account for gains and two expense accounts, for losses and for bank fees. |
| Accrual basis | The receivable and revenue are recognized at the issue rate. A payment clears the receivable at that same rate. |
| Cash basis | Revenue is posted at the payment, also at the issue rate. The difference goes to gains or losses. |

On cash basis, another reading is to post everything received as revenue, without a separate gain or loss. The total result is the same, but revenue is not.

## Rounding

The total is converted once and rounded to the cent, half away from zero. Each item gets the difference between two running totals, so the items add up to the total. A payment settles its share of what is still open, and the last one settles the rest.

## Examples calculated by hand

USD 1,000.00 at 5.25 is BRL 5,250.00.

| Payment | Bank | Fee | Settled | Difference |
| --- | ---: | ---: | ---: | ---: |
| USD 400.00 | 2,140.00 | 10.00 | 2,100.00 | gain of 50.00 |
| USD 600.00 | 3,050.00 | 15.00 | 3,150.00 | loss of 85.00 |
| Total | 5,190.00 | 25.00 | 5,250.00 | loss of 35.00 |

EUR 100.01 at 5.4321 is 543.264321, so BRL 543.26. Payments of EUR 33.33, 33.33 and 33.35 settle 181.05, 181.05 and 181.16.

## Limits

- Items have no taxes or discounts.
- Purchases, bank accounts in another currency, automatic rates and revaluation at the end of a period are not included.
- Receivables and reports show BRL only. The invoice list and details show both currencies.
- Payments are recorded in the invoice. Linking an existing movement and charging by Pix or boleto are refused.
