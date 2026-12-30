<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Vendas por vendedor ou outro campo

O relatório soma as faturas de venda pelo valor de um campo da fatura. Com um campo
**Vendedor**, mostra quem vendeu quanto. Serve também para canal, região ou projeto.

## Preparar

1. Em **Campos personalizados**, crie nas faturas de venda um campo do tipo lista, por
   exemplo **Vendedor**, com um nome por opção.
2. Escolha o vendedor em cada fatura.
3. Em **Relatórios**, abra **Vendas por vendedor ou outro campo**.

A lista de faturas já filtra por esse campo, também as que estão sem valor.

## O que cada coluna mostra

| Coluna | Conta em | Regra |
|---|---|---|
| Faturado | data de emissão | Total das faturas emitidas; sem rascunhos e canceladas |
| Recebido | data de cada pagamento | Inclui pagamentos de faturas de períodos anteriores. Um estorno sai na data do estorno; o mês em que o dinheiro entrou não muda |
| Em aberto | data de emissão | Faturado menos o que já foi pago até hoje |
| Vencido | data de emissão | Parte em aberto que passou do vencimento |
| Cancelado | data de emissão | Total das faturas canceladas |

Moedas diferentes ficam em linhas diferentes e nunca são somadas. Clique em um valor para
ver as faturas que formam o total. O CSV traz uma linha por fatura.

## Regras

- O campo usado é o valor **atual** da fatura. Mudar o campo muda o relatório.
- Mudar um cadastro de cliente não muda faturas existentes.
- Desativar uma opção não apaga o valor das faturas antigas.
- Uma fatura recorrente ou importada sem valor aparece em **Sem valor**.
- É preciso poder ler relatórios, faturas e campos; exportar tem permissão própria.
- São aceitos campos de lista, texto, sim/não e contato. Campos de contato são criados
  por aplicativos (veja [MODULES.md](MODULES.md), "Module fields").

## O que fica para um aplicativo opcional

Um aplicativo pode registrar o campo **Vendedor** do tipo contato, em clientes e faturas,
com `defaultFrom`: a fatura nova já vem com o vendedor do cliente. O relatório acima
funciona com ele sem mudança. Ficam nesse aplicativo o histórico de troca de vendedor em
fatura emitida e a visão em que cada vendedor vê só os próprios resultados.
