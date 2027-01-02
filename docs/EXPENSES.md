<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Reembolsos e adiantamentos

Uma pessoa da equipe pede de volta o que gastou, com os comprovantes dos Arquivos
do Nextcloud, ou pede um adiantamento. Outra pessoa decide. A aprovação cria uma
conta a pagar, que segue o caminho normal de pagamento.

## Na tela

Menu **Financeiro > Reembolsos**.

1. **Novo pedido**: escolha despesa ou adiantamento. Cada despesa tem data,
   descrição, valor e comprovante. O pedido fica em rascunho, visível só para quem
   o criou.
2. **Enviar para análise**. Enquanto ninguém decide, dá para **Retirar da análise**.
3. Gestores veem os pedidos em **Aguardando conferência**, baixam os comprovantes e
   escolhem **Aprovar** ou **Recusar** (com motivo). Um pedido recusado pode ser
   corrigido em um novo pedido.
4. **Adiantamento**: depois de pago, as despesas da mesma pessoa podem ser cobertas
   por ele. O que passar do saldo vira conta a pagar. **Encerrar o adiantamento**
   cria uma conta a receber com o que sobrou.

## Quem pode o quê

| Papel | Pedir (`expenses.submit`) | Ver os de todos (`expenses.read`) | Decidir (`expenses.review`) |
|---|---|---|---|
| Leitor, operador | sim | não | não |
| Auditor | não | sim | não |
| Gestor, proprietário | sim | sim | sim, menos os próprios |

Quem trabalha sozinho em uma gestão não consegue aprovar o próprio pedido. É preciso
outra pessoa com papel de gestor ou proprietário.

## Regras

- A mudança de estado e a conta a pagar são gravadas juntas, com comparação de
  versão. Aprovar duas vezes, mesmo ao mesmo tempo, cria uma conta só.
- O valor que a pessoa viu acompanha a aprovação. Se o saldo do adiantamento mudou, a
  aprovação é recusada.
- Um comprovante é uma referência ao arquivo de quem pede, com o SHA-256 do momento em
  que foi anexado. O LibreFinance não copia o arquivo. Se ele mudar ou for apagado,
  não é mais entregue. Só valem arquivos da própria pessoa, de até 10 MB.
- Um possível comprovante repetido é sinalizado, não bloqueado: o mesmo conteúdo em
  outro item, ou o mesmo dia e valor. Quem só vê os próprios pedidos é avisado da
  repetição, mas não de quem é o outro pedido.
- Um adiantamento cobre só o que já foi pago dele. Ele é encerrado quando está pago
  por inteiro e nenhuma despesa dele aguarda análise.
- Nenhum lançamento contábil é criado aqui. Os lançamentos nascem do pagamento.

A API está em [API.md](API.md#reembolsos-e-adiantamentos) e as tabelas em
[SCHEMA.md](SCHEMA.md).
