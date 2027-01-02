<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Website: content ready for review

Text for issue #642, in Portuguese and English, checked against the code on **30/12/2026**
(version 0.18.78). **Nothing was published.**

## Before publishing

- [ ] **There is no published version yet.** The repository has no release and the App Store has no page for the app. The issue asks that every listed feature exists in the published version, so the site waits for the first release. Then check the list below against it.
- [ ] Remove "installation from source" from the text when the App Store page exists.
- [ ] Choose the address and who updates the page at each release.
- [ ] Take the screenshots listed below.
- [ ] Confirm which services someone is ready to provide. Until then, leave that section out.
- [ ] Set up a private channel for security reports. `SECURITY.md` says there is none today.

## Rules for the page

One static page per language, without cookies, trackers, or fonts, scripts and images from other
sites. It must work without JavaScript, at 320 px and at 200% zoom, with one main heading, a skip link,
visible focus, text alternatives and `lang` set. The development notice comes before the features.
No prices and no comparison with other products.

## Português

> # LibreFinance
> Controle financeiro dentro do seu Nextcloud, em software livre.
>
> **Versão de desenvolvimento.** Use para testar, com dados fictícios. Ainda não use como sua única
> contabilidade.
>
> ## O que já dá para fazer
> - Separar finanças pessoais, de um grupo e de uma empresa, cada uma com seus participantes.
> - Registrar contas a pagar, contas a receber e pagamentos.
> - Importar o extrato do banco em OFX e CSV, e conciliar cada linha.
> - Preparar faturas de venda e de compra.
> - Ver saldos, contas vencidas, previsão de caixa e resultado do período.
> - Seguir cada valor até o lançamento contábil. Correções são feitas por estorno, sem apagar nada.
>
> ## O que ainda não faz
> - Não emite nota fiscal autorizada. A integração de NFS-e, opcional, cria apenas rascunhos.
> - Não se conecta sozinho a um banco. Conectores são aplicativos separados.
> - Funciona somente em reais.
> - Não substitui um contador.
>
> ## Como começar
> 1. Tenha um Nextcloud 35 ou 36, com PHP 8.3 a 8.5.
> 2. Instale o aplicativo seguindo o guia de instalação.
> 3. Crie um espaço financeiro e cadastre a primeira conta.
>
> **Instale no seu servidor.** É a opção completa: todos os recursos, sem limite e sem pagar licença.
> Seus dados ficam com você.
>
> *(Somente se houver alguém pronto para atender)* **Prefere ajuda?** Veja quem oferece hospedagem ou
> instalação assistida. O programa é o mesmo.
>
> ## Ajuda
> Leia a documentação ou abra uma questão no GitHub. As questões são públicas: nunca envie dados
> financeiros, senhas ou documentos.
>
> Desenvolvido pela LibreCode Coop e colaboradores. Licença AGPL-3.0 ou posterior.

## English

> # LibreFinance
> Financial management inside your own Nextcloud, as free software.
>
> **Development preview.** Try it with made-up data. Do not use it yet as your only accounting system.
>
> ## What you can do today
> - Keep personal, group and company finances apart, each with its own members.
> - Record bills, receivables and payments.
> - Import bank statements in OFX and CSV, and reconcile each line.
> - Prepare sales and purchase invoices.
> - See balances, overdue items, expected cash and the result of a period.
> - Follow every amount to its accounting entry. Corrections are reversals, and nothing is erased.
>
> ## What it does not do yet
> - It does not issue authorized tax invoices. The optional Brazilian NFS-e integration only creates drafts.
> - It does not connect to a bank by itself. Connectors are separate apps.
> - It works only in Brazilian reais, and its screens are mainly in Brazilian Portuguese.
> - It does not replace an accountant.
>
> ## How to start
> 1. Have Nextcloud 35 or 36, with PHP 8.3 to 8.5.
> 2. Install the app with the installation guide.
> 3. Create a workspace and add your first account.
>
> **Install it on your server.** This is the complete option: every feature, no limits and no license
> fee. Your data stays with you.
>
> *(Only if someone is ready to help)* **Prefer some help?** See who offers hosting or assisted setup.
> The software is the same.
>
> ## Help
> Read the documentation or open an issue on GitHub. Issues are public: never send financial data,
> passwords or documents.
>
> Developed by LibreCode Coop and contributors. License AGPL-3.0 or later.

## Links

| Text | Address |
|---|---|
| Installation guide | [README, Requirements and installation](../../README.md#requirements-and-installation) |
| Documentation | [Guide to sales, payables and accounting entries](../FINANCIAL-WORKFLOW.md) |
| Known limits | [Functional coverage](../FUNCTIONAL-COVERAGE.md) |
| Issues | <https://github.com/LibreCodeCoop/librefinance/issues> |

The installation guide is in English and written for developers. A short guide in Portuguese for
administrators is needed before the site opens.

## Three ways to use it

| | Your own server | Hosted by someone | Assisted setup |
|---|---|---|---|
| Features | all | the same | the same |
| Who updates and makes backups | you | the provider | you, after the setup |
| Where the data is | with you | with the provider | with you |
| Can you leave with your data | yes | must be promised by the provider | yes |

## Screenshots to take

All with the example workspace of #627 or synthetic data, without real names, tax IDs or browser
bookmarks, in light theme at 1280 px and at 390 px.

| Screen | Text alternative |
|---|---|
| Dashboard | Dashboard with balances, bills due this week and expected cash |
| Bills | List of bills with their due dates and states |
| Bank reconciliation | Bank line next to the suggested bill |
| Income statement | Income, expenses and result of a month |
