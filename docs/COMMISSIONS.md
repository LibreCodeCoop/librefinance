<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Comissões de vendedores

Calcula quanto cada vendedor recebe no mês, mostra a venda e a regra de cada valor e cria a
conta a pagar. Usa o campo da fatura descrito em [SALES-BY-FIELD.md](SALES-BY-FIELD.md).
Fica em **Relatórios › Comissões**.

## Preparar

Em **Regras e vendedores**:

1. Escolha o campo da fatura que diz quem vendeu (lista ou contato). Depois do primeiro mês
   fechado, o campo não muda mais.
2. Escolha o contato que recebe por cada vendedor. Num campo do tipo contato, é o próprio.
3. Adicione as regras: percentual, sobre o valor faturado ou recebido, para todos ou para um
   vendedor, para todos os itens ou para uma descrição de item.

## Como o valor é calculado

- A base é o valor do item **sem impostos**. Rascunhos, faturas canceladas e faturas em outra
  moeda não entram.
- **Sobre o faturado**: conta no mês de emissão.
- **Sobre o recebido**: conta no mês de cada pagamento. Cada item recebe a parte do pagamento
  proporcional ao seu valor no total da fatura.
- Vale uma regra por item, a mais específica: vendedor e item; vendedor; item; geral. Entre
  iguais, a que começou por último. A regra é a do **mês de emissão**, também para pagamentos
  posteriores.
- Os cálculos usam centavos inteiros. Meio centavo arredonda para cima, em cada linha. Em
  vários pagamentos da mesma fatura, a soma pode diferir em centavos do cálculo único.

## Fechar o mês

Só um mês terminado pode ser fechado, um vendedor por vez. O fechamento guarda cada linha com
a venda, a base, o percentual e o valor, e cria uma conta a pagar para o contato. Se as vendas
mudaram desde a conferência, o fechamento é recusado e a tela mostra os valores novos.

- Um mês fechado nunca muda: não se cria nem se encerra regra dentro dele.
- Vendas de meses anteriores que ficaram abertos entram no próximo mês fechado.
- Fatura cancelada ou pagamento estornado depois do fechamento vira uma linha **negativa** no
  próximo mês, com a mesma regra da linha original. Um pagamento desvinculado também.
- Resultado negativo não cria conta a pagar: o saldo é descontado nos meses seguintes.
- Trocar o vendedor de uma fatura não move o que já foi fechado.

## Quem vê

| Quem | O que vê |
|---|---|
| Dono e gerente | Tudo; definem regras e fecham meses |
| Auditor | Tudo, sem mudar |
| Operador e leitor | Nada nesta tela |
| Vendedor com acesso ao portal | Só as próprias, em **Minhas comissões** |

Dê ao vendedor o **portal** do contato dele, e não um papel no espaço financeiro. Quem é
membro do espaço lê todas as contas a pagar, e a comissão fechada é uma delas. A descrição
da conta não traz o nome do vendedor, mas o contato aparece.

Não faz folha de pagamento, ranking nem orientação trabalhista.
