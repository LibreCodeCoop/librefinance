<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Evento com pulseiras no LibreFinance

Prova de conceito da [issue #618](https://github.com/LibreCodeCoop/librefinance/issues/618). Um
pequeno conversor soma um evento **já encerrado** do StuStaPay e escreve o fechamento no formato de
[DAILY-SALES.md](DAILY-SALES.md). Os dois sistemas não se falam: se o LibreFinance parar, o evento continua.

O estudo está em [CASHLESS-RESULTS.md](studies/CASHLESS-RESULTS.md). **Ainda falta** rodar o cenário
em um StuStaPay de verdade e a revisão de alguém da contabilidade. Não use com dinheiro real.

## Passo a passo

1. Feche todos os caixas no StuStaPay. O conversor recusa um evento com caixa aberto.
2. Com uma conta criada só para isso, guarde as respostas da API de administração em um arquivo:

       { "event": …, "tills": […], "moneyOverview": …, "orders": […] }

   | Campo | De onde vem |
   |---|---|
   | `event` | o nó do evento em `GET /tree/` |
   | `tills` | `items` de `GET /tills?node_id=…` |
   | `moneyOverview` | `GET /money-overview?node_id=…` |
   | `orders` | `items` de `GET /orders?node_id=…&till_id=…`, uma consulta por caixa, **inclusive o caixa virtual**, página por página até `total` |

   Esse arquivo tem números de pulseira. Não o envie a ninguém e apague-o depois.
3. Rode o conversor:

       node tools/cashless-closing.mjs evento.json --store festival

   Ele escreve um arquivo por dia, só com totais, e mostra a conferência.
4. Em **Vendas do dia**, crie a loja com o código `festival` e envie o arquivo.

## Contas

| Parte do fechamento | Conta |
|---|---|
| Saldos devidos a clientes | passivo |
| Dinheiro e Cartão | ativo que **não** é conta bancária; o depósito baixa depois |
| Cada barraca | receita |
| Cancelamentos | a mesma receita da barraca |
| Diferenças de caixa | despesa |
| Taxas de pagamento | despesa; necessária para lançar a taxa do cartão |

## Evento de exemplo

[cashless-event.json](examples/cashless-event.json) é sintético e tem as dez pulseiras do estudo.
[cashless-closing.json](examples/cashless-closing.json) é o resultado. Depois de lançado:

| Conta | Saldo |
|---|---:|
| Dinheiro do evento | 218,00 |
| Cartões a receber | 100,00 |
| Saldos devidos a clientes | 30,00 |
| Receita | 288,00 |

Os testes provam que enviar duas vezes não duplica, que uma correção (`--revision 2`) lança só a
diferença e que, com os depósitos, sobra apenas o que é devido aos participantes.

## O que ele recusa

- Caixa aberto, totais que não fecham ou a mesma ordem repetida.
- Ingressos e qualquer tipo de ordem ou forma de pagamento desconhecidos.
- Valor com mais de duas casas ou evento em outra moeda.
- Devolução de saldo por transferência bancária: ela não aparece nas ordens, então os totais não fecham.

A taxa do cartão não vem na exportação. Informe-a quando o depósito chegar ao banco.

## Encontrado no código do StuStaPay

Revisão `2096ab5a`, a mesma do estudo. Conferido na leitura do código, não em execução:

- `GET /orders` exige o caixa ou o cliente; não existe lista do evento inteiro.
- Cancelamentos e devoluções vêm com valor negativo. Uma falta de caixa também.
- As diferenças de caixa ficam no caixa virtual.
