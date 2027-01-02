<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Study: issuing NF-e and NFC-e with an optional app

Desk study for issue #619. All sources were read on **30/12/2026**. **No document was issued, no
library was run and no tax professional has reviewed this text.** What is missing is listed at the end.

## Recommendation

Do not start the app yet. Run a short paid test first, with one real business and its accountant.
If the test passes, build an optional app on `sped-nfe`. If no business is willing to follow the
rules and pay for their upkeep, the right answer is not to issue these documents.

## Proposed first target

| Choice | Proposal | Why |
|---|---|---|
| State | Rio de Janeiro | `sped-nfe` sends its documents to the shared authorizer SVRS, which its list uses for NFC-e in 19 of the 27 states, so part of the work is reused |
| Regime | Regime normal (`CRT` 3) for the fields, Simples Nacional for the first users | The note of the tax reform fields says the guidance for Simples Nacional and MEI will come in a future note |
| Sale | Resale inside the state, one product, no tax substitution, paid at once | Smallest case for both models |

The state and the regime must follow the first real business. If it is in another state, this table changes.

## What the rules require

| Requirement | NF-e (model 55) | NFC-e (model 65) | Source |
|---|---|---|---|
| Registration | registered and accredited in the state | same; the accredited business also becomes obliged to issue NF-e | Ajuste 07/05, clause 2; Ajuste 19/16, clause 2 |
| Signature | qualified certificate (ICP-Brasil) of the taxpayer | same | Ajuste 07/05 and 19/16, clause 1 |
| Authorization | before the operation | before the operation | Ajuste 07/05 and 19/16, clause 1, § 1º |
| Unused numbers | asked for until day 10 of the next month | same | Ajuste 07/05, clause 14; Ajuste 19/16, clause 16 |
| Cancellation | up to 24 hours, if the goods did not circulate | up to 30 minutes, if the goods did not leave; a state may set less | Ajuste 07/05, clause 12; Ajuste 19/16, clause 15 |
| Cancellation of a duplicate made in contingency | up to 168 hours, from 05/05/2027; a state may set less | up to 168 hours, in force; a state may set less | Ajuste 07/05, clause 12-A (text of Ajuste 41/26); Ajuste 19/16, clause 15-A |
| Correction letter | allowed, but not for values, tax, parties or dates | forbidden | Ajuste 07/05, clause 14-A; Ajuste 19/16, clause 8, § 1º |
| Contingency | options in the taxpayer manual | issued offline and sent by the next business day | Ajuste 19/16, clause 11 |
| Record keeping | digital file, for the period set by tax law | same | Ajuste 07/05, clause 10; Ajuste 19/16, clause 9 |

Sources: [Ajuste SINIEF 07/05](https://www.confaz.fazenda.gov.br/legislacao/ajustes/2005/AJ007_05) and
[Ajuste SINIEF 19/16](https://www.confaz.fazenda.gov.br/legislacao/ajustes/2016/AJ_019_16), CONFAZ.
Both pages show changes already published for 2027 (the NFC-e contingency changes on 05/04/2027).

### CBS and IBS fields

From [Nota Técnica 2025.002-RTC, version 1.61](https://cgibs.gov.br/upload/arquivos/202612/18063654-acesse-a-nt-2025-002-v1-61-rtc-nf-e-ibs-cbs-is-atc-16-cgibs-e-rfb-1.pdf), December 2026:

- For the regime normal the fields are required by law since 01/01/2026, even where no validation rule rejects their absence.
- In 2027 and 2028 the IBS is 0.05% for the state and 0.05% for the municipality.
- The rules created in version 1.60 reach production on 22/03/2027 and 26/04/2027, so a first version would change within weeks.
- Guidance for Simples Nacional and MEI is announced for a future note.

The Receita Federal and the CGIBS say that from 01/01/2027 the documents show CBS at 10.4% and IBS at
0.1%, as a test until 28/02/2027
([joint notice](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/dezembro/comunicado-conjunto-receita-federal-do-brasil-2013-rfb-e-comite-gestor-do-ibs-2013-cgibs), 24/12/2026).

## Three paths

| | Library in an optional app | External issuing service | Integration with a system that already issues |
|---|---|---|---|
| Who follows the layout changes | the library, then us | the service | the other system |
| Who defines the tax rules | the workspace and its accountant | usually the same; to confirm per service | the other system |
| Certificate | stays on the server of the user | goes to a third party | stays where it is |
| Works offline (NFC-e) | possible, but our work | depends on the service | depends on the system |
| Running cost | our maintenance | price per company or document, not researched | small |
| Effort for LibreFinance | high | medium | low: import the authorized document |
| Fits "software libre from end to end" | yes | no | depends |

No service was contacted, so its price, state coverage and data handling are unknown.

### Libraries

| Library | License | Last change | What was seen in the code or its page |
|---|---|---|---|
| [nfephp-org/sped-nfe](https://github.com/nfephp-org/sped-nfe) 5.2.14 (PHP) | LGPL-3.0+, GPL-3.0+ or MIT | 21/12/2026 | Send, query by key, cancel, cancel by replacement, correction letter, unused numbers, offline NFC-e and CBS/IBS fields. The README claims all states |
| [nfephp-org/sped-da](https://github.com/nfephp-org/sped-da) 1.2.1 (PHP) | not checked in detail | 20/12/2026 | Printed documents, needed next to `sped-nfe` |
| [akretion/nfelib](https://github.com/akretion/nfelib) (Python) | MIT | 24/12/2026 | Reads, creates and sends XML; needs Python on the server |
| [OCA/l10n-brazil](https://github.com/OCA/l10n-brazil) (Python) | AGPL-3.0 | 29/12/2026 | Modules for another business system, not a library for a Nextcloud app |

Read in the source of `sped-nfe` 5.2.14, not run. It needs the PHP extensions SOAP, OpenSSL, DOM,
SimpleXML, JSON, libxml and zlib. MIT and LGPL-3.0+ are compatible with the AGPL of LibreFinance.
**It does not cover** the choice of tax rules, numbering, certificate storage, lost answers or screens.

## A lost answer must not issue twice

The document key is known before sending, because it is built from the state, date, taxpayer,
model, series, number, type of issue and a random code. The app would:

1. Reserve the number and save the signed file and its key, in one transaction, before any call.
2. Send. A clear answer ends the case: authorized or rejected.
3. Without an answer, mark it "waiting" and **query by the key** (`sefazConsultaChave`). Never send a new number.
4. If the authority does not know the key, send the **same** file again.
5. For an NFC-e, the counter cannot wait: issue in contingency with **another** number, and later cancel by replacement the one that turns out to be authorized (up to 168 hours).

Steps 1 to 4 are the behaviour to prove in the test. A unique key per sale stops a second document
for the same invoice, also when two people click at once.

## Data LibreFinance lacks

| Where | Exists today | Missing |
|---|---|---|
| Product (`lf_items`) | SKU, name, unit, prices | NCM, CEST, origin, GTIN, CFOP by operation, tax situation of ICMS, PIS and Cofins, and the CBS/IBS classification |
| Company | CNPJ, address, state and municipal registration | `CRT`, series and next number per model, the code of the NFC-e QR code, certificate reference |
| Customer | tax ID and address | state registration and its indicator, IBGE city code |
| Sale | lines, discounts, taxes | operation type, presence, payment methods by official code, freight, final consumer |

Most of this belongs in the optional app, as module fields. Unit and barcode help everyone, and
could go to the core. Each group is a candidate for its own issue, to be drafted after the test.

## Where the app fits

The core already has the reading side: an app offers its authorized documents through
`FiscalDocumentSourceInterface` ([API.md](../API.md)). The new app would keep rules, numbers, files
and certificate references, and the core would stay free of Brazilian tax rules.

**Tax rules.** The accountant enters each rule with a start date, an end date, the legal source and
the person who approved it. The app picks the rule by date and operation. Without an approved rule it
refuses to issue. It never suggests a rate.

## Cost

These are estimates by the author of this study, without measurement. Review them after the test.

| Work | Estimate |
|---|---|
| Test: one NF-e and one NFC-e authorized, rejected, cancelled and in contingency | 2 to 3 weeks |
| First version for one state and one simple sale | 3 to 5 months |
| Each extra state or regime | 2 to 6 weeks |
| Upkeep per year | 1 to 2 months, more during the tax reform |
| Accountant and certificate | to be quoted |

## Risks

- A wrong rule creates a tax debt for the user. The app must show who approved each rule.
- The layout changes several times a year until the reform is complete.
- The library depends on a small group. The app should call it through one interface of its own.
- A shop stops selling when the software stops, so support hours matter as much as the code.

## Not done, and open questions

- [ ] Issue, reject, cancel and test contingency in the official test environment. It needs an accredited company and its certificate.
- [ ] Review of the table of requirements by a tax professional.
- [ ] Rules of the chosen state: deadlines shorter than the national ones, accreditation steps, the NFC-e code and the retention period in years.
- [ ] Whether NFC-e can be issued to a company in the chosen state.
- [ ] Price, coverage and data handling of external services.
- [ ] Which business will be the first user, and who pays for the yearly upkeep?
- [ ] Is it enough, for now, to import documents issued elsewhere (issue #649)?
