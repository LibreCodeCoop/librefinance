<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Vendas do dia de sistemas externos

Uma loja, um restaurante ou uma loja online continua com o seu sistema de vendas e traz
o total de cada dia para o LibreFinance. Nada é lançado antes de uma pessoa conferir.

## Na tela

1. Em **Vendas do dia**, um gestor cria a loja. O **código** é o nome que o sistema de
   vendas usa para ela.
2. Envie o arquivo de um dia. Se houver nome sem conta, a tela mostra qual é e pede a
   conta. A escolha vale para os próximos dias daquela loja.
3. Confira o lançamento e escolha **Lançar**.
4. Quando o dinheiro chegar ao banco, abra **Dinheiro a chegar**, escolha o lançamento
   do extrato e os depósitos que ele pagou.

## Decisões

| Pergunta | Decisão |
|---|---|
| Lançamento ou documento de venda? | Só lançamento contábil. O fechamento resume muitas vendas e não tem cliente; um documento criaria um título a receber falso |
| Como não contar duas vezes? | O sistema não adivinha. A conferência avisa quando outro fechamento da loja tem o mesmo dia e quando as contas de venda já têm valores no dia, por exemplo de uma fatura. O depósito no banco nunca é receita: ele baixa o valor a receber |
| E o dia que termina depois da meia-noite? | `businessDate` é o dia em que o caixa abriu. Quem define é o sistema de vendas |
| Lançar sozinho? | Não. O fechamento enviado pela API também espera uma pessoa com permissão de lançar |

## Regras

- `store`, `closingId` e `revision` identificam o fechamento. Reenviar o mesmo conteúdo
  devolve o que já existe.
- Uma correção é o mesmo `closingId` com `revision` maior. O sistema lança só a
  diferença, em um novo lançamento, e o anterior não muda. O dia não pode mudar.
- Se o mês do dia já fechou, a correção pode ser lançada em uma data aberta. Um primeiro
  fechamento, não.
- O lançamento de um fechamento não é estornado à mão: envie uma correção.
- Uma forma de pagamento ligada a uma conta de caixa ou banco já está paga. Ligada a
  outra conta de ativo, espera o depósito, já sem as taxas.
- Um lançamento do banco pode pagar vários dias, parte de um depósito e descontar
  reembolsos. A soma precisa bater no centavo; a taxa extra é informada à parte.
- Se o lançamento do depósito for desconciliado e estornado, os depósitos voltam a ficar
  abertos.
- O formato é fechado: campo desconhecido é recusado, e um nome que parece número de
  cartão também. Não envie dados de clientes nos nomes de produtos.
- As quantidades de produtos ficam guardadas com o fechamento para o controle de
  estoque. Hoje nada as usa.

## Formato `librefinance.daily-sales.v1`

Uma mudança que quebre arquivos antigos terá outro número de versão.

| Campo | CSV | Regra |
|---|---|---|
| `format`, `store`, `closingId`, `revision`, `businessDate`, `currency` | linha `field` | `revision` começa em 1; data `AAAA-MM-DD`; moeda da gestão |
| `grossSalesMinor` | `total,gross_sales` | Vendas antes de tudo, sem frete, gorjeta e imposto cobrado à parte |
| `discountsMinor`, `cancellationsMinor`, `refundsMinor` | `total,…` | Positivos; diminuem o que foi cobrado |
| `taxesMinor`, `tipsMinor`, `shippingMinor` | `total,…` | Positivos; somam ao que foi cobrado |
| `topUpsMinor`, `balanceRefundsMinor`, `paidWithBalanceMinor` | `total,top_ups`, `total,balance_refunds`, `total,paid_with_balance` | Crédito pré-pago: recargas, devoluções de saldo e vendas pagas com saldo. Positivos. O saldo é dívida com o cliente, nunca receita |
| `cashDifferenceMinor` | `total,cash_difference` | Sobra (positivo) ou falta (negativo) na contagem do caixa |
| `payments` | `payment` | Forma, valor pago pelo cliente, taxa do pagamento, taxa da plataforma e data prevista do depósito. Negativo em reembolso |
| `categories` | `category` | Opcional; soma igual às vendas brutas |
| `products` | `product` | Opcional; código e quantidade, até 3 casas |

A conta que precisa fechar:

    vendas − descontos − cancelamentos − reembolsos + impostos + gorjetas + frete
      + recargas − devoluções de saldo − vendas pagas com saldo + diferença de caixa = pagamentos

No JSON os valores são inteiros na menor unidade da moeda (centavos). No CSV são
decimais com ponto, sem separador de milhar, em UTF-8 e separados por vírgula.

Exemplos: [arquivo CSV](examples/daily-sales.csv) e
[loja online em JSON](examples/daily-sales-online-store.json). Para um evento com pulseiras,
veja [CASHLESS-EVENT.md](CASHLESS-EVENT.md).

## Loja online

O exemplo cobra R$ 505,00 do cliente: R$ 500,00 de vendas, menos R$ 25,00 de desconto,
mais R$ 30,00 de frete. A plataforma fica com R$ 15,00 de pagamento e R$ 60,00 de
comissão. O sistema espera **R$ 430,00** em 04/12.

Um reembolso feito dias depois entra no fechamento do dia em que aconteceu, com vendas
zero, `refundsMinor` positivo e um pagamento negativo do mesmo valor. Com a comissão devolvida, a
taxa também é negativa. No repasse que junta vários dias, marque os dias e o reembolso.

## Envio automático

Na loja, um gestor cria uma credencial. O segredo aparece uma vez; o sistema guarda só o
hash. A credencial envia fechamentos **daquela loja** e não lê nada. Revogá-la vale na
hora.

    POST /index.php/apps/librefinance/api/sales/closings
    X-LibreFinance-Sales-Token: <credencial>
    Content-Type: application/json

    {"closing": { …formato acima… }}

Respostas: `200` recebido (com `replayed` quando já existia), `401` credencial inválida,
`409` revisão já usada com outro conteúdo, `422` com o motivo da recusa. São aceitos 120
envios por minuto, e tentativas com credencial errada ficam mais lentas.

Um aplicativo opcional que conecte um sistema específico usa este mesmo formato e esta
mesma rota.
