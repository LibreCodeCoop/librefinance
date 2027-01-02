<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: a restaurant point of sale connected to LibreFinance

Desk study for issue #617. All pages were read on **30/12/2026**. **Nothing was installed, no
restaurant was interviewed and no tax professional has reviewed this text.** "Says" means the
project states it; it was not tested.

## Recommendation

**Integrate, do not build.** LibreFinance should receive the daily closing of whatever system the
restaurant uses, in the format of issue #614. Do not adopt or recommend a product before the test
shift below. If the interviews show that restaurants already have a system they will keep, stop there.

The main reason is NFC-e. No option below was found to issue it, and without it a restaurant cannot
use the system as its only point of sale. [The NF-e and NFC-e study](https://github.com/LibreCodeCoop/librefinance/issues/619) covers that cost.

## What a restaurant needs

This list comes from the issue, and the interviews must confirm or change it.

| Need | Why it is hard |
|---|---|
| Tables and tabs, moving between them | several people change the same bill at once |
| Orders to the kitchen, with item options | must arrive once, even on a bad network |
| Split bills and service charge | cents must add up |
| Delivery and platforms | each platform has its own rules and fees |
| Cash opening and closing | differences must be recorded, not hidden |
| Work without internet | the most important one: service cannot stop |

## Free-software options

| | Odoo 19 (community code) | URY with ERPNext | OrderRestro | FloCafe | TastyIgniter |
|---|---|---|---|---|---|
| License | LGPL-3 for the community code, to confirm per module | AGPL-3.0 | AGPL-3.0 | MIT | MIT |
| Last release | rolling, 19.0 branch | v3.0.0-beta.2, 19/10/2026 | v1.58.3, 24/12/2026 | 3.22.12, 26/12/2026 | v4.6.6, 29/12/2026 |
| Age of the repository | mature | 451 stars | since August 2026 | since May 2026 | 4,005 stars |
| Tables and split bill | module says split bill and kitchen printing | says tables; split bill not found | says tables | tables not confirmed | reservations and online orders |
| Kitchen | printing; the display is not in the community code | says display and printing | says display and printing | says display and printing | not checked |
| Works without internet | not confirmed | says offline mode | says yes, on a local server | says yes, data stays on the computer | not found |
| Brazilian Portuguese | `pt_BR` file exists in the restaurant module | no translation folder found | not confirmed | says Portuguese; variant not confirmed | not checked |
| Brazilian tax documents | not in the community code read; community modules exist elsewhere, not checked with the point of sale | not found | not found | not found | not found |
| Runs on | Python and PostgreSQL | Python and MariaDB | containers on a local server | desktop app with SQLite | PHP |

Sources: [Odoo restaurant module](https://github.com/odoo/odoo/tree/19.0/addons/pos_restaurant) and its
[documentation](https://www.odoo.com/documentation/19.0/applications/sales/point_of_sale/restaurant.html),
[URY](https://github.com/ury-erp/ury), [OrderRestro](https://github.com/Raktim94/orderrestro),
[FloCafe](https://github.com/FreeOpenSourcePOS/FloCafe), [TastyIgniter](https://github.com/tastyigniter/TastyIgniter).

Also read and left out: [NexoPOS](https://github.com/Blair2004/NexoPOS) (GPL-3.0; tables and kitchen
come in a separate marketplace module) and [POS System](https://github.com/evan361425/flutter-pos-system)
(Apache-2.0; Android, no tables found).

**Proposed for the test shift:** Odoo, as the most established and already translated, and FloCafe or
OrderRestro, as offline-first systems. The last two are less than a year old, so their future is a real risk.

## Rules in Brazil

| Topic | What was found | Source |
|---|---|---|
| CBS and IBS | Restaurants and snack bars have their own regime, with rates 40% lower. It does not cover alcoholic drinks or products resold without preparation | [LC 214/2025](https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214.htm), art. 273 and 275 |
| Tips | Out of the CBS and IBS base when passed on in full to employees, except legal deductions, and up to 15% of the bill | LC 214/2025, art. 274 |
| Delivery platforms | The amount the platform keeps is out of the CBS and IBS base | LC 214/2025, art. 274 |
| Customer credit | A company that buys the meal cannot take the CBS and IBS credit | LC 214/2025, art. 276 |
| NFC-e | Issued per sale. Offline documents are sent by the next business day | [Ajuste SINIEF 19/16](https://www.confaz.fazenda.gov.br/legislacao/ajustes/2016/AJ_019_16), clause 11 |
| Card payment linked to the document | Depends on the state. Ceará has a schedule by activity and revenue | [Instrução Normativa 87/2025](https://sefazlegis.sefaz.ce.gov.br/api/openFile?id=fb3405db-006a-48dd-ba9d-a051c99b8d52), seen only in search results |

So the closing must keep **food, alcoholic drinks and resold products apart**, and show tips and
platform fees on their own lines. One total per day is not enough for the accountant.

## How it would connect

```
point of sale  ->  daily closing (#614)  ->  preview  ->  ledger entry
```

- The point of sale never writes to the tables of LibreFinance. It sends a file or calls the documented API.
- If LibreFinance is down, sales go on and the closing waits.
- The same closing sent twice creates one entry. A correction creates a visible adjustment.
- An adapter for one product is a separate optional app.

What a restaurant adds to the format of #614: tips owed to staff, sales by tax group, cancelled
items, and a business day that ends after midnight.

## Three paths

| | Integrate | Adopt and support one | Build |
|---|---|---|---|
| Work, estimated by the author without measurement | 2 to 4 weeks for one adapter, after #614 | 2 to 4 months for translation, taxes and training, plus NFC-e | 12 months or more, plus NFC-e |
| Yearly upkeep | small, per adapter | support during opening hours, including nights and weekends | a dedicated team |
| Main risk | the other system has no export | the project stops or changes direction | restaurants stop when we fail |
| Certification | none for us | NFC-e, and card terminals if integrated | the same |

## Plan for the test shift

Synthetic data, same steps on both systems. Write down the time, the clicks and any difference in cents.

1. Open the cash with R$ 100.00.
2. Table 1: two dishes at R$ 35.90, one with an option of R$ 4.00, and two drinks at R$ 8.50. Expected: R$ 92.80.
3. Remove one drink before it is served: R$ 84.30. Add 10% service: R$ 8.43. Total R$ 92.73.
4. Split into three: R$ 30.91 each. Pay one in cash, one by card and one by Pix.
5. Table 2: order, send to the kitchen, cancel everything, and check that the kitchen sees it.
6. Turn off the internet, then the local network. Make one sale each time.
7. Turn both back on. Check for lost or repeated orders.
8. Close the day. Expected cash: R$ 130.91 plus the cash sales of step 6.
9. Export the closing and convert it by hand to the format of #614.

## Interview guide

At least two restaurants of different sizes. Record no names, prices or customer data.

1. Tell me about yesterday, from opening to closing.
2. What happens when the internet or the system stops?
3. What do you do by hand after closing? How long does it take?
4. How do tips reach the staff?
5. Which reports does your accountant ask for, and how do you send them?
6. What would make you change your system? What would stop you?
7. How much do you spend per month on systems and terminals? A range is enough.

## Not done, and open questions

- [ ] Interviews with at least two restaurants.
- [ ] The test shift on two systems, including the connection failure.
- [ ] Review of the tax table by an accountant, for the state of the restaurant.
- [ ] Printers, card terminals and delivery platforms: no device or contract was checked.
- [ ] Import of one closing, which waits for #614.
- [ ] Who would answer a restaurant on a Saturday night? Adopting or building needs an answer.
