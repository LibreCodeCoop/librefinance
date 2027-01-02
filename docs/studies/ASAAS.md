<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: an optional Asaas connector

Mapping for issue #605 between the [LibreFinance connector kit](../BANK-CONNECTORS.md) and the
[Asaas API documentation](https://docs.asaas.com/), read on **30/12/2026**. **No account was created,
no request was sent and no app was created.** Anything the sandbox must confirm is marked.

## Result

**The core needs no change for the first version.** The kit already covers statement, balance and
charges by Pix and boleto. The connector is a separate app that registers one `BankConnector`.

## Mapping

| Kit | Asaas | Notes |
|---|---|---|
| `StatementSourceInterface::fetch` | [`GET /v3/financialTransactions`](https://docs.asaas.com/reference/recuperar-extrato), by date, up to 100 per page | Each line has an ID, date, value, type and the charge it belongs to |
| `BalanceProviderInterface` | [`GET /v3/finance/balance`](https://docs.asaas.com/reference/recuperar-saldo-da-conta) | |
| `ChargeProviderInterface::createCharge` | [`POST /v3/payments`](https://docs.asaas.com/reference/criar-nova-cobranca), `billingType` `PIX` or `BOLETO` | Needs an Asaas customer first |
| Pix code | [`GET /v3/payments/{id}/pixQrCode`](https://docs.asaas.com/docs/cobrancas-via-pix) | The documentation recommends a registered Pix key |
| `charge` | read by ID, or list by `externalReference` | see "Lost answers" |
| `cancelCharge` | [`DELETE /v3/payments/{id}`](https://docs.asaas.com/reference/excluir-cobranca) | Does not return money. A deleted charge can be restored |
| `PixProviderInterface`, outgoing payments | not in the first version | the kit fails closed for parts left out |

### States

| Asaas | Core | Note |
|---|---|---|
| `PENDING`, `OVERDUE` | open | an overdue boleto can still be paid, depending on the account settings |
| `CONFIRMED` | open | Pix to a personal account can be held for up to 72 hours |
| `RECEIVED` | paid | `paidCents` is the gross value, `paidAt` the payment date |
| `RECEIVED_IN_CASH` | **decide** | marked by hand in Asaas, and no money reaches the account |
| `REFUNDED`, `REFUND_*`, `CHARGEBACK_*` | paid, with a warning to review | the core settles once and never undoes it alone |
| deleted | cancelled | |

## Money

- The API carries decimal numbers. `Money::centsFromNumber()` converts them, so no float reaches the core.
- The statement lists the receipt (`PAYMENT_RECEIVED`) and the fee (`PAYMENT_FEE`) as separate types. So the invoice is settled by the gross amount and the fee becomes an expense line. The charge also carries `netValue`, useful as a check.
- **To confirm in the sandbox:** that gross less fee equals the change in the balance, to the cent.

| Case | Statement | Core today |
|---|---|---|
| Paid in full | receipt and fee | invoice settled; fee waits for a category |
| Paid late with interest | larger receipt | the amount differs, so a person settles it (`charge_paid_amount_differs`) |
| Partial receipt | smaller receipt | the same |
| Refund | `PAYMENT_REVERSAL` and maybe `PAYMENT_FEE_REVERSAL` | a new statement line; a person reverses the payment |
| CBS or IBS withheld | `TRANSACTION_CBS_TAX_WITHHOLDING`, `TRANSACTION_IBS_TAX_WITHHOLDING` | a new statement line; the accounting is not defined yet |

Late payments are common, so settling interest and fine automatically would be useful to every
connector. That is a separate issue, not a part of this one.

## Lost answers

The [Asaas documentation](https://docs.asaas.com/docs/cobrança-duplicada-após-retry-sem-idempotência)
says a timeout does not prove that the charge was not created. `externalReference` is described as a
free field for search, and **no rule was found that makes it unique**. So the connector must:

1. Send the core `chargeId` as `externalReference`.
2. Before creating, list the charges with that reference. If one exists, return it.
3. After a timeout, answer `charge_unconfirmed`. The core asks again before a new attempt.
4. If two exist, answer a failure and show it to a person. Never choose one silently.

The Asaas customer needs the same care: search by the reference of the LibreFinance contact first.
Two people clicking at once are already covered, because the core records the request before the call.

## Webhooks

- The [webhook token](https://docs.asaas.com/docs/sobre-os-webhooks) arrives in the header `asaas-access-token`. Compare it in constant time, refuse the call without it, and never use the API key as this token.
- Events can [arrive more than once](https://docs.asaas.com/docs/como-implementar-idempotencia-em-webhooks). The body is never trusted: the connector only calls `ChargeService::refreshConnection`, which reads the charges again.
- Answer quickly. The queue may stop after 15 failures in a row. The scheduled job of the core covers this case.

## Credentials and environments

| | Sandbox | Production |
|---|---|---|
| Address | `https://api-sandbox.asaas.com/v3` | `https://api.asaas.com/v3` |
| Key prefix | `$aact_hmlg_` | `$aact_prod_` |

- The key stays in a file on the server, one per connection, with mode 0600, as in the other connectors.
- The connector picks the address and checks the prefix of the key. A key from the other environment is refused before any call.
- Permissions found for the first version: `PAYMENT:WRITE` and `FINANCIAL_TRANSACTION:READ`. Reading charges and creating customers need others, to confirm. Do not give transfer permissions.
- [Limits](https://docs.asaas.com/docs/requisições-bloqueadas-por-ausência-de-controle-de-limites): 25,000 requests in 12 hours and 50 simultaneous reads. After `429`, wait for `RateLimit-Reset`.
- Polling every minute uses 720 requests in 12 hours per connection, well inside the limit.

## Tests

Automated tests use a fake transport and synthetic answers, and never the network. In the sandbox, by
hand: create and cancel both kinds, simulate a payment, refund it in part, repeat a webhook, cut the
connection during creation, and try a production key. Negative tests: another workspace, another
account, a paused connection and a webhook without a token.

## Not done, and decisions

- [ ] Create a sandbox account and its key. Only a person can do it.
- [ ] Approve a new repository for the connector.
- [ ] Decide how to treat `RECEIVED_IN_CASH`. Suggestion: show it, and let a person settle the invoice.
- [ ] Check the fees of each account in its contract. This study does not quote any.
- [ ] Prove the points marked "to confirm", and write down every difference from the documentation.
