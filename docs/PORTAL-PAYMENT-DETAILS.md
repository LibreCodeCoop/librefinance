<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Meus dados de pagamento (portal)

Cooperados (e outros contatos com acesso ao portal) informam pelo próprio portal a chave Pix ou a conta
bancária em que a cooperativa deve pagá-los, por exemplo a produção do mês. O financeiro confere e confirma
antes de qualquer pagamento. Nada aqui move dinheiro: os pagamentos continuam saindo pelos
[lotes de pagamento](PAYMENT-BATCHES.md), com as aprovações de sempre. API em [API.md](API.md#dados-de-pagamento-do-favorecido).

## Para o cooperado

1. Entre no LibreFinance com a sua conta do Nextcloud. Com acesso de portal, a página inicial é o portal.
2. No quadro **Meus dados de pagamento** aparecem os dados que a cooperativa já tem para você, sempre
   **mascarados** (por exemplo `***.982.247-**` ou `756 ag 0001 cc ****5678-9`), qual deles é usado nos
   pagamentos e se cada um está **Confirmado** ou **Aguardando confirmação do financeiro**.
3. **Adicionar dados de pagamento**: escolha chave Pix (CPF, CNPJ, e-mail, celular ou chave aleatória) ou
   conta bancária (Pix por dados bancários, TED ou transferência no mesmo banco: banco, agência, conta, dígito,
   tipo, nome e CPF/CNPJ do titular). A conta precisa estar **no seu nome**, com o mesmo CPF/CNPJ do seu
   cadastro na cooperativa; uma chave CPF/CNPJ também. Marque **Usar nos pagamentos quando confirmado** para
   passar a receber por ela depois da confirmação.
4. **Usar nos pagamentos** em um dado já confirmado vale na hora; em um dado aguardando confirmação, vale
   quando o financeiro confirmar.
5. **Remover** arquiva um dado que você enviou. Os dados cadastrados pelo financeiro só o financeiro altera.

Depois de enviar, você vê apenas a forma mascarada: o LibreFinance nunca mostra de volta a chave, a conta ou o
CPF/CNPJ completos no portal. Até 5 dados podem aguardar confirmação ao mesmo tempo.

## Para o financeiro

- Quem tem `payees.read` vê a fila **Dados de pagamento aguardando confirmação** em Equipe e personalização > Portal e
  widgets da página inicial, com o contato e os dados completos; e, na ficha do contato (Dados de pagamento), o aviso
  "Enviado pelo cooperado, aguardando confirmação".
- Quem tem `payees.manage` (gerente e dono) **confirma** ou **recusa** (com motivo, que fica só para o
  financeiro; o dado é arquivado). Confira com o cooperado por um canal já conhecido, ou consulte a chave Pix
  no banco quando a conexão oferecer a consulta ("Consultar chave Pix no banco"), antes de confirmar.
- Um dado aguardando confirmação nunca é preferencial e um lote cujo item aponta para ele (`destinationRef`)
  não pode ser submetido (`payee_destination_unconfirmed`). Ao confirmar, ele vira o preferencial se o
  cooperado pediu ou se o contato não tinha outro.
- Corrigir um dado enviado pelo cooperado confirma-o em nome de quem corrigiu.
- Cada envio, pedido de preferência e remoção do cooperado, e cada confirmação e recusa, fica na auditoria
  (`lf_audit`) com a conta e o horário.
- Avisos ao financeiro (notificações do Nextcloud) ainda não são enviados. Consulte a fila de confirmação.

## Pedir os dados aos cooperados (assistente)

Em Equipe e personalização > Portal e widgets da página inicial, **Pedir aos cooperados seus dados de pagamento**
(quem tem `payees.manage` altera; `payees.read` vê; cada alteração fica na auditoria como
`space.payee_prompt_changed`). Por espaço, em `lf_payee_prompts`:

- `off` (padrão): não pede nada;
- `missing`: pede a quem não tem dado preferencial utilizável e nada aguardando confirmação;
- `missing_and_confirm`: também pede que o cooperado confirme o dado usado nos pagamentos (o preferencial) se
  ele nunca o confirmou ou se a confirmação tem mais que o intervalo escolhido (0 = basta uma vez; até 60 meses).
  Enquanto um dado que o cooperado pediu para usar aguarda o financeiro, nada é pedido.

Quando uma conta com acesso de portal e **sem acesso a nenhum espaço** abre o LibreFinance, um assistente passo a
passo mostra os dados cadastrados mascarados e permite **Está correto** (grava `user_confirmed_at`/`user_confirmed_by`
no destino e audita `payee_destination.user_confirmed`) ou **Informar outros dados** (o mesmo formulário do quadro,
origem `portal`, que continua aguardando a confirmação do financeiro). Dados enviados pelo cooperado já contam como
confirmados por ele; se o financeiro alterar a chave ou conta, a confirmação do cooperado é apagada. **Agora não**
adia até o início do dia seguinte no fuso da conta (valor de usuário `payee_prompt_postponed_until`).

Uma tarefa em segundo plano (a cada 6 horas) envia uma notificação do Nextcloud "Complete/Confirme seus dados de
pagamento" às contas que veriam o assistente, uma vez por ciclo de pedido (valor de usuário `payee_prompt_notified`),
e a retira quando não há mais nada a pedir. Contas com acesso a espaço, desativadas ou que escolheram "Agora não"
hoje não recebem. Quando o espaço volta a `off`, a notificação sai quando a conta abre o LibreFinance.

API: `GET`/`PUT /api/spaces/{spaceId}/payment-details-prompt`, `GET /api/portal/payment-details/prompt`,
`POST /api/portal/payment-details/postpone` e
`POST /api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/confirm`.

## LGPD

Chave Pix, conta bancária e CPF/CNPJ são dados pessoais do cooperado, tratados para pagar o que a
cooperativa deve a ele. No portal, cada conta vê somente o contato ao qual o financeiro deu acesso e, mesmo
desse contato, só valores mascarados; dentro do espaço, só `payees.read` vê os dados completos. Nada é apagado
(o histórico de pagamentos continua apontando para o destino usado): um dado removido ou recusado é arquivado.
Revogar o acesso de portal encerra a visão do cooperado na hora; excluir a conta do Nextcloud apaga os acessos
de portal dela.
