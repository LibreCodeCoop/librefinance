<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Writing a bank connector

A bank connector is an optional Nextcloud app that registers **one** provider for
one provider id. LibreFinance owns connections, staging, deduplication, matching,
approval, scheduling and posting; the connector only talks to the bank and maps
its answers to the core value objects in `lib/Domain/Banking/Providers`.

The kit in `lib/Domain/Banking/Connector` keeps a connector small: you write the
parts your bank offers and the kit gives the rest.

## The five capabilities

| Part | Core interface | Used by |
| --- | --- | --- |
| statements | `Connector\StatementSourceInterface` (the `fetch()` of `BankProviderInterface`) | bank sync job, manual sync |
| pix | `PixProviderInterface` | per-minute received-Pix poll, Pix refunds |
| balance | `BalanceProviderInterface` | bank balance vs ledger |
| charges | `ChargeProviderInterface` | invoice charges by Pix and boleto |
| charge refunds (optional) | `ChargeRefundProviderInterface`, implemented by the charges part | refunds and disputes of paid charges |
| payments | `OutboundPaymentProviderInterface` | approved payment batches |

Each part implements only its interface. Register them together:

```php
$event->register(new BankConnector('librefinance_mybank', 'mybank', 'My Bank',
    statements: new MyBankStatements($clients),
    pix: new BacenPixProvider('mybank', $clients->pix(...)),
    charges: new MyBankCharges($clients)));
```

`BankConnector` implements every interface, because the registry keeps a single
provider per id and core services detect a capability with `instanceof`. A part you
leave out fails closed with the code a provider without that credential gives
(`*_provider_unavailable`, no charge methods, no outbound capabilities), so a
connector can start with statements only and grow.

Per connection, a part should also fail closed when its own credential is missing
(for example a bank where boleto needs a contract number the operator has not
provisioned): `chargeMethods()` and `outboundCapabilities()` list only what that
connection can do.

## Rules every part follows

- **Binding.** Check the context before any call and the client's own binding
  after resolving it: `ConnectionBinding::client($context, 'mybank', 'pix', $resolver,
  MyClient::class, fn ($c) => $c->boundContext())`. Mismatch is
  `<capability>_binding_mismatch`, an unusable credential is
  `<capability>_provider_unavailable`.
- **Closed codes.** Throw a fresh `DomainException` with a core code; never chain
  bank text, payloads, paths or tokens. `FailureCodes::read|write|cancel()` map an
  `Http\HttpFailure` status to the capability's codes. A write without an answer
  from the bank is "unconfirmed", never "not sent".
- **Money.** `Money::centsFromDecimal("12.34")`, `centsFromNumber()`, `centsFromMinor()`
  and `decimal()`; never floats.
- **Network.** `Http\CurlTransport` (TLS verification always on, no redirects,
  mTLS by file path, optional egress proxy from an environment variable you name)
  behind `callable(HttpRequest): HttpResponse`, so tests inject a fake. Requests
  only go to the hosts you allowlist. `Http\BearerTokens` caches OAuth2 tokens per
  scope.
- **Credentials** live in files the operator provisions per connection
  (`<secrets dir>/<provider>/space-<S>/account-<A>/`), mode 0600, never in app
  settings, logs or fixtures.
- **Tests** use synthetic fixtures shaped like the bank's public documentation and
  never send, schedule or cancel a real payment.

## Pix (BACEN standard)

Banks that follow the BACEN Pix API share `Pix\BacenPix` (payload rules for
received Pix, refunds, `cob`/`cobv`) and `Pix\BacenPixProvider` (the whole
`PixProviderInterface`). Implement `Pix\BacenPixApi` with your bank's base URL,
token and quirks, and pass a resolver to `BacenPixProvider`. A charge part can use
`BacenPix::chargeBody()` and `chargeFrom()` for Pix charges with the core charge id
as `txid`, which is what links a received Pix with txid `LF...` back to its charge.

## Bank calendar

Pass `timeZone:` (an IANA name such as `America/Sao_Paulo`) when the bank's
days, statement cut-offs and due dates follow its own calendar. The core then
uses it instead of the workspace zone for that connection (see `docs/DATES.md`).
Without it the connector follows the workspace zone.

## Real time

The core polls received Pix every minute and statements every few minutes, so a
connector needs no scheduler of its own. Where the bank offers webhooks, expose
one endpoint that only *hints* the core to re-read (never trust a webhook body as
the record) and verify the bank's signature or mutual TLS where it has one.

## Where a connector shows up

Each connector is its own Nextcloud app; the core has no list of banks. Once the
app is enabled, its name appears under Banking → Bank connections → New
connection. From there on the connection is offered wherever its capabilities
are used, such as charging an invoice. Without any connector app the section is
hidden, unless the workspace already has connections.

## Examples

`librefinance-sicoob` (statement API, BACEN Pix, Cobrança Bancária boleto,
Pix Pagamentos batches) and `librefinance-pagbank` (EDI statements, BACEN Pix,
Orders API boleto, one webhook URL for every event, Transfers API payouts).
`librefinance-mercadopago` (Orders API Pix and boleto, statements from a report
the bank generates in the background, signed webhook) is a development preview
that has not been homologated yet.
