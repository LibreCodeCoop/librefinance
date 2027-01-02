<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: event results from librecode-cashless in LibreFinance

First part of issue #618, written on **30/12/2026**. It chooses how to read the data and
calculates one synthetic event by hand. **No cashless system was run, nothing was imported and no
accountant has reviewed the treatment.**

[librecode-cashless](https://github.com/LibreCodeCoop/librecode-cashless) pins StuStaPay at revision
[`2096ab5a`](https://github.com/stustapay/stustapay/tree/2096ab5ad06b6dee9e2890f30fd5caec149b8318)
(11/10/2026). Everything below about StuStaPay was read in the code of that revision.

## Recommendation

Continue, with a small converter outside both systems. It reads StuStaPay through its
administration API, adds up one closed event and writes one closing in the format of #614. Decide on
a separate app only after two real events. Do not read or write the database of either system directly.

## Data available

| Needed | In StuStaPay | Note |
|---|---|---|
| Sales | orders of type `sale` | with stall (till and node), product, tax rate and payment method |
| Cancelled sales | orders of type `cancel_sale`, pointing to the sale | only sales paid with a wristband can be cancelled |
| Top-ups | orders of type `top_up` | `cash`, `sumup` (card at the stand) or `sumup_online` |
| Refunds | orders of type `pay_out` | bank refunds run in batches (payout runs) |
| Balances left | total balance of customer accounts | from the money overview; only the total is needed |
| Cash differences | orders of type `money_transfer_imbalance` | shortage or excess found at the end of a shift |
| Card fees | **not found** | the revenue report uses a rate given by hand, not the real fee |
| Tickets and donations | `ticket` orders, `donation_exit` account | out of the first test, but must be refused, not ignored |

Two cautions:

- The API models carry amounts as decimal numbers, not whole cents. The converter must turn each amount into cents and refuse anything with more than two decimals.
- The day can end after midnight. The daily report already takes the hour at which the day ends, and the converter needs the same setting.

## Ways to read it

| | Administration API | Read-only query on a copy | Existing reports |
|---|---|---|---|
| What it gives | orders, payment totals and the money overview | everything | PDF for people |
| Breaks when StuStaPay changes | sometimes | often, tables are internal | often |
| Load on the running event | small, and only after closing | none | small |
| Personal data | orders can carry customer identifiers, so they must be dropped | full access to everything | little |
| Verdict | **chosen** | only to check the totals once | not for import |

`GET /money-overview` gives the control total: the balance customers still have. The user needs
rights to manage the event, so use an account made for this and disable it afterwards.

## Accounting proposal

A top-up is money the organizer owes to the participant. It is not revenue.

| Event | Debit | Credit |
|---|---|---|
| Top-up in cash | Cash of the event (to deposit) | Balances owed to participants |
| Top-up by card | Card sales to receive | Balances owed to participants |
| Sale | Balances owed to participants | Sales revenue |
| Cancelled sale | Sales revenue | Balances owed to participants |
| Refund in cash | Balances owed to participants | Cash of the event (to deposit) |
| Card fee | Card fees | Card sales to receive |
| Cash shortage | Cash differences | Cash of the event (to deposit) |

"Cash of the event" and "Card sales to receive" are ordinary asset accounts, not bank accounts. The
core refuses bank accounts in journals posted by a module, and that is right: the bank balance
changes only when the deposit reaches the statement.

## Reference event (synthetic)

One stall, ten wristbands. The card fee of R$ 2.50 is an invented amount.

| Participant | Top-up | Sales kept | Refund | Left | What it covers |
|---|---:|---:|---:|---:|---|
| 1 | 80.00 cash | 65.00 (22.00 + 18.00 + 25.00) | 15.00 | 0.00 | main case of the issue |
| 2 | 50.00 cash | 20.00 | 0.00 | 30.00 | balance never claimed |
| 3 | 40.00 cash | 25.00, and 12.00 sold and cancelled | 15.00 | 0.00 | cancelled sale |
| 4 | 100.00 card | 60.00 | 40.00 | 0.00 | card with a fee |
| 5 | 30.00 cash | 18.00 | 12.00 | 0.00 | lost wristband, replaced; same account |
| 6 to 10 | 20.00 cash each | 20.00 each | 0.00 | 0.00 | common case |
| **Total** | **400.00** | **288.00** | **82.00** | **30.00** | 288.00 + 82.00 + 30.00 = 400.00 |

Expected ledger after the event:

| Account | Balance |
|---|---:|
| Cash of the event (300.00 in, 82.00 out) | 218.00 debit |
| Card sales to receive (100.00 less 2.50) | 97.50 debit |
| Card fees | 2.50 debit |
| Balances owed to participants | 30.00 credit |
| Sales revenue | 288.00 credit |
| Debits and credits | 318.00 = 318.00 |

Participant 1 ends with R$ 65.00 of revenue and nothing to return. A synthetic statement with
deposits of R$ 218.00 and R$ 97.50 leaves both asset accounts at zero.

## What the converter must refuse

- An event that is still open, or whose totals do not match: top-ups = sales + refunds + balances left.
- Any order type it does not know.
- Amounts with more than two decimals, or a currency other than the one of the workspace.

It writes **totals per stall, day and payment method**. It never writes a wristband number, account
number, name, e-mail or bank account.

## Repeating and correcting

The core already has what a future app needs, in [MODULES.md](../MODULES.md):

- `postModuleJournals` with one key per event and stall. The same data again changes nothing, and different data with the same key is refused.
- `voidModuleJournals` reverses the first version. The correction uses a new key. Both stay visible.

No table is shared, and the converter runs after closing. A stopped LibreFinance does not affect the event.

## What the closing format of #614 needs for this case

1. **Money received that is not revenue** (top-ups), apart from sales.
2. **Refunds of balance**, apart from refunds of a sale.
3. **Balance still owed** at closing, as a control total.
4. **Card fee "unknown"**, different from zero, to be filled in from the card statement.
5. **Cash shortage or excess**.
6. The hour at which the business day ends.

## Decisions for people

| Question | Options | Suggestion |
|---|---|---|
| Balances nobody claims | keep owing; return by Pix; become revenue after a deadline | keep owing until a lawyer and an accountant define the deadline and the notice to participants |
| Stalls of different organizations | one closing per organization; one closing and a payable to each stall | one workspace per organizer, and a payable to each stall |
| Separate app or not | converter; optional app | converter first |

## Effort

Estimates by the author, not measured: 1 to 2 weeks for the converter and its tests, after #614 is
ready, and 1 week for a rehearsal with the real wristbands.

## Not done yet

- [ ] Run the scenario on StuStaPay, export it and compare it with the table above.
- [ ] Import it twice, then import a correction, in LibreFinance.
- [ ] Check with an accountant the treatment, the moment of the revenue, and the taxes on sales.
- [ ] Find the real card fee and the deposit date for the card provider used in Brazil.
- [ ] Decide what happens to balances nobody claims.
