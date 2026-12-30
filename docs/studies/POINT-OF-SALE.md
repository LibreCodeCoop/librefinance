<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Test plan: a local point of sale with scanner and card terminal

Software part and test plan for issue #596, written on **30/12/2026**. **No device was used, no
provider account was created and no payment was sent.** Provider facts were read in their documentation that day.

## Provisional recommendation

Continue, with a **separate optional app** for the counter screen and one provider first. The core
already does the accounting. Start the tests with the **cloud API of Mercado Pago Point**, because
its documentation offers a virtual terminal, so most tests need no device. The final choice waits for
the tests below, and for the fees of each contract.

## What works today

| Need | State |
|---|---|
| Find an item by a scanned code | In the stock control PR: optional barcode, unique per workspace, exact search. Not in `main` yet |
| Unknown code | the search returns nothing, and the counter screen must say so |
| Repeated code | refused when the item is saved, so a scan never finds two items |
| Total of the sale | calculated by the server, in cents |
| Repeated sale or payment | refused, or answered as already recorded |
| Fee and deposit | ordinary entries |

A USB scanner in keyboard mode types the digits and usually ends with Enter, so it needs no driver.
Whether each model sends Enter, and keeps the zeros on the left, must be checked with the device.

## The sale in the ledger, proven

[counter-sale.php](../../tests/integration/domains/counter-sale.php) runs a sale of R$ 100.00 with an
invented fee of R$ 2.99 through the public API, with a simulated terminal:

| Moment | Debit | Credit | Amount |
|---|---|---|---:|
| Terminal approves | Card sales to receive | Sales revenue | 100.00 |
| Provider charges | Card fees | Card sales to receive | 2.99 |
| Deposit arrives | Bank | Card sales to receive | 97.01 |

"Card sales to receive" ends at zero. It is created as a settlement account of bank type, because a
sale can only be settled into one. The expected deposit date is **not** recorded today: it needs a
field in the future app.

## Ways to reach the terminal

| | Cloud API | Local service | App on the terminal |
|---|---|---|---|
| How | server calls the provider, which wakes the terminal | a program on the counter computer talks to the terminal | the sale itself runs on the terminal |
| Local network only | no: needs the internet | depends on the provider | no: approval also needs a network |
| Installed at the shop | nothing | a program to install and update | an app to publish at the provider |
| Fits a Nextcloud app | yes | partly | no, it is an Android project |
| Secrets | on the server | on each computer | on each terminal |
| Verdict | **first** | only if the internet is the main problem | not now |

| Provider | Found in its documentation |
|---|---|
| [Mercado Pago Point](https://www.mercadopago.com.br/developers/pt/docs/mp-point/payment-processing) | cloud API; mandatory `X-Idempotency-Key`; unique `external_reference` up to 64 characters, without personal data; order expires after 15 minutes by default; `409` when the terminal already has an order; [virtual terminal and simulated states](https://www.mercadopago.com.br/developers/pt/docs/mp-point/integration-test) |
| [Cielo Smart](https://developercielo.github.io/manual/cielo-lio) | remote integration by REST with sandbox, and apps on an Android terminal with an emulator; this manual says it stopped being updated on 24/06/2026, so read the new site before starting |
| [Stripe Terminal](https://docs.stripe.com/terminal/payments/setup-integration) | server-driven API and simulated reader; the page says it does not collect payments while offline. **Availability in Brazil was not confirmed** |

A test account cannot take real payments on a physical Mercado Pago terminal, so the last step needs
a production account and a small real sale that is refunded. That is a decision for the owner.

## Rules for the counter app

1. Save the sale and the reference before calling the provider. Use the same key in every retry.
2. No answer is not a refusal. Ask for the state of the order, and do not offer a second charge until it is known.
3. A payment exists only after the server reads it from the provider. A webhook is only a hint.
4. The key of the payment in the ledger is the ID of the provider's order.
5. A late approval of a sale already cancelled goes to a list for a person to refund.
6. Never store or show card numbers, security codes or PINs, nor write whole answers of the provider in logs.

## Tests

**A. Without devices**, with the virtual terminal

- [ ] Approved, declined and cancelled on each side.
- [ ] Expired order, and a second order while the terminal is busy.
- [ ] Answer lost after the order was created, then retry with the same key: one order.
- [ ] The same webhook three times, out of order, and with an invalid signature.
- [ ] Refund.
- [ ] Search of the database and logs for card data: nothing found.
- [ ] A person without the role, and from another workspace.

**B. With devices**, on a local network

- [ ] Scanner: EAN-13, a code starting with zero, a damaged label, two fast scans, focus in another field.
- [ ] Internet cut before, during and after the card is presented.
- [ ] Terminal without battery or Wi-Fi.
- [ ] LibreFinance restarted in the middle of a sale.
- [ ] Time from the last scan to the approval, measured in 20 sales.
- [ ] A keyboard-only sale, and a sale with a screen reader.

**C. With money**, after approval of the owner

- [ ] One small sale and its refund.
- [ ] The deposit on the statement equals the gross amount less the real fee.

| To write down in B and C | |
|---|---|
| Scanner | model, cable or wireless, sends Enter? keeps zeros? |
| Terminal | model, software version, network |
| Account | type, contract, fee, days until the deposit |
| Result | date, who tested, time, what failed |

## Open questions

- [ ] Which provider and terminal the first shop already has.
- [ ] Who opens the test account, and who lends the devices.
- [ ] Whether each sale becomes one invoice, or one per day for sales without a customer.
- [ ] Which tax document the sale needs. That is the subject of #619.
- [ ] Approve the repository of the counter app.
